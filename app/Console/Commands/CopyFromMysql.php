<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Menyalin seluruh isi database MySQL lama ke database PostgreSQL yang
 * tabelnya sudah dibuat oleh `php artisan migrate` dari versi kode yang
 * sama dengan MySQL itu. Dipakai sekali, saat pindah dari MySQL.
 *
 * Pengganti pgloader: pgloader tidak bisa masuk ke MySQL 8.4 (cara login
 * caching_sha2_password), sedangkan PDO di PHP bisa.
 *
 * MySQL hanya dibaca (satu transaksi READ ONLY). Di PostgreSQL semua
 * berjalan dalam satu transaksi: bila ada yang gagal, database tujuan
 * kembali seperti sebelum perintah dijalankan.
 */
class CopyFromMysql extends Command
{
    protected $signature = 'db:salin-dari-mysql
        {--mysql-host=127.0.0.1 : Alamat MySQL lama}
        {--mysql-port=3306 : Port MySQL lama}
        {--mysql-database= : Nama database MySQL lama}
        {--mysql-username= : Akun MySQL (cukup hak SELECT)}
        {--chunk=2000 : Jumlah baris per batch}
        {--dry-run : Hanya periksa kecocokan tabel dan hitung baris, tidak menyalin}
        {--force : Jalankan tanpa konfirmasi}';

    protected $description = 'Salin isi database MySQL lama ke database PostgreSQL aplikasi (sekali, saat pindah)';

    /** Tabel yang tidak disalin: catatan migrasi sudah dibuat oleh migrate. */
    private const SKIP = ['migrations'];

    public function handle(): int
    {
        $target = DB::connection();

        if ($target->getDriverName() !== 'pgsql') {
            $this->error('Koneksi database aplikasi (DB_CONNECTION) harus pgsql. Sekarang: '.$target->getDriverName());

            return self::FAILURE;
        }

        $database = $this->option('mysql-database');
        $username = $this->option('mysql-username');

        if (! $database || ! $username) {
            $this->error('Isi --mysql-database dan --mysql-username.');

            return self::FAILURE;
        }

        $password = getenv('MYSQL_SANDI');
        if ($password === false) {
            $password = (string) $this->secret("Password MySQL untuk {$username}");
        }

        config(['database.connections.mysql_lama' => array_merge(config('database.connections.mysql'), [
            'url' => null,
            'host' => $this->option('mysql-host'),
            'port' => $this->option('mysql-port'),
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'unix_socket' => '',
        ])]);

        $source = DB::connection('mysql_lama');
        $source->getPdo();

        $this->line("Sumber : MySQL {$source->scalar('SELECT VERSION()')} / {$database}");
        $this->line('Tujuan : PostgreSQL / '.$target->getDatabaseName());

        if (! $this->schemasMatch($source, $target)) {
            return self::FAILURE;
        }

        $tables = $this->sourceTables($source);
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = (int) $source->table($table)->count();
        }

        $this->table(['Tabel', 'Baris di MySQL'], collect($counts)->map(fn ($n, $t) => [$t, $n])->values()->all());

        if ($this->option('dry-run')) {
            $this->info('Pemeriksaan selesai. Tabel cocok, tidak ada yang disalin (--dry-run).');

            return self::SUCCESS;
        }

        if (! $this->option('force')
            && ! $this->confirm('Semua isi database PostgreSQL '.$target->getDatabaseName().' (kecuali migrations) akan diganti. Lanjut?')) {
            return self::FAILURE;
        }

        $source->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $source->statement('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');

        try {
            $target->transaction(function () use ($source, $target, $tables, $counts) {
                $foreignKeys = $this->dropForeignKeys($target);

                $target->statement('TRUNCATE '.collect($tables)->map(fn ($t) => $this->pgIdent($t))->implode(', ').' RESTART IDENTITY');

                foreach ($tables as $table) {
                    $copied = $this->copyTable($source, $target, $table);
                    $this->line(sprintf('  %-40s %d', $table, $copied));

                    if ($copied !== $counts[$table]) {
                        throw new \RuntimeException("Jumlah baris {$table} berbeda: MySQL {$counts[$table]}, tersalin {$copied}.");
                    }
                }

                $this->resetSequences($target, $tables);

                $this->line('Memasang kembali foreign key dan memeriksa keterkaitan data...');
                foreach ($foreignKeys as $fk) {
                    $target->statement(sprintf('ALTER TABLE %s ADD CONSTRAINT %s %s', $fk->tbl, $this->pgIdent($fk->name), $fk->def));
                }
            });
        } catch (Throwable $e) {
            $source->statement('ROLLBACK');
            $this->error('Gagal, PostgreSQL dikembalikan seperti semula: '.$e->getMessage());

            return self::FAILURE;
        }

        $source->statement('COMMIT');

        $beda = 0;
        foreach ($tables as $table) {
            $n = (int) $target->table($table)->count();
            if ($n !== $counts[$table]) {
                $this->error("BEDA {$table}: MySQL {$counts[$table]}, PostgreSQL {$n}");
                $beda++;
            }
        }

        if ($beda > 0) {
            return self::FAILURE;
        }

        $this->info('Selesai. '.count($tables).' tabel, '.array_sum($counts).' baris, jumlah baris semua tabel sama.');

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function sourceTables(Connection $source): array
    {
        return collect($source->select("SELECT table_name AS t FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name"))
            ->pluck('t')
            ->reject(fn ($t) => in_array($t, self::SKIP, true))
            ->values()
            ->all();
    }

    /**
     * Tabel, kolom, dan catatan migrasi harus sama persis. Bila tidak,
     * migrate dijalankan dari versi kode yang berbeda dengan MySQL.
     */
    private function schemasMatch(Connection $source, Connection $target): bool
    {
        $ok = true;

        $srcMigrations = $source->table('migrations')->orderBy('migration')->pluck('migration')->all();
        $dstMigrations = $target->table('migrations')->orderBy('migration')->pluck('migration')->all();
        $onlySrc = array_diff($srcMigrations, $dstMigrations);
        $onlyDst = array_diff($dstMigrations, $srcMigrations);
        if ($onlySrc || $onlyDst) {
            $this->error('Daftar migrasi MySQL dan PostgreSQL berbeda. Jalankan migrate dari versi kode yang sama dengan server MySQL.');
            foreach ($onlySrc as $m) {
                $this->line("  hanya di MySQL      : {$m}");
            }
            foreach ($onlyDst as $m) {
                $this->line("  hanya di PostgreSQL : {$m}");
            }
            $ok = false;
        }

        $src = $this->columnsByTable($source->select('SELECT table_name AS t, column_name AS c
            FROM information_schema.columns WHERE table_schema = DATABASE()'));
        $dst = $this->columnsByTable($target->select("SELECT c.table_name AS t, c.column_name AS c
            FROM information_schema.columns c
            JOIN information_schema.tables tb ON tb.table_schema = c.table_schema AND tb.table_name = c.table_name
            WHERE c.table_schema = current_schema() AND tb.table_type = 'BASE TABLE'"));

        foreach ($src as $table => $columns) {
            if (in_array($table, self::SKIP, true)) {
                continue;
            }
            if (! isset($dst[$table])) {
                $this->error("Tabel {$table} tidak ada di PostgreSQL.");
                $ok = false;

                continue;
            }
            $missing = array_diff($columns, $dst[$table]);
            $extra = array_diff($dst[$table], $columns);
            if ($missing || $extra) {
                $this->error("Kolom tabel {$table} berbeda."
                    .($missing ? ' Hanya di MySQL: '.implode(', ', $missing).'.' : '')
                    .($extra ? ' Hanya di PostgreSQL: '.implode(', ', $extra).'.' : ''));
                $ok = false;
            }
        }

        foreach (array_diff(array_keys($dst), array_keys($src)) as $table) {
            $this->error("Tabel {$table} hanya ada di PostgreSQL.");
            $ok = false;
        }

        return $ok;
    }

    /** @return array<string, list<string>> */
    private function columnsByTable(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row->t][] = $row->c;
        }

        return $out;
    }

    /**
     * Foreign key dilepas selama penyalinan (urutan tabel jadi bebas) lalu
     * dipasang kembali. Saat dipasang, PostgreSQL memeriksa semua baris,
     * jadi data yang tidak nyambung tetap ketahuan.
     *
     * @return list<object{tbl: string, name: string, def: string}>
     */
    private function dropForeignKeys(Connection $target): array
    {
        $fks = $target->select("SELECT con.conrelid::regclass::text AS tbl, con.conname AS name,
                pg_get_constraintdef(con.oid) AS def
            FROM pg_constraint con
            JOIN pg_namespace n ON n.oid = con.connamespace
            WHERE con.contype = 'f' AND n.nspname = current_schema()
            ORDER BY 1, 2");

        foreach ($fks as $fk) {
            $target->statement(sprintf('ALTER TABLE %s DROP CONSTRAINT %s', $fk->tbl, $this->pgIdent($fk->name)));
        }

        return $fks;
    }

    private function copyTable(Connection $source, Connection $target, string $table): int
    {
        $types = collect($target->select('SELECT column_name AS c, data_type AS t
                FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?', [$table]))
            ->pluck('t', 'c')
            ->all();

        $chunk = max(1, (int) $this->option('chunk'));
        $key = $this->singleKey($source, $table);
        $copied = 0;

        if ($key !== null) {
            $last = null;
            do {
                $query = $source->table($table)->orderBy($key)->limit($chunk);
                if ($last !== null) {
                    $query->where($key, '>', $last);
                }
                $rows = $query->get();
                if ($rows->isEmpty()) {
                    break;
                }
                $last = $rows->last()->{$key};
                $copied += $this->insertRows($target, $table, $rows, $types);
            } while ($rows->count() === $chunk);

            return $copied;
        }

        // Tanpa kunci tunggal (tabel pivot): urutkan semua kolom, ambil per halaman.
        $columns = array_keys($types);
        $offset = 0;
        do {
            $query = $source->table($table)->limit($chunk)->offset($offset);
            foreach ($columns as $column) {
                $query->orderBy($column);
            }
            $rows = $query->get();
            $copied += $this->insertRows($target, $table, $rows, $types);
            $offset += $chunk;
        } while ($rows->count() === $chunk);

        return $copied;
    }

    /** Kolom kunci utama bila tunggal, untuk mengambil data per batch. */
    private function singleKey(Connection $source, string $table): ?string
    {
        $keys = collect($source->select("SELECT column_name AS c FROM information_schema.key_column_usage
                WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = 'PRIMARY'", [$table]))
            ->pluck('c');

        return $keys->count() === 1 ? $keys->first() : null;
    }

    private function insertRows(Connection $target, string $table, $rows, array $types): int
    {
        if ($rows->isEmpty()) {
            return 0;
        }

        $data = $rows->map(function ($row) use ($types) {
            $out = [];
            foreach ((array) $row as $column => $value) {
                $out[$column] = $this->convert($value, $types[$column] ?? null);
            }

            return $out;
        })->all();

        $target->table($table)->insert($data);

        return count($data);
    }

    private function convert(mixed $value, ?string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($type === 'boolean') {
            return (bool) (int) $value;
        }

        if ($type === 'bytea') {
            return $value;
        }

        if (is_string($value) && in_array($type, ['date', 'timestamp without time zone', 'timestamp with time zone'], true)
            && str_starts_with($value, '0000-00-00')) {
            return null;
        }

        return $value;
    }

    /** Lanjutkan nomor urut id dari nilai terbesar yang tersalin. */
    private function resetSequences(Connection $target, array $tables): void
    {
        // Urutan (sequence) yang dimiliki sebuah kolom: serial/bigserial
        // (deptype 'a') maupun identity (deptype 'i').
        $serials = $target->select("SELECT t.relname AS t, a.attname AS c, s.oid::regclass::text AS s
            FROM pg_class s
            JOIN pg_depend d ON d.objid = s.oid AND d.classid = 'pg_class'::regclass AND d.deptype IN ('a', 'i')
            JOIN pg_class t ON t.oid = d.refobjid
            JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = d.refobjsubid
            JOIN pg_namespace n ON n.oid = t.relnamespace
            WHERE s.relkind = 'S' AND n.nspname = current_schema()");

        foreach ($serials as $serial) {
            if (! in_array($serial->t, $tables, true)) {
                continue;
            }
            $target->statement(sprintf(
                'SELECT setval(%s, COALESCE((SELECT MAX(%s) FROM %s), 1), (SELECT MAX(%s) FROM %s) IS NOT NULL)',
                $target->getPdo()->quote($serial->s),
                $this->pgIdent($serial->c), $this->pgIdent($serial->t),
                $this->pgIdent($serial->c), $this->pgIdent($serial->t),
            ));
        }
    }

    private function pgIdent(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }
}

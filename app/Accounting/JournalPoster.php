<?php

namespace App\Accounting;

use App\Billing\ModuleAccess;
use App\Models\JournalEntry;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu pintu untuk jurnal otomatis dari modul mana pun.
 *
 * Kontrak (dipakai juga oleh modul Penggajian):
 *
 *   app(JournalPoster::class)->post($dokumen, $tanggal, 'Keterangan', [
 *       ['account' => 'salary_expense', 'debit' => 1000000, 'credit' => 0],
 *       ['account' => 'cash', 'debit' => 0, 'credit' => 1000000, 'memo' => '...'],
 *   ], 'accrual');
 *
 * - 'account' boleh system_key (string, lihat AccountChart::DEFAULTS) atau id akun.
 * - Idempoten per (dokumen, purpose): posting ulang mengganti jurnal lama.
 *   Baris kosong semua = jurnalnya dihapus.
 * - Modul Akuntansi mati untuk klien ini: tidak terjadi apa-apa, hasil null.
 * - Debit dan kredit harus seimbang (selisih pembulatan <= 1 rupiah
 *   dibebankan ke baris terbesar).
 */
class JournalPoster
{
    public function __construct(protected AccountChart $chart) {}

    public static function enabled(): bool
    {
        return ModuleAccess::active(ModuleAccess::ACCOUNTING);
    }

    /**
     * @param  list<array{account: string|int, debit?: float|int, credit?: float|int, memo?: ?string}>  $lines
     */
    public function post(Model $source, string|DateTimeInterface $date, string $description, array $lines, string $purpose = 'default'): ?JournalEntry
    {
        if (! self::enabled()) {
            return null;
        }

        $lines = $this->normalize($lines);

        return DB::transaction(function () use ($source, $date, $description, $lines, $purpose) {
            $existing = $this->existing($source, $purpose);

            if ($lines === []) {
                $existing?->delete();

                return null;
            }

            $entry = $existing ?? new JournalEntry([
                'code' => JournalEntry::nextCode(),
                'source_type' => $source->getMorphClass(),
                'source_id' => $source->getKey(),
                'purpose' => $purpose,
                'is_manual' => false,
                'user_id' => auth()->id(),
            ]);

            $day = Carbon::parse($date)->toDateString();
            $entry->fill([
                'date' => $day,
                'description' => mb_substr($description, 0, 255),
                'total' => round(array_sum(array_column($lines, 'debit')), 2),
            ])->save();

            $entry->lines()->delete();
            foreach ($lines as $line) {
                $entry->lines()->create($line + ['date' => $day]);
            }

            return $entry;
        });
    }

    public function reverse(Model $source, string $purpose = 'default'): void
    {
        if (! self::enabled()) {
            return;
        }

        $this->existing($source, $purpose)?->delete();
    }

    protected function existing(Model $source, string $purpose): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('purpose', $purpose)
            ->where('is_manual', false)
            ->first();
    }

    /**
     * Gabungkan baris per akun & sisi, buang nol, dan pastikan seimbang.
     *
     * @return list<array{account_id: int, debit: float, credit: float, memo: ?string}>
     */
    public function normalize(array $lines): array
    {
        $out = [];

        foreach ($lines as $line) {
            $debit = round((float) ($line['debit'] ?? 0), 2);
            $credit = round((float) ($line['credit'] ?? 0), 2);

            // Nilai negatif dipindah ke sisi seberangnya.
            if ($debit < 0) {
                [$credit, $debit] = [$credit - $debit, 0.0];
            }
            if ($credit < 0) {
                [$debit, $credit] = [$debit - $credit, 0.0];
            }

            if ($debit == 0.0 && $credit == 0.0) {
                continue;
            }

            $accountId = is_int($line['account']) ? $line['account'] : $this->chart->id($line['account']);
            $out[] = ['account_id' => $accountId, 'debit' => $debit, 'credit' => $credit, 'memo' => $line['memo'] ?? null];
        }

        if ($out === []) {
            return [];
        }

        $difference = round(array_sum(array_column($out, 'debit')) - array_sum(array_column($out, 'credit')), 2);

        if (abs($difference) > 1) {
            throw ValidationException::withMessages(['lines' => 'Jurnal tidak seimbang: selisih debit dan kredit Rp '.number_format($difference, 2, ',', '.').'.']);
        }

        if ($difference != 0.0) {
            // Selisih pembulatan: tambahkan ke sisi yang kurang, baris terbesar.
            $side = $difference > 0 ? 'credit' : 'debit';
            $index = collect($out)->filter(fn ($line) => $line[$side] > 0)->sortByDesc($side)->keys()->first();
            $out[$index][$side] = round($out[$index][$side] + abs($difference), 2);
        }

        return $out;
    }
}

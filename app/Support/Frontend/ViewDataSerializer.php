<?php

namespace App\Support\Frontend;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Support\ViewErrorBag;
use JsonSerializable;
use UnitEnum;

/**
 * Mengubah data yang dikirim controller ke view Blade menjadi JSON untuk
 * tampilan Next.js (/app).
 *
 * Controller, aturan bisnis, scope tenant, dan hak akses tetap yang sama
 * dengan halaman Blade; yang berbeda hanya siapa yang menggambar halaman.
 * Karena view Blade bisa memilih kolom mana yang ditampilkan sementara JSON
 * mengirim semua atribut model yang dimuat, kolom rahasia dibuang di sini:
 *
 *  - $hidden pada model tetap berlaku (password, token, kredensial toko);
 *  - nama kolom yang tampak seperti rahasia selalu dibuang;
 *  - data sensitif (HPP, laba, harga jual, gaji, ...) hanya dikirim ke
 *    pemegang izin fields.<grup>, lihat App\Access\FieldAccess.
 */
class ViewDataSerializer
{
    /** Kunci yang tidak pernah dikirim, apa pun izinnya. */
    protected const SECRET_KEYS = [
        'password', 'remember_token', 'token', 'credentials', 'secret',
        'api_key', 'app_secret', 'partner_key', 'push_key', 'access_token',
        'refresh_token', 'stock_api_token_hash', 'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /** Variabel bersama Blade yang tidak berguna bagi tampilan baru. */
    protected const SKIPPED_VIEW_KEYS = ['__env', 'app', 'errors', 'slot', 'attributes', 'component'];

    protected const MAX_DEPTH = 12;

    /**
     * Kunci data sensitif yang tidak boleh dilihat pengguna ini (HPP, laba,
     * harga jual, gaji, ...), dari App\Access\FieldAccess.
     *
     * @var array<string, string>
     */
    protected array $hiddenFields;

    /** Batas margin minimum aturan harga: tampil untuk prices.update di halaman harga. */
    protected bool $canSeeMinMargin;

    /**
     * @param  string|null  $routeName  Nama rute yang sedang dibuka.
     */
    public function __construct(?\App\Models\User $user = null, ?string $routeName = null)
    {
        $this->hiddenFields = \App\Access\FieldAccess::hiddenKeys($user);

        // Di halaman Pembelian (PO, penerimaan, tagihan), unit_price adalah
        // harga BELI dari pemasok, bukan harga jual. Harga beli dijaga hak
        // akses pembelian itu sendiri, jadi tidak ikut disembunyikan oleh
        // izin harga jual. Tanpa ini staf pembelian melihat total PO tanpa
        // harga satuannya dan form ubah PO kehilangan harganya.
        if ($routeName !== null && (str_starts_with($routeName, 'admin.purchase-orders.') || str_starts_with($routeName, 'admin.purchase-bills.'))) {
            unset($this->hiddenFields['unit_price']);
        }
        $this->canSeeMinMargin = \App\Access\FieldAccess::allows($user, 'profit')
            || ($routeName !== null && str_starts_with($routeName, 'admin.channels.prices')
                && (bool) $user?->can('prices.update'));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function viewData(array $data): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            if (in_array($key, self::SKIPPED_VIEW_KEYS, true) || $value instanceof Closure) {
                continue;
            }

            $out[$key] = $this->value($value, 0);
        }

        return $this->strip($out);
    }

    public function value(mixed $value, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }

        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof DateTimeInterface => Carbon::instance($value)->setTimezone(config('app.timezone'))->toIso8601String(),
            $value instanceof Closure, $value instanceof ViewErrorBag => null,
            $value instanceof Model => $this->model($value, $depth),
            $value instanceof LengthAwarePaginator => [
                'data' => $this->list($value->items(), $depth),
                'meta' => [
                    'current_page' => $value->currentPage(),
                    'last_page' => $value->lastPage(),
                    'per_page' => $value->perPage(),
                    'total' => $value->total(),
                    'from' => $value->firstItem(),
                    'to' => $value->lastItem(),
                ],
            ],
            $value instanceof Paginator => [
                'data' => $this->list($value->items(), $depth),
                'meta' => [
                    'current_page' => $value->currentPage(),
                    'per_page' => $value->perPage(),
                    'has_more' => $value->hasMorePages(),
                    'from' => $value->firstItem(),
                    'to' => $value->lastItem(),
                ],
            ],
            $value instanceof CursorPaginator => [
                'data' => $this->list($value->items(), $depth),
                'meta' => [
                    'per_page' => $value->perPage(),
                    'next_cursor' => $value->nextCursor()?->encode(),
                    'prev_cursor' => $value->previousCursor()?->encode(),
                ],
            ],
            $value instanceof \Illuminate\Support\Collection => $this->iterable($value->all(), $depth),
            $value instanceof Htmlable => $value->toHtml(),
            $value instanceof JsonSerializable => $this->value($value->jsonSerialize(), $depth + 1),
            $value instanceof Arrayable => $this->iterable($value->toArray(), $depth),
            is_array($value) => $this->iterable($value, $depth),
            is_object($value) => $this->iterable(get_object_vars($value), $depth),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    protected function model(Model $model, int $depth): array
    {
        // Relasi diserialisasi lewat value() juga (bukan toArray bawaan),
        // supaya model di dalamnya ikut mendapat frontendAttributes() dan
        // penyaringan kolom rahasia/biaya yang sama.
        $array = $this->localDates($model, $model->attributesToArray());
        $relations = (fn () => $this->getArrayableRelations())->call($model);

        foreach ($relations as $name => $related) {
            $key = $model::$snakeAttributes ? Str::snake($name) : $name;
            $array[$key] = $related === null ? null : $this->value($related, $depth + 1);
        }

        if (method_exists($model, 'frontendAttributes')) {
            $array += $this->iterable($model->frontendAttributes(), $depth);
        }

        return $this->iterable($array, $depth);
    }

    /**
     * toArray() bawaan Laravel menulis tanggal dalam UTC ("...T17:00:00Z"),
     * sehingga kolom tanggal 16 Desember terbaca 15 Desember bila dipotong.
     * Di sini tanggal ditulis dalam zona aplikasi (Asia/Jakarta): kolom
     * `date` menjadi "2026-12-16", kolom waktu menjadi "...T08:30:00+07:00".
     *
     * @param  array<string, mixed>  $array
     * @return array<string, mixed>
     */
    protected function localDates(Model $model, array $array): array
    {
        $dateKeys = array_flip(array_filter($model->getDates(), "is_string"));

        foreach ($array as $key => $value) {
            if ($value === null || ! is_string($key)) {
                continue;
            }

            $isDateOnly = $model->hasCast($key, ['date', 'immutable_date']);
            if (! $isDateOnly && ! isset($dateKeys[$key]) && ! $model->hasCast($key, ['datetime', 'immutable_datetime', 'timestamp'])) {
                continue;
            }

            $date = $model->getAttribute($key);
            if (! $date instanceof DateTimeInterface) {
                continue;
            }

            $local = Carbon::instance($date)->setTimezone(config('app.timezone'));
            $array[$key] = $isDateOnly ? $local->toDateString() : $local->toIso8601String();
        }

        return $array;
    }

    /** @param  iterable<mixed>  $items */
    protected function list(iterable $items, int $depth): array
    {
        $out = [];

        foreach ($items as $item) {
            $out[] = $this->value($item, $depth + 1);
        }

        return $out;
    }

    /** @param  array<mixed>  $items */
    protected function iterable(array $items, int $depth): array
    {
        $out = [];

        foreach ($items as $key => $item) {
            if ($item instanceof Closure) {
                continue;
            }

            $out[$key] = $this->value($item, $depth + 1);
        }

        return $out;
    }

    /**
     * Buang kunci rahasia di semua tingkat.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public function strip(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->forbidden($key)) {
                unset($data[$key]);

                continue;
            }

            if (is_array($value)) {
                $data[$key] = $this->strip($value);
            }
        }

        return $data;
    }

    protected function forbidden(string $key): bool
    {
        $lower = strtolower($key);

        if (in_array($lower, self::SECRET_KEYS, true)
            || str_ends_with($lower, '_secret') || str_ends_with($lower, '_password')
            || (str_ends_with($lower, '_token') && ! str_ends_with($lower, '_expires_at'))) {
            return true;
        }

        if ($lower === 'min_margin_percent') {
            return ! $this->canSeeMinMargin;
        }

        return isset($this->hiddenFields[$lower]);
    }
}

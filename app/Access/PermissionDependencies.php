<?php

namespace App\Access;

/**
 * Izin yang tidak masuk akal tanpa izin lain. Gate menolak izin di kiri
 * bila izin di kanan tidak dimiliki, jadi peran yang tidak boleh melihat
 * harga jual otomatis juga tidak bisa membuka halaman harga atau Ringkasan
 * Bisnis, apa pun yang tercentang.
 *
 * Modul baru boleh menambah baris di sini.
 */
final class PermissionDependencies
{
    /** @var array<string, list<string>> */
    public const DEPENDS = [
        'prices.view' => ['fields.selling_price'],
        'prices.update' => ['fields.selling_price', 'prices.view'],
        'owner-reports.view' => ['fields.selling_price'],
    ];

    /** @return list<string> */
    public static function for(string $ability): array
    {
        return self::DEPENDS[$ability] ?? [];
    }
}

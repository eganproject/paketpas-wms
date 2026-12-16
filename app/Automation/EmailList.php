<?php

namespace App\Automation;

use Closure;

/**
 * Daftar email di satu kotak teks setelan ("a@x.com, b@y.com").
 * Dipisah koma, titik koma, spasi, atau baris baru.
 */
final class EmailList
{
    /** @return list<string> email unik yang sah, huruf kecil */
    public static function parse(?string $value): array
    {
        $emails = preg_split('/[\s,;]+/', strtolower(trim((string) $value)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $emails,
            fn (string $email) => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        )));
    }

    /** Aturan validasi: setiap potongan harus email yang sah, paling banyak 20. */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $parts = preg_split('/[\s,;]+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $invalid = array_filter($parts, fn (string $part) => filter_var($part, FILTER_VALIDATE_EMAIL) === false);

            if ($invalid !== []) {
                $fail('Email tidak sah: '.implode(', ', array_slice($invalid, 0, 3)).'.');
            } elseif (count($parts) > 20) {
                $fail('Paling banyak 20 alamat email.');
            }
        };
    }
}

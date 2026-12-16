<?php

namespace App\Access;

/**
 * Sekelompok kolom data sensitif (mis. HPP, laba, harga jual, gaji) yang
 * hanya boleh dilihat pemegang izin "fields.<kode>".
 *
 * Kunci yang didaftarkan dibuang otomatis dari JSON tampilan (di semua
 * tingkat) dan dari kolom Excel yang ditandai grup ini. Pilih nama kunci
 * yang khas: kunci yang sama di grup mana pun akan ikut dibuang.
 */
final class FieldGroup
{
    private string $code = '';

    private string $description = '';

    /** @param  list<string>  $keys */
    private function __construct(public readonly string $label, public readonly array $keys) {}

    /** @param  list<string>  $keys  nama kolom/kunci JSON, huruf kecil */
    public static function make(string $label, array $keys): self
    {
        return new self($label, array_values(array_map('strtolower', $keys)));
    }

    public function description(string $text): self
    {
        $this->description = $text;

        return $this;
    }

    public function withCode(string $code): self
    {
        $clone = clone $this;
        $clone->code = $code;

        return $clone;
    }

    public function code(): string
    {
        return $this->code;
    }

    public function permission(): string
    {
        return FieldAccess::permission($this->code);
    }

    public function describe(): string
    {
        return $this->description;
    }
}

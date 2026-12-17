<?php

namespace App\Channels\Listings;

/**
 * Deskripsi produk antar marketplace: Shopee memakai teks polos, TikTok
 * Shop memakai HTML sederhana (<p>, <br>, <ul><li>).
 */
final class DescriptionText
{
    /** HTML atau teks → teks polos, baris dipertahankan. */
    public static function plain(string $text): string
    {
        if (! str_contains($text, '<')) {
            return trim(str_replace("\r\n", "\n", $text));
        }

        $text = preg_replace('~<\s*br\s*/?>~i', "\n", $text) ?? $text;
        $text = preg_replace('~<\s*li[^>]*>~i', '- ', $text) ?? $text;
        $text = preg_replace('~</\s*(p|div|li|h[1-6]|ul|ol)\s*>~i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("~[ \t]+\n~", "\n", $text) ?? $text;
        $text = preg_replace("~\n{3,}~", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /** Teks polos → HTML aman (setiap paragraf <p>, baris tunggal <br>). */
    public static function html(string $text): string
    {
        $plain = self::plain($text);

        if ($plain === '') {
            return '';
        }

        $paragraphs = preg_split("~\n{2,}~", $plain) ?: [$plain];

        return implode('', array_map(
            fn ($p) => '<p>'.nl2br(htmlspecialchars($p, ENT_QUOTES | ENT_HTML5, 'UTF-8'), false).'</p>',
            $paragraphs,
        ));
    }
}

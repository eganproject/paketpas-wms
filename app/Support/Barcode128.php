<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Barcode garis Code 128 (ISO/IEC 15417) untuk label SKU dan lokasi rak:
 * terbaca semua scanner laser/CCD murah yang tidak bisa membaca QR.
 *
 * Set B untuk huruf/angka/tanda baca ASCII 32–126; deretan angka genap
 * ≥ 4 (atau seluruh teks angka ≥ 4) dipadatkan ke set C, supaya barcode
 * SKU angka panjang tetap muat di label kecil.
 */
class Barcode128
{
    /** Pola lebar garis/spasi tiap simbol 0–106 (106 = STOP, 7 elemen). */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    private const START_B = 104;

    private const START_C = 105;

    private const CODE_B = 100;

    private const CODE_C = 99;

    private const STOP = 106;

    /** Teks yang bisa dijadikan barcode (ASCII cetak, 1–80 karakter). */
    public static function supports(string $text): bool
    {
        return $text !== '' && strlen($text) <= 80 && preg_match('/^[\x20-\x7E]+$/', $text) === 1;
    }

    /**
     * Deretan lebar modul: elemen ganjil = garis, genap = spasi, dimulai
     * garis. Belum termasuk zona sepi kiri/kanan.
     *
     * @return list<int>
     */
    public static function modules(string $text): array
    {
        if (! self::supports($text)) {
            throw new InvalidArgumentException('Barcode hanya untuk huruf, angka, dan tanda baca tanpa aksen (maks. 80 karakter).');
        }

        $codes = self::encode($text);
        $checksum = $codes[0];
        foreach ($codes as $i => $code) {
            if ($i > 0) {
                $checksum += $i * $code;
            }
        }
        $codes[] = $checksum % 103;
        $codes[] = self::STOP;

        $widths = [];
        foreach ($codes as $code) {
            foreach (str_split(self::PATTERNS[$code]) as $width) {
                $widths[] = (int) $width;
            }
        }

        return $widths;
    }

    /** Lebar total dalam modul, tanpa zona sepi. */
    public static function width(string $text): int
    {
        return array_sum(self::modules($text));
    }

    /**
     * Berkas PNG di storage untuk PDF dompdf, $scale piksel per modul dan
     * zona sepi 10 modul tiap sisi. Gambar dipakai ulang tiap salinan label.
     */
    public static function file(string $text, int $scale = 4, int $height = 120): string
    {
        $png = function_exists('imagecreate');
        $dir = storage_path('app/barcode-cache');
        $path = $dir.'/'.sha1($text."|{$scale}|{$height}").($png ? '.png' : '.svg');

        if (! is_file($path)) {
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }

            file_put_contents($path, $png ? self::png($text, $scale, $height) : self::svg($text), LOCK_EX);
        }

        return $path;
    }

    public static function png(string $text, int $scale = 4, int $height = 120, int $quiet = 10): string
    {
        $modules = self::modules($text);
        $image = imagecreate((array_sum($modules) + 2 * $quiet) * $scale, $height);
        imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);

        $x = $quiet * $scale;
        foreach ($modules as $i => $width) {
            if ($i % 2 === 0) {
                imagefilledrectangle($image, $x, 0, $x + $width * $scale - 1, $height - 1, $black);
            }
            $x += $width * $scale;
        }

        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    public static function svg(string $text, int $quiet = 10): string
    {
        $modules = self::modules($text);
        $full = array_sum($modules) + 2 * $quiet;
        $rects = '';
        $x = $quiet;

        foreach ($modules as $i => $width) {
            if ($i % 2 === 0) {
                $rects .= sprintf('<rect x="%d" y="0" width="%d" height="30"/>', $x, $width);
            }
            $x += $width;
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$full.' 30" width="'.$full.'" height="30" preserveAspectRatio="none" shape-rendering="crispEdges">'
            .'<rect width="'.$full.'" height="30" fill="#fff"/><g fill="#000">'.$rects.'</g></svg>';
    }

    /**
     * Simbol data (start, isi, pindah set) sebelum checksum.
     *
     * @return list<int>
     */
    private static function encode(string $text): array
    {
        $length = strlen($text);
        $digitRun = fn (int $from) => strspn($text, '0123456789', $from);
        // Mulai di set C bila diawali ≥ 4 angka, atau seluruh teks angka genap.
        $first = $digitRun(0);
        $set = $first >= 4 || ($first === $length && $length % 2 === 0) ? 'C' : 'B';
        $codes = [$set === 'C' ? self::START_C : self::START_B];
        $i = 0;

        while ($i < $length) {
            if ($set === 'C') {
                if ($digitRun($i) >= 2) {
                    $codes[] = (int) substr($text, $i, 2);
                    $i += 2;

                    continue;
                }
                $codes[] = self::CODE_B;
                $set = 'B';

                continue;
            }

            // Set B: pindah ke C bila deretan angka di depan cukup panjang.
            // Deretan ganjil: satu angka pertama tetap di B.
            $run = $digitRun($i);
            if ($run >= 4 && ($i + $run === $length || $run >= 6)) {
                if ($run % 2 === 1) {
                    $codes[] = ord($text[$i]) - 32;
                    $i++;
                }
                $codes[] = self::CODE_C;
                $set = 'C';

                continue;
            }

            $codes[] = ord($text[$i]) - 32;
            $i++;
        }

        return $codes;
    }
}

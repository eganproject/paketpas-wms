<?php

namespace Tests\Unit;

use App\Support\Barcode128;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Barcode garis Code 128. Pola yang diharapkan dibandingkan dengan pustaka
 * python-barcode (keluaran identik), dan setiap barcode dibaca balik.
 */
class Barcode128Test extends TestCase
{
    /** Ringkasan pola dari python-barcode (1 = garis, 0 = spasi). */
    public function test_patterns_match_a_reference_encoder(): void
    {
        $this->assertSame(
            '1101001000011011101000101100011101101110111010011011100101000110001000101100010001000110101100010001100011101011',
            $this->bits('SKU-ABC'),
        );
        $this->assertSame('1101001110010110011100100010110001110001011011000010100100011101101100011101011', $this->bits('12345678'));
        $this->assertSame(
            '11010010000101000110001000101100010111011110101100111001000101100011100010110111001001101100011101011',
            $this->bits('AB123456'),
        );
    }

    #[DataProvider('texts')]
    public function test_every_barcode_reads_back_to_its_text(string $text): void
    {
        $this->assertSame($text, $this->decode(Barcode128::modules($text)));
    }

    public static function texts(): array
    {
        return [['KAOS-HTM'], ['A-01-02'], ['8991234567890'], ['12345'], ['X1234567Y'], ['rak 3/b'], ['7']];
    }

    public function test_accented_or_empty_text_is_refused(): void
    {
        $this->assertFalse(Barcode128::supports('KAOS-É'));
        $this->assertFalse(Barcode128::supports(''));
        $this->expectException(InvalidArgumentException::class);
        Barcode128::modules('KAOS-É');
    }

    private function bits(string $text): string
    {
        $out = '';
        foreach (Barcode128::modules($text) as $i => $width) {
            $out .= str_repeat($i % 2 ? '0' : '1', $width);
        }

        return $out;
    }

    /** Pembaca Code 128 sederhana: pola → simbol, periksa checksum, susun teks. */
    private function decode(array $modules): string
    {
        $patterns = (new \ReflectionClassConstant(Barcode128::class, 'PATTERNS'))->getValue();
        $lookup = array_flip($patterns);
        $symbols = [];
        for ($i = 0; $i + 6 <= count($modules) - 7; $i += 6) {
            $symbols[] = $lookup[implode('', array_slice($modules, $i, 6))];
        }
        $this->assertSame('2331112', implode('', array_slice($modules, -7)));

        $check = array_pop($symbols);
        $sum = $symbols[0];
        foreach ($symbols as $i => $s) {
            $sum += $i > 0 ? $i * $s : 0;
        }
        $this->assertSame($sum % 103, $check);

        $set = $symbols[0] === 105 ? 'C' : 'B';
        $text = '';
        foreach (array_slice($symbols, 1) as $s) {
            if ($s === 99 || $s === 100) {
                $set = $s === 99 ? 'C' : 'B';
            } else {
                $text .= $set === 'C' ? sprintf('%02d', $s) : chr($s + 32);
            }
        }

        return $text;
    }
}

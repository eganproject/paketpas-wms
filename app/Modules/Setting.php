<?php

namespace App\Modules;

use InvalidArgumentException;

/**
 * Satu setelan modul yang bisa diatur klien sendiri di halaman
 * Pengaturan Modul. Dibuat lewat konstruktor statis yang fasih:
 *
 *     Setting::boolean('payroll.bpjs_kesehatan', 'Pakai BPJS Kesehatan')
 *         ->default(true)
 *         ->help('Potongan dan iuran BPJS Kesehatan dihitung di slip gaji.');
 *
 * Nilai disimpan sebagai teks di app_settings (per tenant) dengan kunci yang
 * sama persis, lalu dibaca kembali sudah bertipe lewat cast().
 */
final class Setting
{
    public const BOOLEAN = 'boolean';

    public const INTEGER = 'integer';

    public const DECIMAL = 'decimal';

    public const SELECT = 'select';

    public const TEXT = 'text';

    private mixed $default = null;

    private ?string $help = null;

    private ?float $min = null;

    private ?float $max = null;

    private ?string $suffix = null;

    private ?string $requires = null;

    private ?string $section = null;

    private int $maxLength = 255;

    /** @var array<int, mixed> aturan validasi tambahan */
    private array $extraRules = [];

    /** @param  array<string, string>  $options */
    private function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $type,
        private readonly array $options = [],
    ) {
        if (! preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/', $key)) {
            throw new InvalidArgumentException("Kunci setelan tidak sah: {$key} (pakai modul.nama).");
        }
    }

    public static function boolean(string $key, string $label): self
    {
        return (new self($key, $label, self::BOOLEAN))->default(false);
    }

    public static function integer(string $key, string $label): self
    {
        return (new self($key, $label, self::INTEGER))->default(0);
    }

    public static function decimal(string $key, string $label): self
    {
        return (new self($key, $label, self::DECIMAL))->default(0.0);
    }

    /** @param  array<string, string>  $options  nilai => label */
    public static function select(string $key, string $label, array $options): self
    {
        if ($options === []) {
            throw new InvalidArgumentException("Setelan pilihan {$key} butuh minimal satu pilihan.");
        }

        return (new self($key, $label, self::SELECT, $options))->default((string) array_key_first($options));
    }

    public static function text(string $key, string $label): self
    {
        return (new self($key, $label, self::TEXT))->default('');
    }

    public function default(mixed $value): self
    {
        $this->default = $value;

        return $this;
    }

    public function help(string $text): self
    {
        $this->help = $text;

        return $this;
    }

    public function min(float|int $min): self
    {
        $this->min = (float) $min;

        return $this;
    }

    public function max(float|int $max): self
    {
        $this->max = (float) $max;

        return $this;
    }

    /**
     * Aturan validasi Laravel tambahan, mis. memeriksa daftar email.
     *
     * @param  array<int, mixed>  $rules
     */
    public function validateWith(array $rules): self
    {
        $this->extraRules = [...$this->extraRules, ...$rules];

        return $this;
    }

    public function maxLength(int $length): self
    {
        $this->maxLength = $length;

        return $this;
    }

    /** Satuan di belakang angka, mis. "hari" atau "%". */
    public function suffix(string $suffix): self
    {
        $this->suffix = $suffix;

        return $this;
    }

    /**
     * Setelan ini hanya tampil dan berlaku bila setelan boolean lain
     * menyala. Selama induknya mati, get() mengembalikan nilai bawaan.
     */
    public function requires(string $booleanKey): self
    {
        $this->requires = $booleanKey;

        return $this;
    }

    /** Subjudul pengelompokan di dalam kartu modul. */
    public function section(string $title): self
    {
        $this->section = $title;

        return $this;
    }

    public function defaultValue(): mixed
    {
        return $this->cast($this->default === null ? null : $this->serialize($this->default));
    }

    public function requiresKey(): ?string
    {
        return $this->requires;
    }

    /** @return array<string, string> */
    public function options(): array
    {
        return $this->options;
    }

    /**
     * Teks tersimpan -> nilai bertipe. Nilai rusak/di luar batas jatuh ke
     * nilai bawaan atau dijepit ke batas, supaya modul tidak pernah
     * menerima nilai yang tidak sah dari basis data.
     */
    public function cast(?string $raw): mixed
    {
        if ($raw === null) {
            return $this->default === null ? null : $this->castDefault();
        }

        return match ($this->type) {
            self::BOOLEAN => in_array(strtolower($raw), ['1', 'true', 'on', 'yes'], true),
            self::INTEGER => is_numeric($raw) ? (int) $this->clamp((int) round((float) $raw)) : $this->castDefault(),
            self::DECIMAL => is_numeric($raw) ? (float) $this->clamp((float) $raw) : $this->castDefault(),
            self::SELECT => array_key_exists($raw, $this->options) ? $raw : $this->castDefault(),
            default => $raw,
        };
    }

    /** Nilai bertipe -> teks untuk disimpan. */
    public function serialize(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($this->type) {
            self::BOOLEAN => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            self::INTEGER => (string) (int) $value,
            self::DECIMAL => rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.'),
            default => (string) $value,
        };
    }

    /**
     * Aturan validasi Laravel untuk nilai yang dikirim form.
     *
     * @return array<int, mixed>
     */
    public function rules(): array
    {
        $rules = match ($this->type) {
            self::BOOLEAN => ['boolean'],
            self::INTEGER => ['integer'],
            self::DECIMAL => ['numeric'],
            self::SELECT => [\Illuminate\Validation\Rule::in(array_map('strval', array_keys($this->options)))],
            default => ['string', 'max:'.$this->maxLength],
        };

        if (in_array($this->type, [self::INTEGER, self::DECIMAL], true)) {
            if ($this->min !== null) {
                $rules[] = 'min:'.$this->numberString($this->min);
            }
            if ($this->max !== null) {
                $rules[] = 'max:'.$this->numberString($this->max);
            }
        }

        return array_merge(['nullable'], $rules, $this->extraRules);
    }

    /** @return array<string, mixed> */
    public function toArray(mixed $value): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'help' => $this->help,
            'section' => $this->section,
            'default' => $this->defaultValue(),
            'value' => $value,
            'min' => $this->min,
            'max' => $this->max,
            'suffix' => $this->suffix,
            'requires' => $this->requires,
            'options' => collect($this->options)
                ->map(fn (string $label, string|int $value) => ['value' => (string) $value, 'label' => $label])
                ->values()
                ->all(),
        ];
    }

    private function castDefault(): mixed
    {
        $default = $this->default;

        return match ($this->type) {
            self::BOOLEAN => (bool) $default,
            self::INTEGER => (int) $default,
            self::DECIMAL => (float) $default,
            default => (string) $default,
        };
    }

    private function clamp(int|float $value): int|float
    {
        if ($this->min !== null && $value < $this->min) {
            $value = $this->type === self::INTEGER ? (int) ceil($this->min) : $this->min;
        }
        if ($this->max !== null && $value > $this->max) {
            $value = $this->type === self::INTEGER ? (int) floor($this->max) : $this->max;
        }

        return $value;
    }

    private function numberString(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    }
}

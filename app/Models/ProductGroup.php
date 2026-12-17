<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Produk induk: nama, kategori, dan gambar utama bagi sekumpulan varian.
 *
 * Induk tidak punya stok. Setiap varian adalah baris products biasa dengan
 * SKU dan saldonya sendiri, jadi induk hanyalah pengelompokan untuk tampilan.
 */
class ProductGroup extends Model
{
    use \App\Tenancy\BelongsToTenant;

    protected $fillable = [
        'name',
        'category',
        'unit',
        'description',
        'option1_name',
        'option2_name',
        'image_path',
        'is_active',
        'options',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'options' => 'array',
        ];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(Product::class)->orderBy('option1')->orderBy('option2')->orderBy('id');
    }

    public function hasSecondOption(): bool
    {
        return filled($this->option2_name);
    }

    /** @return array<string, mixed> Nilai turunan untuk tampilan Next.js. */
    public function frontendAttributes(): array
    {
        return [
            'image_url' => $this->imageUrl(),
            'has_second_option' => $this->hasSecondOption(),
            // Foto per opsi variasi pertama, mis. {"Merah": "https://..."}.
            'option_images' => (object) collect($this->options['option1'] ?? [])
                ->filter(fn ($option) => filled($option['image_path'] ?? null))
                ->mapWithKeys(fn ($option) => [$option['value'] => Storage::disk('public')->url($option['image_path'])])
                ->all(),
        ];
    }

    /**
     * Opsi satu variasi secara berurutan, mis. ["Merah", "Biru"].
     *
     * Induk lama yang belum menyimpan daftar opsi membacanya dari variannya
     * sendiri, urut sesuai waktu dibuat. Butuh relasi variants.
     *
     * @return list<string>
     */
    public function optionValues(int $tier): array
    {
        $key = "option{$tier}";

        if ($tier === 2 && ! $this->hasSecondOption()) {
            return [];
        }

        $stored = is_array($this->options[$key] ?? null);
        $listed = collect($stored ? $this->options[$key] : [])->pluck('value');

        // Varian aktif yang opsinya belum tercatat (mis. diubah lewat form
        // satu varian) tetap muncul. Varian nonaktif hanya dipakai untuk
        // induk lama yang belum punya daftar opsi.
        $fromVariants = $this->variants
            ->when($stored, fn ($variants) => $variants->where('is_active', true))
            ->sortBy('id')
            ->pluck($key);

        return $listed->merge($fromVariants)
            ->map(fn ($value) => trim((string) $value))
            ->filter(fn ($value) => $value !== '')
            ->unique(fn ($value) => mb_strtolower($value))
            ->values()
            ->all();
    }

    /**
     * Berkas foto untuk satu opsi variasi pertama, jatuh ke gambar utama.
     */
    public function imagePathFor(?string $option1): ?string
    {
        if (filled($option1)) {
            $needle = mb_strtolower(trim($option1));

            foreach ($this->options['option1'] ?? [] as $option) {
                if (mb_strtolower(trim((string) ($option['value'] ?? ''))) === $needle && filled($option['image_path'] ?? null)) {
                    return $option['image_path'];
                }
            }
        }

        return $this->image_path;
    }

    public function imageUrlFor(?string $option1): ?string
    {
        $path = $this->imagePathFor($option1);

        return $path ? Storage::disk('public')->url($path) : null;
    }

    public function imageUrl(): ?string
    {
        return $this->image_path ? Storage::disk('public')->url($this->image_path) : null;
    }

    /**
     * Tulis ulang nama dan kategori setiap varian dari induknya.
     *
     * Nama lengkap varian ("Kaos Polos - Merah / L") sengaja disimpan di
     * products.name. Puluhan layar, laporan, export, dan pencarian sudah
     * membaca kolom itu, sehingga semuanya langsung menampilkan nama varian
     * tanpa perlu diubah satu per satu.
     */
    public function syncVariants(): void
    {
        $this->variants()->get()->each(function (Product $variant) {
            $variant->setRelation('group', $this);
            $variant->fillFromGroup();
            $variant->saveQuietly();
        });
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
            ->whereLike('name', "%{$term}%")
            ->orWhereLike('category', "%{$term}%")
            ->orWhereHas('variants', fn (Builder $query) => $query
                ->whereLike('sku', "%{$term}%")
                ->orWhereLike('barcode', "%{$term}%"))));
    }

    /**
     * Label varian dari dua nilai atributnya, mis. "Merah / L".
     */
    public static function label(?string $option1, ?string $option2): string
    {
        return collect([$option1, $option2])
            ->map(fn ($value) => trim((string) $value))
            ->filter(fn ($value) => $value !== '')
            ->implode(' / ');
    }

    /**
     * Nama lengkap varian, mis. "Kaos Polos - Merah / L".
     */
    public function variantName(?string $option1, ?string $option2): string
    {
        $label = static::label($option1, $option2);

        return $label === '' ? $this->name : "{$this->name} - {$label}";
    }
}

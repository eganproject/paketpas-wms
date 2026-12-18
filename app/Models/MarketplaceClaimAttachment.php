<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Bukti klaim (foto, video kemas/unboxing, dokumen). Disimpan di disk
 * privat dan hanya bisa dibuka lewat route yang memeriksa izin.
 */
class MarketplaceClaimAttachment extends Model
{
    use BelongsToTenant;

    public const DISK = 'local';

    public const DIR = 'claims';

    public const KINDS = [
        'photo' => 'Foto',
        'video' => 'Video',
        'document' => 'Dokumen',
    ];

    protected $fillable = ['marketplace_claim_id', 'kind', 'path', 'original_name', 'mime', 'size', 'note', 'user_id'];

    protected $hidden = ['path'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    protected static function booted(): void
    {
        static::deleted(fn (self $file) => Storage::disk(self::DISK)->delete($file->path));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function storeFor(MarketplaceClaim $claim, UploadedFile $file, ?string $note, ?int $userId): self
    {
        $mime = (string) $file->getMimeType();
        $kind = match (true) {
            str_starts_with($mime, 'image/') => 'photo',
            str_starts_with($mime, 'video/') => 'video',
            default => 'document',
        };

        $path = $file->store(TenantContext::current()->storageDir(self::DIR.'/'.now()->format('Y/m')), self::DISK);

        return $claim->attachments()->create([
            'kind' => $kind,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName() ?: 'bukti', 0, 255),
            'mime' => mb_substr($mime, 0, 100),
            'size' => (int) $file->getSize(),
            'note' => $note,
            'user_id' => $userId,
        ]);
    }

    /** @return array<string, mixed> */
    public function frontendAttributes(): array
    {
        return [
            'kind_label' => self::KINDS[$this->kind] ?? $this->kind,
            'url' => route('admin.claims.attachments.show', [$this->marketplace_claim_id, $this->id], false),
        ];
    }
}

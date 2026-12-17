<?php

namespace App\Jobs\Channels;

use App\Billing\ModuleAccess;
use App\Channels\Listings\ListingPublisher;
use App\Models\ChannelAccount;
use App\Models\ListingCopyBatch;
use App\Models\ListingCopyItem;
use Illuminate\Contracts\Queue\ShouldBeUnique;

/**
 * Antrean Salin & Terbitkan Produk: kerjakan beberapa produk dari satu
 * kiriman (config channels.listing_studio.per_run), lalu antrekan diri lagi
 * sampai semua selesai. Satu kiriman diproses satu pekerjaan saja.
 *
 * Batas laju/token/jaringan: produk yang sedang dikerjakan kembali
 * "menunggu" dan pekerjaan diulang nanti (lihat ChannelAccountJob).
 */
class ProcessListingCopyBatch extends ChannelAccountJob implements ShouldBeUnique
{
    public int $uniqueFor = 600;

    public int $tries = 50;

    public function __construct(int $tenantId, int $accountId, public int $batchId, string $trigger = 'manual')
    {
        parent::__construct($tenantId, $accountId, $trigger);
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':batch:'.$this->batchId;
    }

    protected function budget(): string
    {
        return 'publish';
    }

    protected function operation(): string
    {
        return 'listing_copy';
    }

    public function process(ListingPublisher $publisher): void
    {
        $batch = ListingCopyBatch::query()->with(['targetAccount', 'sourceAccount'])->find($this->batchId);

        if ($batch === null || $batch->status === ListingCopyBatch::STATUS_DONE) {
            return;
        }

        // Modul ditutup dari dashboard pemilik: kiriman berhenti di tempat.
        if (! ModuleAccess::active(ModuleAccess::LISTING_STUDIO)) {
            return;
        }

        $more = false;

        $this->runForAccount(function (ChannelAccount $account) use ($batch, $publisher, &$more) {
            if ($batch->started_at === null) {
                $batch->forceFill(['started_at' => now(), 'status' => ListingCopyBatch::STATUS_RUNNING])->save();
            }

            $perRun = max(1, (int) config('channels.listing_studio.per_run', 5));
            $items = $batch->items()
                ->whereIn('status', [ListingCopyItem::STATUS_PENDING, ListingCopyItem::STATUS_PROCESSING])
                ->orderBy('id')
                ->limit($perRun)
                ->get();
            $done = 0;

            try {
                foreach ($items as $item) {
                    $publisher->process($item, $batch);
                    $done++;
                }
            } finally {
                $batch->refreshCounts();
            }

            $more = $batch->status !== ListingCopyBatch::STATUS_DONE;

            return ['success', $done, "Kiriman #{$batch->id}: {$batch->succeeded} berhasil, {$batch->failed} gagal, {$batch->skipped} dilewati"];
        });

        if ($more) {
            static::dispatch((int) $this->tenantId, $this->accountId, $this->batchId, $this->trigger)->delay(now()->addSeconds(5));
        }
    }
}

<?php

namespace App\Providers;

use App\Accounting\AccountChart;
use App\Accounting\AutoJournal;
use App\Accounting\JournalPoster;
use App\Events\InventoryDocumentPosted;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Menyambungkan dokumen operasional ke jurnal otomatis (modul Akuntansi).
 * Bila modulnya mati untuk klien, pendengar ini tidak melakukan apa-apa.
 */
class AccountingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AccountChart::class);
        $this->app->scoped(JournalPoster::class);
        $this->app->scoped(AutoJournal::class);
    }

    public function boot(): void
    {
        Event::listen(InventoryDocumentPosted::class, fn (InventoryDocumentPosted $event) => app(AutoJournal::class)->sync($event->document));

        StockMovement::created(fn (StockMovement $movement) => app(AutoJournal::class)->queueMovement($movement));
    }
}

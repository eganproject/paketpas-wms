<?php

use App\Models\ChannelPricePush;
use App\Models\ChannelStockSync;
use App\Models\ChannelSyncRun;
use App\Models\ChannelWebhookEvent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Sinkron marketplace (lihat docs/CHANNELS.md dan docs/SHOPEE.md).
 * Hanya terdaftar bila CHANNEL_SYNC_ENABLED=true; bawaannya mati, jadi
 * tidak ada panggilan terjadwal ke marketplace sampai sengaja dinyalakan.
 */
if (config('channels.sync_enabled')) {
    Schedule::command('channels:dispatch')->everyMinute()->withoutOverlapping(5)->name('channels-dispatch');
    Schedule::command('model:prune', ['--model' => [
        ChannelSyncRun::class,
        ChannelStockSync::class,
        ChannelPricePush::class,
        ChannelWebhookEvent::class,
    ]])->dailyAt('02:40')->name('channels-prune');
}

// Langganan & tagihan: invoice, perpanjangan, tunggakan, penangguhan.
// Mati sampai BILLING_SCHEDULER_ENABLED=true (lihat docs/BILLING.md).
if (config('billing.scheduler_enabled')) {
    Schedule::command('billing:run')->dailyAt('01:00')->withoutOverlapping(60)->onOneServer()->name('billing-run');
}

// Modul Akuntansi baru terbuka (dari dashboard pemilik, paket, atau
// langganan): dokumen selama tertutup ikut dijurnal. Ringan bila tidak ada
// yang berubah (satu baca setelan per klien).
Schedule::command('accounting:catch-up')->everyFiveMinutes()->withoutOverlapping(60)->onOneServer()->name('accounting-catch-up');

// Otomatisasi opsional per klien (restock, perencanaan produksi, laporan
// harian, pengingat batas kirim). Semua bawaan mati; lihat docs/OTOMATISASI.md.
Schedule::command('automation:run')->everyTenMinutes()->withoutOverlapping(30)->onOneServer()->name('automation-run');

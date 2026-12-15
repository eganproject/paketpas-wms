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

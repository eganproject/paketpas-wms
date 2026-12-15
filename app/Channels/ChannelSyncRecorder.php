<?php

namespace App\Channels;

use App\Models\ChannelAccount;
use App\Models\ChannelSyncRun;
use Throwable;

/** Menulis riwayat sinkron (channel_sync_runs). Galat selalu disensor. */
class ChannelSyncRecorder
{
    public function start(ChannelAccount $account, string $operation, string $trigger): ChannelSyncRun
    {
        return ChannelSyncRun::create([
            'channel_account_id' => $account->id,
            'operation' => $operation,
            'trigger' => $trigger,
            'status' => 'running',
            'started_at' => now(),
        ]);
    }

    public function finish(ChannelSyncRun $run, string $status, int $items = 0, ?string $summary = null): ChannelSyncRun
    {
        $run->forceFill([
            'status' => $status,
            'items_count' => $items,
            'summary' => $summary === null ? null : mb_substr($summary, 0, 500),
            'finished_at' => now(),
            'duration_ms' => $this->duration($run),
        ])->save();

        return $run;
    }

    public function fail(ChannelSyncRun $run, string $status, Throwable|string $error, ChannelAccount $account, int $items = 0): ChannelSyncRun
    {
        $run->forceFill([
            'status' => $status,
            'items_count' => $items,
            'error' => SecretRedactor::message($error, $account, 1000),
            'finished_at' => now(),
            'duration_ms' => $this->duration($run),
        ])->save();

        return $run;
    }

    private function duration(ChannelSyncRun $run): int
    {
        return max(0, (int) round($run->started_at->diffInMilliseconds(now(), true)));
    }
}

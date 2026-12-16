<?php

namespace App\Platform;

use App\Models\PlatformAuditLog;
use App\Models\Tenant;
use App\Models\User;

/**
 * Mencatat tindakan admin platform ke platform_audit_logs. Gagal mencatat
 * tidak boleh menggagalkan tindakannya, jadi galat ditelan dan dilaporkan.
 */
class PlatformAudit
{
    /**
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes  kolom => [lama, baru]
     */
    public static function record(Tenant|int|null $tenant, string $action, string $description, array $changes = [], ?User $by = null): void
    {
        $by ??= auth()->user();

        try {
            PlatformAuditLog::query()->create([
                'client_tenant_id' => $tenant instanceof Tenant ? $tenant->id : $tenant,
                'user_id' => $by?->id,
                'user_name' => $by?->name,
                'action' => mb_substr($action, 0, 60),
                'description' => mb_substr($description, 0, 255),
                'changes' => $changes === [] ? null : $changes,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Selisih atribut model sebelum/sesudah, untuk dicatat.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $key => $value) {
            $old = $before[$key] ?? null;

            if ($old != $value) {
                $changes[$key] = [$old, $value];
            }
        }

        return $changes;
    }
}

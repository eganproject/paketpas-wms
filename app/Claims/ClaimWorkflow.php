<?php

namespace App\Claims;

use App\Models\MarketplaceClaim;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Perpindahan status klaim beserta riwayat dan jurnalnya. */
class ClaimWorkflow
{
    public function __construct(private readonly ClaimJournal $journal) {}

    /**
     * @param  array{note?: ?string, external_claim_ref?: ?string, approved_amount?: float|int|string|null,
     *     received_amount?: float|int|string|null, received_date?: ?string}  $data
     */
    public function move(MarketplaceClaim $claim, string $to, array $data, ?User $user): MarketplaceClaim
    {
        if (! $claim->canMoveTo($to)) {
            throw ValidationException::withMessages(['status' => 'Klaim berstatus "'.(MarketplaceClaim::STATUSES[$claim->status] ?? $claim->status).'" tidak bisa diubah ke "'.(MarketplaceClaim::STATUSES[$to] ?? $to).'".']);
        }

        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $from = $claim->status;

        $changes = match ($to) {
            MarketplaceClaim::STATUS_SUBMITTED => [
                'submitted_at' => $claim->submitted_at ?? now(),
                'external_claim_ref' => filled($data['external_claim_ref'] ?? null) ? $data['external_claim_ref'] : $claim->external_claim_ref,
                'resolved_at' => null,
            ],
            MarketplaceClaim::STATUS_APPROVED => [
                'approved_amount' => $this->amount($data['approved_amount'] ?? null) ?? (float) $claim->claimed_amount,
                'resolved_at' => null,
            ],
            MarketplaceClaim::STATUS_PAID => $this->paid($claim, $data),
            MarketplaceClaim::STATUS_REJECTED => $note === null
                ? throw ValidationException::withMessages(['note' => 'Tulis alasan penolakan dari marketplace/kurir.'])
                : ['resolved_at' => now(), 'resolution_note' => $note, 'approved_amount' => 0],
            MarketplaceClaim::STATUS_CANCELLED => $note === null
                ? throw ValidationException::withMessages(['note' => 'Tulis alasan klaim dibatalkan, mis. barang ternyata kembali.'])
                : ['resolved_at' => now(), 'resolution_note' => $note],
            default => ['resolved_at' => null],
        };

        if ($from === MarketplaceClaim::STATUS_PAID) {
            // Dibuka lagi dari "Dana diterima": dana dicatat ulang saat selesai lagi.
            $changes += ['received_amount' => null, 'received_date' => null];
        }

        return DB::transaction(function () use ($claim, $to, $from, $changes, $note, $user) {
            $claim->fill($changes + ['status' => $to])->save();
            $claim->events()->create([
                'from_status' => $from,
                'to_status' => $to,
                'note' => $note,
                'user_id' => $user?->id,
            ]);
            $this->journal->sync($claim);

            return $claim;
        });
    }

    /** @return array<string, mixed> */
    private function paid(MarketplaceClaim $claim, array $data): array
    {
        $received = $this->amount($data['received_amount'] ?? null);

        if ($received === null) {
            throw ValidationException::withMessages(['received_amount' => 'Isi jumlah dana klaim yang diterima.']);
        }

        return [
            'received_amount' => $received,
            'received_date' => $data['received_date'] ?? today()->toDateString(),
            'approved_amount' => $claim->approved_amount ?? $received,
            'resolved_at' => now(),
        ];
    }

    private function amount(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : round(max(0, (float) $value), 2);
    }
}

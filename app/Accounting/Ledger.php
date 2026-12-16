<?php

namespace App\Accounting;

use App\Models\Account;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saldo akun dari jurnal (yang tidak dibatalkan) untuk laporan keuangan.
 */
class Ledger
{
    public function __construct(protected AccountChart $chart) {}

    /**
     * Mutasi debit/kredit per akun dalam rentang tanggal (null = tanpa batas).
     *
     * @return Collection<int, object{account_id: int, debit: float, credit: float}>
     */
    public function totals(?string $from, ?string $to): Collection
    {
        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.tenant_id', TenantContext::current()->require())
            ->whereNull('journal_entries.voided_at')
            ->when($from, fn ($query) => $query->whereDate('journal_lines.date', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('journal_lines.date', '<=', $to))
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, COALESCE(SUM(journal_lines.debit), 0) as debit, COALESCE(SUM(journal_lines.credit), 0) as credit')
            ->get()
            ->keyBy('account_id')
            ->map(fn ($row) => (object) ['account_id' => (int) $row->account_id, 'debit' => round((float) $row->debit, 2), 'credit' => round((float) $row->credit, 2)]);
    }

    /**
     * Akun beserta saldonya (positif = saldo normal).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function balances(?string $from, ?string $to, ?array $types = null): Collection
    {
        $this->chart->ensure();
        $totals = $this->totals($from, $to);

        return Account::query()
            ->when($types, fn ($query) => $query->whereIn('type', $types))
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($totals) {
                $row = $totals->get($account->id);
                $debit = $row->debit ?? 0.0;
                $credit = $row->credit ?? 0.0;

                return [
                    'id' => $account->id,
                    'code' => $account->code,
                    'name' => $account->name,
                    'type' => $account->type,
                    'system_key' => $account->system_key,
                    'is_active' => $account->is_active,
                    'description' => $account->description,
                    'debit' => $debit,
                    'credit' => $credit,
                    'balance' => round($account->isDebitNormal() ? $debit - $credit : $credit - $debit, 2),
                ];
            });
    }

    /** Laba bersih (pendapatan - beban) dalam rentang. */
    public function netIncome(?string $from, ?string $to): float
    {
        $rows = $this->balances($from, $to, ['revenue', 'expense']);

        return round($rows->where('type', 'revenue')->sum('balance') - $rows->where('type', 'expense')->sum('balance'), 2);
    }
}

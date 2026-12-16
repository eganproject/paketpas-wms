<?php

namespace App\Http\Controllers\Admin\Accounting;

use App\Accounting\Ledger;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class FinancialReportController extends Controller implements HasMiddleware
{
    public function __construct(protected Ledger $ledger) {}

    public static function middleware(): array
    {
        return [new Middleware('can:financial-reports.view')];
    }

    public function trialBalance(Request $request): View
    {
        $to = $this->date($request->input('to'), today());
        $rows = $this->ledger->balances(null, $to)->filter(fn ($row) => $row['debit'] != 0 || $row['credit'] != 0)->values()
            ->map(fn ($row) => $row + [
                'debit_balance' => max(0, round($row['debit'] - $row['credit'], 2)),
                'credit_balance' => max(0, round($row['credit'] - $row['debit'], 2)),
            ]);

        return view('admin.financial-reports.trial-balance', [
            'to' => $to,
            'rows' => $rows,
            'total_debit' => round($rows->sum('debit_balance'), 2),
            'total_credit' => round($rows->sum('credit_balance'), 2),
        ]);
    }

    public function profitLoss(Request $request): View
    {
        $from = $this->date($request->input('from'), today()->startOfMonth());
        $to = $this->date($request->input('to'), today());
        $rows = $this->ledger->balances($from, $to, ['revenue', 'expense'])->filter(fn ($row) => $row['balance'] != 0)->values();

        $revenue = $rows->where('type', 'revenue');
        $cogsKeys = ['cogs', 'inventory_adjustment', 'production_loss', 'freight_in'];
        $cogs = $rows->where('type', 'expense')->filter(fn ($row) => in_array($row['system_key'], $cogsKeys, true) || str_starts_with($row['code'], '5'));
        $expenses = $rows->where('type', 'expense')->reject(fn ($row) => $cogs->contains('id', $row['id']));

        $totalRevenue = round($revenue->sum('balance'), 2);
        $totalCogs = round($cogs->sum('balance'), 2);
        $totalExpenses = round($expenses->sum('balance'), 2);

        return view('admin.financial-reports.profit-loss', [
            'from' => $from,
            'to' => $to,
            'revenue' => $revenue->values(),
            'cogs' => $cogs->values(),
            'expenses' => $expenses->values(),
            'total_revenue' => $totalRevenue,
            'total_cogs' => $totalCogs,
            'gross_profit' => round($totalRevenue - $totalCogs, 2),
            'total_expenses' => $totalExpenses,
            'net_income' => round($totalRevenue - $totalCogs - $totalExpenses, 2),
        ]);
    }

    public function balanceSheet(Request $request): View
    {
        $to = $this->date($request->input('to'), today());
        $rows = $this->ledger->balances(null, $to, ['asset', 'liability', 'equity'])->filter(fn ($row) => $row['balance'] != 0)->values();
        // Laba yang belum ditutup ke Laba Ditahan tampil sebagai baris sendiri.
        $earnings = $this->ledger->netIncome(null, $to);

        $assets = round($rows->where('type', 'asset')->sum('balance'), 2);
        $liabilities = round($rows->where('type', 'liability')->sum('balance'), 2);
        $equity = round($rows->where('type', 'equity')->sum('balance') + $earnings, 2);

        return view('admin.financial-reports.balance-sheet', [
            'to' => $to,
            'assets' => $rows->where('type', 'asset')->values(),
            'liabilities' => $rows->where('type', 'liability')->values(),
            'equity' => $rows->where('type', 'equity')->values(),
            'current_earnings' => $earnings,
            'total_assets' => $assets,
            'total_liabilities' => $liabilities,
            'total_equity' => $equity,
            'difference' => round($assets - $liabilities - $equity, 2),
        ]);
    }

    protected function date(?string $value, Carbon $default): string
    {
        try {
            return $value ? Carbon::parse($value)->toDateString() : $default->toDateString();
        } catch (\Throwable) {
            return $default->toDateString();
        }
    }
}

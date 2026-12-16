<?php

namespace App\Http\Controllers\Admin\Accounting;

use App\Accounting\Ledger;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\JournalLine;
use App\Support\Listing;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AccountController extends Controller implements HasMiddleware
{
    public function __construct(protected Ledger $ledger) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:accounts.view', only: ['index']),
            new Middleware('can:journals.view', only: ['show']),
            new Middleware('can:accounts.update', only: ['store', 'update']),
        ];
    }

    public function index(): View
    {
        return view('admin.accounts.index', [
            'accounts' => $this->ledger->balances(null, null),
            'types' => collect(Account::TYPES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
        ]);
    }

    /** Buku besar satu akun. */
    public function show(Request $request, Account $account): View
    {
        $from = $request->input('from') ?: today()->startOfMonth()->toDateString();
        $to = $request->input('to') ?: today()->toDateString();

        $opening = $this->ledger->totals(null, \Illuminate\Support\Carbon::parse($from)->subDay()->toDateString())->get($account->id);
        $openingBalance = $opening ? round($account->isDebitNormal() ? $opening->debit - $opening->credit : $opening->credit - $opening->debit, 2) : 0.0;

        $lines = JournalLine::query()
            ->where('account_id', $account->id)
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->whereHas('entry', fn ($query) => $query->whereNull('voided_at'))
            ->with('entry:id,code,description,source_type,source_id,is_manual')
            ->orderBy('date')->orderBy('id')
            ->get();

        $running = $openingBalance;
        $rows = $lines->map(function (JournalLine $line) use (&$running, $account) {
            $running = round($running + ($account->isDebitNormal() ? $line->debit - $line->credit : $line->credit - $line->debit), 2);

            return [
                'id' => $line->id,
                'date' => $line->date->toDateString(),
                'entry_id' => $line->journal_entry_id,
                'code' => $line->entry?->code,
                'description' => $line->memo ?: $line->entry?->description,
                'debit' => $line->debit,
                'credit' => $line->credit,
                'balance' => $running,
            ];
        });

        return view('admin.accounts.show', [
            'account' => $account,
            'from' => $from,
            'to' => $to,
            'opening_balance' => $openingBalance,
            'closing_balance' => $running,
            'rows' => $rows,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $account = Account::create($this->validated($request, null));

        return back()->with('success', "Akun {$account->code} {$account->name} ditambahkan.");
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        $data = $this->validated($request, $account);

        // Tipe akun sistem dikunci: jurnal otomatis bergantung padanya.
        if ($account->system_key !== null) {
            unset($data['type']);
            $data['is_active'] = true;
        }

        $account->update($data);

        return back()->with('success', "Akun {$account->code} diperbarui.");
    }

    /** @return array<string, mixed> */
    protected function validated(Request $request, ?Account $account): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('accounts', 'code')->where('tenant_id', TenantContext::current()->require())->ignore($account?->id)],
            'name' => ['required', 'string', 'max:255'],
            'type' => [$account ? 'nullable' : 'required', Rule::in(array_keys(Account::TYPES))],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ], [], ['code' => 'kode akun', 'name' => 'nama akun', 'type' => 'tipe']);

        if ($account && ($data['type'] ?? null) && $data['type'] !== $account->type && $account->lines()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['type' => 'Tipe akun yang sudah punya jurnal tidak bisa diganti.']);
        }

        if ($account && empty($data['type'])) {
            unset($data['type']);
        }

        $data['is_active'] = $request->boolean('is_active', $account?->is_active ?? true);

        return $data;
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\HrRequestIndex;
use App\Http\Controllers\Controller;
use App\Hr\ApprovalFlow;
use App\Hr\RequestFactory;
use App\Hr\RequestPresenter;
use App\Models\Employee;
use App\Models\Reimbursement;
use App\Models\ReimbursementType;
use App\Support\Listing;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/** Reimbursement: klaim, jenis & batasnya, dan pembayaran langsung. */
class ReimbursementController extends Controller implements HasMiddleware
{
    use HrRequestIndex;

    public static function middleware(): array
    {
        return [
            new Middleware('can:reimbursements.view', only: ['index']),
            new Middleware('can:reimbursements.manage', except: ['index']),
        ];
    }

    public function index(Request $request, RequestPresenter $presenter): View
    {
        ReimbursementType::ensureDefaults();
        $from = $this->dateParam($request->input('from'));
        $to = $this->dateParam($request->input('to'));

        $base = Reimbursement::query()
            ->when($from, fn ($q) => $q->whereDate('expense_date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('expense_date', '<=', $to))
            ->when($request->filled('type'), fn ($q) => $q->where('reimbursement_type_id', $request->integer('type')))
            ->when(in_array($request->input('payout'), ['payroll', 'direct'], true), fn ($q) => $q->where('payout', $request->input('payout')))
            ->when($request->input('paid') === 'unpaid', fn ($q) => $q->where('status', ApprovalFlow::APPROVED)->whereNull('paid_at'))
            ->when($request->input('paid') === 'paid', fn ($q) => $q->whereNotNull('paid_at'));
        $this->filterEmployee($base, $request);
        $counts = $this->statusCounts($base);

        $page = $this->filterStatus(clone $base, $request)
            ->tap(fn ($q) => Listing::sort($q, $request, [
                'date' => 'expense_date',
                'amount' => 'amount',
                'created' => 'created_at',
                'employee' => fn ($q, $dir) => $q->orderBy(Employee::select('name')->whereColumn('employees.id', 'reimbursements.employee_id'), $dir),
            ], ['created', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.reimbursements.index', [
            'reimbursements' => $this->presentPage($page, 'reimbursement', $presenter, $request->user()),
            'counts' => $counts,
            'totals' => [
                'pending' => (float) (clone $base)->reorder()->where('status', ApprovalFlow::PENDING)->sum('amount'),
                'unpaid' => (float) (clone $base)->reorder()->where('status', ApprovalFlow::APPROVED)->whereNull('paid_at')->sum(\Illuminate\Support\Facades\DB::raw('COALESCE(approved_amount, amount)')),
            ],
            'types' => ReimbursementType::query()->withCount('reimbursements')->orderByDesc('is_active')->orderBy('name')->get(),
            'employees' => $this->employeeOptions(),
            'positions' => \App\Models\JobPosition::query()->orderBy('name')->get(['id', 'name']),
            'payrollActive' => \App\Billing\ModuleAccess::active(\App\Billing\ModuleAccess::PAYROLL),
        ]);
    }

    public function store(Request $request, RequestFactory $factory): RedirectResponse
    {
        $request->validate(['employee_id' => ['required', 'integer', TenantRule::exists('employees', 'id')]], ['employee_id.required' => 'Pilih karyawan.']);
        $employee = Employee::query()->findOrFail($request->integer('employee_id'));
        $claim = $factory->reimbursement($request, $employee, $request->user(), byAdmin: true);

        return back()->with('success', "Reimbursement {$claim->code} {$employee->name} tercatat dan disetujui.");
    }

    /** Tandai dibayar langsung (di luar gaji). */
    public function pay(Request $request, Reimbursement $reimbursement): RedirectResponse
    {
        if ($reimbursement->status !== ApprovalFlow::APPROVED || $reimbursement->paid_at) {
            return back()->with('error', 'Hanya reimbursement disetujui yang belum dibayar yang bisa ditandai dibayar.');
        }

        if ($reimbursement->payroll_run_id) {
            return back()->with('error', 'Reimbursement ini sudah masuk proses gaji dan dibayar bersama gaji.');
        }

        $reimbursement->forceFill(['paid_at' => now(), 'payout' => 'direct'])->save();
        app(\App\Hr\HrJournal::class)->reimbursement($reimbursement);

        return back()->with('success', "Reimbursement {$reimbursement->code} ditandai sudah dibayar.");
    }

    public function storeType(Request $request): RedirectResponse
    {
        ReimbursementType::create($this->typeData($request));

        return back()->with('success', 'Jenis reimbursement ditambahkan.');
    }

    public function updateType(Request $request, ReimbursementType $type): RedirectResponse
    {
        $type->update($this->typeData($request));

        return back()->with('success', "Jenis {$type->name} diperbarui.");
    }

    public function destroyType(ReimbursementType $type): RedirectResponse
    {
        if ($type->reimbursements()->exists()) {
            return back()->with('error', 'Jenis ini sudah dipakai. Nonaktifkan saja.');
        }

        $type->delete();

        return back()->with('success', 'Jenis reimbursement dihapus.');
    }

    private function typeData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'per_claim_limit' => ['nullable', 'numeric', 'min:0'],
            'annual_limit' => ['nullable', 'numeric', 'min:0'],
            'requires_receipt' => ['boolean'],
            'is_taxable' => ['boolean'],
            'is_active' => ['boolean'],
        ]);

        return [
            'name' => $data['name'],
            'per_claim_limit' => filled($data['per_claim_limit'] ?? null) && (float) $data['per_claim_limit'] > 0 ? $data['per_claim_limit'] : null,
            'annual_limit' => filled($data['annual_limit'] ?? null) && (float) $data['annual_limit'] > 0 ? $data['annual_limit'] : null,
            'requires_receipt' => $request->boolean('requires_receipt'),
            'is_taxable' => $request->boolean('is_taxable'),
            'is_active' => $request->boolean('is_active', true),
        ];
    }

    private function dateParam(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}

<?php

namespace App\Http\Controllers\Admin\Purchasing;

use App\Http\Controllers\Admin\Manufacturing\MaterialAdjustmentController;
use App\Http\Controllers\Controller;
use App\Models\PurchaseBill;
use App\Models\PurchasePayment;
use App\Models\Supplier;
use App\Purchasing\Purchasing;
use App\Support\DateRange;
use App\Support\Listing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PurchaseBillController extends Controller implements HasMiddleware
{
    public function __construct(protected Purchasing $purchasing) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:purchase-bills.view', only: ['index', 'show']),
            new Middleware('can:purchase-bills.create', only: ['cancel']),
            new Middleware('can:purchase-bills.pay', only: ['pay', 'voidPayment']),
        ];
    }

    public function index(Request $request): View
    {
        $status = $request->input('status');

        $bills = PurchaseBill::query()
            ->with('supplier:id,code,name', 'order:id,code,status')
            ->search($request->string('search')->trim()->value())
            ->when($status === 'open', fn ($query) => $query->whereIn('status', [PurchaseBill::STATUS_UNPAID, PurchaseBill::STATUS_PARTIAL]))
            ->when($status === 'overdue', fn ($query) => $query->whereIn('status', [PurchaseBill::STATUS_UNPAID, PurchaseBill::STATUS_PARTIAL])
                ->whereNotNull('due_date')->whereDate('due_date', '<', today()))
            ->when($status && array_key_exists($status, PurchaseBill::STATUSES), fn ($query) => $query->where('status', $status))
            ->when($request->filled('supplier'), fn ($query) => $query->where('supplier_id', $request->integer('supplier')))
            ->tap(fn ($query) => DateRange::constrain($query, 'date', $request->input('from'), $request->input('to')))
            ->tap(fn ($query) => DateRange::constrain($query, 'due_date', $request->input('due_from'), $request->input('due_to')))
            ->latest('date')->latest('id')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'code' => 'code', 'date' => 'date', 'due_date' => 'due_date', 'total' => 'total',
            ]))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        $open = PurchaseBill::query()->whereIn('status', [PurchaseBill::STATUS_UNPAID, PurchaseBill::STATUS_PARTIAL]);

        return view('admin.purchase-bills.index', [
            'bills' => $bills,
            'summary' => [
                'outstanding' => round((float) (clone $open)->sum(\DB::raw('total - paid_amount')), 2),
                'overdue' => round((float) (clone $open)->whereNotNull('due_date')->whereDate('due_date', '<', today())->sum(\DB::raw('total - paid_amount')), 2),
                'due_week' => round((float) (clone $open)->whereNotNull('due_date')->whereDate('due_date', '>=', today()->toDateString())->whereDate('due_date', '<=', today()->addDays(7)->toDateString())->sum(\DB::raw('total - paid_amount')), 2),
                'open' => (clone $open)->count(),
            ],
            'statuses' => array_merge(
                [['value' => 'open', 'label' => 'Belum lunas'], ['value' => 'overdue', 'label' => 'Lewat jatuh tempo']],
                MaterialAdjustmentController::options(PurchaseBill::STATUSES),
            ),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'code', 'name']),
        ]);
    }

    public function show(PurchaseBill $purchaseBill): View
    {
        $purchaseBill->load(['supplier', 'order:id,code,status', 'items', 'payments.user:id,name', 'user:id,name']);

        return view('admin.purchase-bills.show', [
            'bill' => $purchaseBill,
            'methods' => MaterialAdjustmentController::options(PurchaseBill::PAYMENT_METHODS),
        ]);
    }

    public function pay(Request $request, PurchaseBill $purchaseBill): RedirectResponse
    {
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'method' => ['required', Rule::in(array_keys(PurchaseBill::PAYMENT_METHODS))],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [], ['date' => 'tanggal bayar', 'amount' => 'jumlah', 'method' => 'cara bayar']);

        $this->purchasing->pay($purchaseBill, $data);

        return back()->with('success', 'Pembayaran tercatat.');
    }

    public function voidPayment(PurchaseBill $purchaseBill, PurchasePayment $payment): RedirectResponse
    {
        abort_unless($payment->purchase_bill_id === $purchaseBill->id, 404);
        $this->purchasing->voidPayment($payment);

        return back()->with('success', 'Pembayaran dibatalkan.');
    }

    public function cancel(PurchaseBill $purchaseBill): RedirectResponse
    {
        $this->purchasing->cancelBill($purchaseBill);

        return back()->with('success', "Tagihan {$purchaseBill->code} dibatalkan. Barangnya bisa ditagih ulang.");
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Hr\ApprovalFlow;
use App\Hr\RequestPresenter;
use App\Models\Employee;
use App\Support\Listing;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Semua pengajuan karyawan dalam satu kotak: menunggu persetujuan saya,
 * dan riwayat semua pengajuan dengan filter.
 *
 * Memutus (setujui/tolak) tidak memakai izin halaman: atasan langsung tanpa
 * izin apa pun boleh memutus tingkatnya. ApprovalFlow::canDecide yang
 * menentukan.
 */
class HrRequestController extends Controller
{
    public function __construct(
        private readonly ApprovalFlow $flow,
        private readonly RequestPresenter $presenter,
    ) {
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->can('hr-requests.view') || $user->can('hr-requests.approve'), 403);

        $types = RequestPresenter::availableTypes();
        $type = in_array($request->input('type'), $types, true) ? $request->input('type') : null;
        $tab = $request->input('tab') === 'all' ? 'all' : 'waiting';
        $search = $request->string('search')->trim()->value();
        $status = in_array($request->input('status'), [ApprovalFlow::PENDING, ApprovalFlow::APPROVED, ApprovalFlow::REJECTED, ApprovalFlow::CANCELLED, 'paid_off'], true)
            ? $request->input('status') : null;
        $from = $this->date($request->input('from'));
        $to = $this->date($request->input('to'));

        $waiting = $this->presenter->awaiting($user);
        $waitingCounts = $waiting->countBy(fn ($r) => $r::approvalType());

        if ($tab === 'waiting') {
            $rows = $waiting
                ->when($type, fn ($c) => $c->filter(fn ($r) => $r::approvalType() === $type))
                ->when($search !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower(($r->employee?->name ?? '').' '.($r->employee?->code ?? '')), mb_strtolower($search))))
                ->values();
            $requests = ['data' => $this->presenter->present($rows, $user), 'meta' => null];
        } else {
            $employeeIds = $search !== '' ? Employee::query()->search($search)->pluck('id') : null;
            $union = $this->presenter->union($type ? [$type] : $types, function (Builder $query) use ($status, $from, $to, $employeeIds) {
                $query->when($status, fn ($q) => $q->where('status', $status))
                    ->when($from, fn ($q) => $q->where('created_at', '>=', $from->startOfDay()))
                    ->when($to, fn ($q) => $q->where('created_at', '<=', $to->endOfDay()))
                    ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds));
            });
            $page = $union->orderByDesc('created_at')->orderByDesc('id')->paginate(Listing::perPage($request))->withQueryString();
            $requests = [
                'data' => $this->presenter->present($this->presenter->hydrate($page->items()), $user),
                'meta' => [
                    'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
                    'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(),
                ],
            ];
        }

        return view('admin.hr-requests.index', [
            'requests' => $requests,
            'tab' => $tab,
            'types' => collect($types)->map(fn (string $t) => ['value' => $t, 'label' => ApprovalFlow::TYPES[$t], 'waiting' => (int) ($waitingCounts[$t] ?? 0)])->values(),
            'waitingTotal' => $waiting->count(),
            'canApprove' => $user->can('hr-requests.approve'),
        ]);
    }

    public function approve(Request $request, string $type, int $id): RedirectResponse
    {
        $model = RequestPresenter::find($type, $id);
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'approved_minutes' => ['nullable', 'integer', 'min:1'],
            'approved_amount' => ['nullable', 'numeric', 'min:1'],
        ]);

        if ($type === 'overtime' && isset($data['approved_minutes'])) {
            if ($data['approved_minutes'] > $model->planned_minutes) {
                throw ValidationException::withMessages(['approved_minutes' => 'Tidak boleh lebih lama dari yang diajukan.']);
            }
            $model->forceFill(['approved_minutes' => $data['approved_minutes']])->save();
        }

        if ($type === 'reimbursement' && isset($data['approved_amount'])) {
            if ($data['approved_amount'] > $model->amount) {
                throw ValidationException::withMessages(['approved_amount' => 'Tidak boleh lebih besar dari yang diajukan.']);
            }
            $model->forceFill(['approved_amount' => $data['approved_amount']])->save();
        }

        $this->flow->approve($model, $request->user(), $data['note'] ?? null);

        return back()->with('success', $model->fresh()->isApproved()
            ? 'Pengajuan '.$model->employee->name.' disetujui.'
            : 'Disetujui di tingkat ini; diteruskan ke penyetuju berikutnya.');
    }

    public function reject(Request $request, string $type, int $id): RedirectResponse
    {
        $model = RequestPresenter::find($type, $id);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Tulis alasan penolakan.']);

        $this->flow->reject($model, $request->user(), $data['reason']);

        return back()->with('success', 'Pengajuan '.$model->employee->name.' ditolak.');
    }

    public function cancel(Request $request, string $type, int $id): RedirectResponse
    {
        $model = RequestPresenter::find($type, $id);
        $user = $request->user();
        $own = $model->employee?->user_id === $user->id;
        $isHr = $user->can('hr-requests.approve');

        abort_unless(($model->isPending() && ($own || $isHr)) || ($model->isApproved() && $isHr && $type !== 'loan'), 403);

        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $this->flow->cancel($model, $user, $data['reason'] ?? null);

        return back()->with('success', 'Pengajuan dibatalkan.');
    }

    /** Setujui banyak sekaligus; yang tidak berwenang/ gagal dilewati dan dilaporkan. */
    public function bulkApprove(Request $request): RedirectResponse
    {
        $data = $request->validate(['items' => ['required', 'array', 'max:200'], 'items.*' => ['string', 'regex:/^[a-z_]+:\d+$/']]);
        $done = 0;
        $failed = [];

        foreach ($data['items'] as $key) {
            [$type, $id] = explode(':', $key);

            try {
                $this->flow->approve(RequestPresenter::find($type, (int) $id), $request->user());
                $done++;
            } catch (ValidationException $e) {
                $failed[] = collect($e->errors())->flatten()->first();
            } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                $failed[] = 'Pengajuan '.$key.' tidak ditemukan.';
            }
        }

        $message = "{$done} pengajuan disetujui.";

        return $failed === []
            ? back()->with('success', $message)
            : back()->with('error', $message.' '.count($failed).' gagal: '.implode(' ', array_unique($failed)));
    }

    public function attachment(Request $request, string $type, int $id)
    {
        $model = RequestPresenter::find($type, $id);
        $user = $request->user();
        $own = $model->employee?->user_id === $user->id;
        $supervisor = $model->employee?->supervisor_id && Employee::query()->whereKey($model->employee->supervisor_id)->value('user_id') === $user->id;

        abort_unless($own || $supervisor || $user->can('hr-requests.view') || $user->can('hr-requests.approve'), 403);

        $path = $model->getAttribute('attachment_path') ?? $model->getAttribute('receipt_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path);
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? CarbonImmutable::parse($value) : null;
    }
}

<?php

namespace App\Http\Controllers\Admin\Concerns;

use App\Hr\ApprovalFlow;
use App\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/** Filter bersama halaman daftar pengajuan (lembur, koreksi, reimbursement, kasbon). */
trait HrRequestIndex
{
    protected function month(Request $request): CarbonImmutable
    {
        $value = (string) $request->input('month');

        return preg_match('/^\d{4}-\d{2}$/', $value) && strtotime($value.'-01')
            ? CarbonImmutable::parse($value.'-01')
            : CarbonImmutable::today()->startOfMonth();
    }

    protected function filterStatus(Builder $query, Request $request, array $extra = []): Builder
    {
        $status = $request->input('status');
        $allowed = [ApprovalFlow::PENDING, ApprovalFlow::APPROVED, ApprovalFlow::REJECTED, ApprovalFlow::CANCELLED, ...$extra];

        return $query->when(in_array($status, $allowed, true), fn (Builder $q) => $q->where('status', $status));
    }

    protected function filterEmployee(Builder $query, Request $request): Builder
    {
        $search = $request->string('search')->trim()->value();

        return $query
            ->when($search !== '', fn (Builder $q) => $q->whereHas('employee', fn (Builder $e) => $e->search($search)))
            ->when($request->filled('employee'), fn (Builder $q) => $q->where('employee_id', $request->integer('employee')))
            ->when($request->filled('position'), fn (Builder $q) => $q->whereHas('employee', fn (Builder $e) => $e->where('job_position_id', $request->integer('position'))));
    }

    /** @return \Illuminate\Support\Collection<int, Employee> */
    protected function employeeOptions()
    {
        return Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'position']);
    }

    protected function statusCounts(Builder $base): array
    {
        return (clone $base)->reorder()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->all();
    }

    /** @return array<string, int|null> */
    protected function meta(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(),
        ];
    }

    /** Model hasil paginasi -> baris tampilan RequestPresenter. */
    protected function presentPage(LengthAwarePaginator $page, string $type, \App\Hr\RequestPresenter $presenter, $user): array
    {
        return [
            'data' => $presenter->present($presenter->hydrate(collect($page->items())->map(fn ($m) => (object) ['request_type' => $type, 'id' => $m->id])), $user),
            'meta' => $this->meta($page),
        ];
    }
}

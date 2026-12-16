"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { RequestFormModal } from "@/components/hr/request-form";
import { RequestSheet, employeeOptions, namedOptions, requestColumns, statusChips, type EmployeeOption, type HrRequest } from "@/components/hr/shared";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber, formatRupiah } from "@/lib/format";
import type { PaginationMeta } from "@/lib/types";

interface LoansIndex {
  loans: { data: HrRequest[]; meta: PaginationMeta };
  counts: Record<string, number>;
  outstanding: number;
  employees: EmployeeOption[];
  positions: Array<{ id: number; name: string }>;
}

/** Kasbon & Pinjaman: dicicil otomatis lewat potongan gaji. */
export default function EmployeeLoansPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<LoansIndex>("/admin/employee-loans", query);
  const [creating, setCreating] = useState(false);
  const rows = data?.loans.data ?? [];
  const filtered = Boolean(get("search") || get("status") || get("kind") || get("employee") || get("position"));
  const setOpen = (key: string | null) => update({ buka: key }, { resetPage: false, replace: false });

  const progress: Column<HrRequest> = {
    key: "progress",
    header: "Sisa",
    align: "right",
    cell: (r) =>
      r.status === "approved" || r.status === "paid_off" ? (
        <span className="tabular text-stone-700">
          {formatRupiah(r.remaining ?? 0)}
          <span className="block text-[11px] text-stone-400">
            {r.paid_count ?? 0}/{String(r.details.installments ?? "?")} cicilan
          </span>
        </span>
      ) : (
        <span className="text-stone-400">—</span>
      ),
  };

  return (
    <div className="space-y-5">
      <PageHeader
        title="Kasbon & Pinjaman"
        summary="Setelah disetujui, cicilan dijadwalkan dan dipotong dari gaji tiap bulan. Cicilan juga bisa dibayar tunai."
        actions={
          <Can ability="loans.manage">
            <Button onClick={() => setCreating(true)}>
              <Icons.plus /> Catat kasbon
            </Button>
          </Can>
        }
      />
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Sisa piutang karyawan" value={data ? formatRupiah(data.outstanding) : "…"} icon={<Icons.wallet />} />
        <StatCard label="Menunggu persetujuan" value={data ? formatNumber(data.counts.pending ?? 0) : "…"} tone="warning" icon={<Icons.clock />} />
        <StatCard label="Berjalan" value={data ? formatNumber(data.counts.approved ?? 0) : "…"} icon={<Icons.refresh />} />
        <StatCard label="Lunas" value={data ? formatNumber(data.counts.paid_off ?? 0) : "…"} tone="success" icon={<Icons.check />} />
      </div>
      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips label="Status" value={get("status")} onChange={(status) => update({ status })} chips={statusChips(data?.counts, [{ value: "paid_off", label: "Lunas" }])} />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari karyawan..." className="min-w-0 flex-1" />
            <Select
              aria-label="Jenis"
              value={get("kind")}
              onChange={(e) => update({ kind: e.target.value })}
              options={[
                { value: "", label: "Kasbon & pinjaman" },
                { value: "kasbon", label: "Kasbon" },
                { value: "pinjaman", label: "Pinjaman" },
              ]}
              className="sm:w-44"
            />
            <Select aria-label="Karyawan" value={get("employee")} onChange={(e) => update({ employee: e.target.value })} placeholder="Semua karyawan" options={[{ value: "", label: "Semua karyawan" }, ...employeeOptions(data?.employees)]} className="sm:w-52" />
            <Select aria-label="Jabatan" value={get("position")} onChange={(e) => update({ position: e.target.value })} placeholder="Semua jabatan" options={[{ value: "", label: "Semua jabatan" }, ...namedOptions(data?.positions)]} className="sm:w-40" />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null, kind: null, employee: null, position: null })}>
                <Icons.refresh /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={requestColumns({ extra: [progress] }).map((c) => (c.key === "date" ? { ...c, sortKey: undefined } : c))}
            rowKey={(r) => r.key}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(r) => setOpen(r.key)}
            activeKey={open}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Kasbon & pinjaman"
            empty={<EmptyState icon={Icons.wallet} title="Belum ada kasbon" />}
          />
        )}
        <Pagination meta={data?.loans.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="kasbon" />
      </Card>
      <RequestSheet
        rows={rows}
        open={open}
        onClose={() => setOpen(null)}
        breadcrumb={<>Kasbon & Pinjaman</>}
        extraFooter={(r) => (
          <Button variant="secondary" onClick={() => router.push(`/employee-loans/detail?id=${r.id}`)}>
            <Icons.list /> Jadwal cicilan
          </Button>
        )}
      />
      {creating && data ? <RequestFormModal kind="loan" path="/admin/employee-loans" employees={data.employees} byAdmin onClose={() => setCreating(false)} /> : null}
    </div>
  );
}

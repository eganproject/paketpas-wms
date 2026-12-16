"use client";

import { useState } from "react";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { RequestFormModal } from "@/components/hr/request-form";
import { RequestSheet, employeeOptions, requestColumns, statusChips, type EmployeeOption, type HrRequest } from "@/components/hr/shared";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { MonthInput, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import type { PaginationMeta } from "@/lib/types";

interface CorrectionsIndex {
  corrections: { data: HrRequest[]; meta: PaginationMeta };
  counts: Record<string, number>;
  month: string;
  employees: EmployeeOption[];
}

/** Koreksi Absen: lupa tap masuk/pulang, diajukan karyawan atau dicatat admin. */
export default function CorrectionsPage() {
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<CorrectionsIndex>("/admin/attendance-corrections", query);
  const [creating, setCreating] = useState(false);
  const rows = data?.corrections.data ?? [];
  const month = get("month") || data?.month || "";
  const filtered = Boolean(get("search") || get("status") || get("month") || get("employee"));
  const setOpen = (key: string | null) => update({ buka: key }, { resetPage: false, replace: false });

  return (
    <div className="space-y-5">
      <PageHeader
        title="Koreksi Absen"
        summary="Jam masuk/pulang yang terlewat. Setelah disetujui, jam koreksi dipakai di absensi harian dan rekap."
        actions={
          <Can ability="corrections.create">
            <Button onClick={() => setCreating(true)}>
              <Icons.plus /> Catat koreksi
            </Button>
          </Can>
        }
      />
      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips label="Status" value={get("status")} onChange={(status) => update({ status })} chips={statusChips(data?.counts)} />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama karyawan..." className="min-w-0 flex-1" />
            <Select aria-label="Karyawan" value={get("employee")} onChange={(e) => update({ employee: e.target.value })} placeholder="Semua karyawan" options={[{ value: "", label: "Semua karyawan" }, ...employeeOptions(data?.employees)]} className="sm:w-56" />
            <MonthInput aria-label="Bulan" value={month} onChange={(e) => update({ month: e.target.value || null })} className="sm:w-44" />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null, month: null, employee: null })}>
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
            columns={requestColumns()}
            rowKey={(r) => r.key}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(r) => setOpen(r.key)}
            activeKey={open}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Koreksi absen"
            empty={<EmptyState icon={Icons.clock} title="Belum ada koreksi bulan ini" description="Karyawan bisa mengajukan sendiri dari Pengajuan Saya." />}
          />
        )}
        <Pagination meta={data?.corrections.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="koreksi" />
      </Card>
      <RequestSheet rows={rows} open={open} onClose={() => setOpen(null)} breadcrumb={<>Koreksi Absen</>} />
      {creating && data ? <RequestFormModal kind="correction" path="/admin/attendance-corrections" employees={data.employees} byAdmin onClose={() => setCreating(false)} /> : null}
    </div>
  );
}

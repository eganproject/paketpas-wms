"use client";

import { useState } from "react";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { RequestFormModal } from "@/components/hr/request-form";
import { RequestSheet, employeeOptions, namedOptions, requestColumns, statusChips, type EmployeeOption, type HrRequest } from "@/components/hr/shared";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterBar } from "@/components/ui/filter-bar";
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
  positions?: { id: number; name: string }[];
}

/** Koreksi Absen: lupa tap masuk/pulang, diajukan karyawan atau dicatat admin. */
export default function CorrectionsPage() {
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<CorrectionsIndex>("/admin/attendance-corrections", query);
  const [creating, setCreating] = useState(false);
  const rows = data?.corrections.data ?? [];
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
        <div className="border-b border-line p-3 sm:p-4">
          <FilterBar
            search="Cari nama karyawan..."
            chips={{ key: "status", label: "Status", chips: statusChips(data?.counts), all: false }}
            filters={[
              { kind: "month", key: "month", label: "Bulan", primary: true, fallback: data?.month },
              { kind: "select", key: "employee", label: "Karyawan", options: employeeOptions(data?.employees) },
              { kind: "select", key: "position", label: "Jabatan", options: namedOptions(data?.positions) },
            ]}
          />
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

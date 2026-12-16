"use client";

import { useState } from "react";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { RequestFormModal } from "@/components/hr/request-form";
import { EmployeeCell, RequestSheet, employeeOptions, namedOptions, requestColumns, statusChips, type EmployeeOption, type HrRequest } from "@/components/hr/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { MonthInput, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard } from "@/components/ui/stat";
import { Tabs } from "@/components/ui/tabs";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatNumber } from "@/lib/format";
import type { PaginationMeta } from "@/lib/types";

interface RecapRow {
  employee: EmployeeOption;
  days: number;
  workday_hours: number;
  offday_hours: number;
  weighted_hours: number;
  lines: Array<{ date: string; hours: number; weighted: number; off_day: boolean; source: string }>;
}

interface OvertimesIndex {
  tab: "requests" | "recap";
  counts: Record<string, number>;
  approvedHours: number;
  month: string;
  employees: EmployeeOption[];
  positions: Array<{ id: number; name: string }>;
  requests: { data: HrRequest[]; meta: PaginationMeta } | null;
  recap: { data: RecapRow[]; meta: PaginationMeta } | null;
  rules: { require_request: boolean; cap_to_actual: boolean; min_minutes: number; rounding: string; max_hours_per_day: number };
}

const ROUNDING: Record<string, string> = { none: "tanpa pembulatan", "15": "dibulatkan ke bawah per 15 menit", "30": "dibulatkan ke bawah per 30 menit", "60": "dibulatkan ke bawah per jam" };

/** Lembur: pengajuan + rekap jam lembur tertimbang (PP 35/2021). */
export default function OvertimesPage() {
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<OvertimesIndex>("/admin/overtimes", query);
  const [creating, setCreating] = useState(false);
  const tab = get("tab") === "recap" ? "recap" : "requests";
  const month = get("month") || data?.month || "";
  const rows = data?.requests?.data ?? [];
  const recap = data?.recap?.data ?? [];
  const filtered = Boolean(get("search") || get("status") || get("employee") || get("position") || get("compensation"));
  const setOpen = (key: string | null) => update({ buka: key }, { resetPage: false, replace: false });

  const recapColumns: Column<RecapRow>[] = [
    { key: "employee", header: "Karyawan", primary: true, cell: (r) => <EmployeeCell employee={r.employee} /> },
    { key: "days", header: "Hari lembur", align: "right", cell: (r) => <span className="tabular">{formatNumber(r.days)}</span> },
    { key: "workday", header: "Jam hari kerja", align: "right", cell: (r) => <span className="tabular">{formatNumber(r.workday_hours)}</span> },
    { key: "offday", header: "Jam hari libur", align: "right", cell: (r) => <span className="tabular">{formatNumber(r.offday_hours)}</span> },
    { key: "weighted", header: "Jam tertimbang", align: "right", cell: (r) => <span className="tabular font-semibold text-ink">{formatNumber(r.weighted_hours)}</span> },
    {
      key: "lines",
      header: "Rincian",
      hideOnMobile: true,
      cell: (r) => (
        <div className="flex max-w-md flex-wrap gap-1">
          {r.lines.slice(0, 6).map((l) => (
            <Badge key={l.date} tone={l.off_day ? "purple" : "neutral"} title={`${l.source}, tertimbang ${l.weighted} jam`}>
              {formatDate(l.date).replace(/ \d{4}$/, "")} · {l.hours} j
            </Badge>
          ))}
          {r.lines.length > 6 ? <span className="text-xs text-stone-500">+{r.lines.length - 6}</span> : null}
        </div>
      ),
    },
  ];

  const filters = (
    <div className="space-y-3 border-b border-line p-3 sm:p-4">
      {tab === "requests" ? <FilterChips label="Status" value={get("status")} onChange={(status) => update({ status })} chips={statusChips(data?.counts)} /> : null}
      <Toolbar>
        <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama karyawan..." className="min-w-0 flex-1" />
        <Select aria-label="Jabatan" value={get("position")} onChange={(e) => update({ position: e.target.value })} placeholder="Semua jabatan" options={[{ value: "", label: "Semua jabatan" }, ...namedOptions(data?.positions)]} className="sm:w-44" />
        {tab === "requests" ? (
          <>
            <Select aria-label="Karyawan" value={get("employee")} onChange={(e) => update({ employee: e.target.value })} placeholder="Semua karyawan" options={[{ value: "", label: "Semua karyawan" }, ...employeeOptions(data?.employees)]} className="sm:w-52" />
            <Select
              aria-label="Kompensasi"
              value={get("compensation")}
              onChange={(e) => update({ compensation: e.target.value })}
              placeholder="Semua kompensasi"
              options={[
                { value: "", label: "Semua kompensasi" },
                { value: "paid", label: "Dibayar" },
                { value: "leave", label: "Ganti cuti" },
              ]}
              className="sm:w-44"
            />
          </>
        ) : null}
        <MonthInput aria-label="Bulan" value={month} onChange={(e) => update({ month: e.target.value || null })} className="sm:w-44" />
        {filtered ? (
          <Button variant="ghost" onClick={() => update({ search: null, status: null, employee: null, position: null, compensation: null })}>
            <Icons.refresh /> Reset
          </Button>
        ) : null}
      </Toolbar>
    </div>
  );

  return (
    <div className="space-y-5">
      <PageHeader
        title="Lembur"
        summary="Pengajuan lembur dan rekap jam lembur yang masuk penggajian, dengan pengali PP 35/2021."
        actions={
          <Can ability="overtimes.create">
            <Button onClick={() => setCreating(true)}>
              <Icons.plus /> Catat lembur
            </Button>
          </Can>
        }
      />
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Menunggu persetujuan" value={data ? formatNumber(data.counts.pending ?? 0) : "…"} tone="warning" icon={<Icons.clock />} />
        <StatCard label="Disetujui" value={data ? formatNumber(data.counts.approved ?? 0) : "…"} icon={<Icons.check />} />
        <StatCard label="Jam disetujui" value={data ? formatNumber(data.approvedHours) : "…"} hint="bulan ini" icon={<Icons.calendar />} />
        <StatCard
          label="Aturan"
          value={data ? (data.rules.require_request ? "Wajib ajukan" : "Otomatis") : "…"}
          hint={data ? `Min ${data.rules.min_minutes} menit, ${ROUNDING[data.rules.rounding] ?? data.rules.rounding}, maks ${data.rules.max_hours_per_day} jam/hari` : undefined}
          icon={<Icons.settings />}
        />
      </div>

      <Tabs
        value={tab}
        onValueChange={(value) => update({ tab: value === "recap" ? "recap" : null, status: null, employee: null, compensation: null })}
        tabs={[
          {
            value: "requests",
            label: "Pengajuan",
            content:
              tab === "requests" ? (
                <Card className="overflow-hidden">
                  {filters}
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
                      caption="Pengajuan lembur"
                      empty={<EmptyState icon={Icons.clock} title="Belum ada pengajuan lembur" description="Karyawan mengajukan dari Pengajuan Saya, atau admin mencatatnya di sini." />}
                    />
                  )}
                  <Pagination meta={data?.requests?.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="pengajuan" />
                </Card>
              ) : null,
          },
          {
            value: "recap",
            label: "Rekap jam",
            content:
              tab === "recap" ? (
                <Card className="overflow-hidden">
                  {filters}
                  {error ? (
                    <ErrorState error={error} onRetry={() => refetch()} />
                  ) : (
                    <DataTable
                      rows={recap}
                      columns={recapColumns}
                      rowKey={(r) => r.employee.id}
                      loading={isLoading || (isFetching && !data)}
                      caption="Rekap jam lembur"
                      empty={<EmptyState icon={Icons.clock} title="Tidak ada karyawan" description="Ubah saringan." />}
                    />
                  )}
                  <Pagination meta={data?.recap?.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="karyawan" />
                </Card>
              ) : null,
          },
        ]}
      />

      <RequestSheet rows={rows} open={open} onClose={() => setOpen(null)} breadcrumb={<>Lembur</>} />
      {creating && data ? <RequestFormModal kind="overtime" path="/admin/overtimes" employees={data.employees} byAdmin onClose={() => setCreating(false)} /> : null}
    </div>
  );
}

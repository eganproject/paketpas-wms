"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { toMonthInput, formatMonth, type AttendanceSummary, type EmployeeData } from "@/components/attendance/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface ReportRow {
  employee: EmployeeData;
  summary: AttendanceSummary;
}

interface AttendanceReport {
  month: string;
  rows: Paginated<ReportRow>;
}

function Count({ value, className, strong }: { value: number; className?: string; strong?: string }) {
  return <span className={cn("tabular", value ? strong : "text-stone-400", className)}>{value}</span>;
}

/** Bar kecil kehadiran: hadir dibanding hari kerja yang diharapkan. */
function RateBar({ rate }: { rate: number }) {
  const color = rate >= 95 ? "bg-emerald-500" : rate >= 85 ? "bg-amber-400" : "bg-red-500";
  return (
    <span className="mt-1 block h-1 w-16 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
      <span className={cn("block h-full rounded-full", color)} style={{ width: `${Math.min(100, rate)}%` }} />
    </span>
  );
}

export default function AttendanceReportPage() {
  const { query, get, update } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<AttendanceReport>("/admin/attendance/report", query);
  const month = get("month") || (data ? toMonthInput(data.month) : "");
  const rows = data?.rows.data ?? [];

  const columns: Column<ReportRow>[] = [
    {
      key: "name",
      header: "Karyawan",
      sortKey: "name",
      primary: true,
      cell: (r) => (
        <Link href={`/attendance/employees/detail?id=${r.employee.id}&month=${month}`} className="block hover:underline" onClick={(e) => e.stopPropagation()}>
          <p className="font-medium text-ink">{r.employee.name}</p>
          <p className="text-[11px] text-stone-400">
            {r.employee.position || r.employee.code}
            {!r.employee.is_active ? " · nonaktif" : ""}
          </p>
        </Link>
      ),
    },
    {
      key: "workdays",
      header: <span title="Hari terjadwal masuk menurut jam kerja, tanpa hari libur, sampai hari ini.">Hari kerja</span>,
      mobileLabel: "Hari kerja",
      sortKey: "workdays",
      align: "right",
      cell: (r) => <span className="tabular">{r.summary.workdays}</span>,
    },
    { key: "present", header: "Hadir", sortKey: "present", align: "right", cell: (r) => <span className="font-semibold tabular text-ink">{r.summary.present}</span> },
    {
      key: "late",
      header: <span title="Berapa kali telat, dan total menitnya.">Telat</span>,
      mobileLabel: "Telat",
      sortKey: "late",
      align: "right",
      cell: (r) => (
        <span>
          <Count value={r.summary.late} strong="text-amber-700" />
          {r.summary.late ? <span className="text-[11px] text-stone-400"> · {r.summary.late_minutes} mnt</span> : null}
        </span>
      ),
    },
    { key: "early", header: "Pulang cepat", sortKey: "early", align: "right", cell: (r) => <Count value={r.summary.early} strong="text-amber-700" /> },
    { key: "izin", header: "Izin", sortKey: "izin", align: "right", hideOnMobile: true, cell: (r) => <Count value={r.summary.izin} /> },
    { key: "sakit", header: "Sakit", sortKey: "sakit", align: "right", hideOnMobile: true, cell: (r) => <Count value={r.summary.sakit} /> },
    { key: "cuti", header: "Cuti", sortKey: "cuti", align: "right", hideOnMobile: true, cell: (r) => <Count value={r.summary.cuti} /> },
    { key: "absent", header: "Tidak hadir", sortKey: "absent", align: "right", cell: (r) => <Count value={r.summary.absent} strong="font-semibold text-red-700" /> },
    {
      key: "rate",
      header: <span title="Hari hadir dibagi hari kerja, tanpa menghitung hari izin, sakit, atau cuti.">Kehadiran</span>,
      mobileLabel: "Kehadiran",
      sortKey: "rate",
      align: "right",
      cell: (r) =>
        r.summary.rate === null ? (
          <span className="text-xs text-stone-400">—</span>
        ) : (
          <span className="inline-flex flex-col items-end">
            <Badge tone={r.summary.rate >= 95 ? "success" : r.summary.rate >= 85 ? "warning" : "danger"}>{r.summary.rate}%</Badge>
            <RateBar rate={r.summary.rate} />
          </span>
        ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Rekap Absensi"
        summary="Ringkasan kehadiran per karyawan dalam satu bulan. Bulan berjalan dihitung sampai hari ini."
        actions={
          <Button asChild variant="secondary">
            <a href={buildUrl("/admin/attendance/report/export", query)} download>
              <Icons.download /> Unduh Excel
            </a>
          </Button>
        }
      />

      <Card className="overflow-hidden">
        <div className="border-b border-line p-3 sm:p-4">
          <Toolbar>
            <Input type="month" aria-label="Bulan" value={month} onChange={(e) => update({ month: e.target.value || null })} className="sm:w-44" />
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama, kode, atau jabatan..." className="min-w-0 flex-1" />
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(r) => r.employee.id}
            loading={isLoading || (isFetching && !data)}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption={`Rekap absensi ${formatMonth(month)}`}
            empty={
              get("search") ? (
                <EmptyState icon={Icons.calendarDays} title="Karyawan tidak ditemukan" description="Coba kata kunci lain." />
              ) : (
                <EmptyState icon={Icons.calendarDays} title="Belum ada karyawan" description="Rekap muncul setelah karyawan ditambahkan di menu Karyawan." />
              )
            }
          />
        )}
        <Pagination meta={data?.rows.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="karyawan" />
      </Card>
    </div>
  );
}

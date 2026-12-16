"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import {
  BackLink,
  DayBadge,
  PunchTime,
  dayNote,
  formatShortDay,
  selfieUrl,
  toMonthInput,
  type AttendanceDayData,
  type AttendanceSummary,
  type EmployeeData,
  type PunchData,
} from "@/components/attendance/shared";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber, formatTime } from "@/lib/format";
import { cn } from "@/lib/utils";

interface EmployeeAttendance {
  employee: EmployeeData;
  month: string;
  days: Record<string, AttendanceDayData>;
  summary: AttendanceSummary;
  punches: Record<string, PunchData[]>;
  focus: string | null;
}

type Row = AttendanceDayData & { key: string };

const STRIP: Record<string, string> = {
  success: "bg-emerald-500",
  warning: "bg-amber-400",
  danger: "bg-red-500",
  info: "bg-sky-400",
  purple: "bg-violet-400",
  neutral: "bg-stone-200",
};

function punchTitle(punch: PunchData) {
  return [punch.has_selfie ? "Lihat selfie" : punch.source_label, punch.device?.name, punch.location?.name, punch.distance_meters !== null ? `${punch.distance_meters} m` : null]
    .filter(Boolean)
    .join(" · ");
}

function AllPunches({ punches }: { punches: PunchData[] }) {
  if (!punches.length) return <span className="text-xs text-stone-400">—</span>;
  return (
    <div className="flex flex-wrap gap-1">
      {punches.map((punch) =>
        punch.has_selfie ? (
          <a
            key={punch.id}
            href={selfieUrl(punch.id)}
            target="_blank"
            rel="noopener"
            title={punchTitle(punch)}
            aria-label={`Selfie ${formatTime(punch.punched_at)}`}
            className="inline-flex items-center gap-1 rounded-md bg-sky-50 px-1.5 py-0.5 text-[11px] font-medium tabular text-sky-700 hover:bg-sky-100"
          >
            <Icons.camera className="size-3" aria-hidden="true" />
            {formatTime(punch.punched_at)}
          </a>
        ) : (
          <span
            key={punch.id}
            title={punchTitle(punch)}
            className={cn(
              "inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[11px] font-medium tabular",
              punch.source === "phone" ? "bg-sky-50 text-sky-700" : "bg-stone-100 text-stone-600",
            )}
          >
            {punch.source === "phone" ? <Icons.phone className="size-3" aria-hidden="true" /> : <Icons.fingerprint className="size-3" aria-hidden="true" />}
            {formatTime(punch.punched_at)}
            <span className="sr-only"> ({punch.source_label})</span>
          </span>
        ),
      )}
    </div>
  );
}

export default function AttendanceEmployeePage() {
  const { id, query, get, update } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<EmployeeAttendance>(id ? `/admin/attendance/employees/${id}` : null, query);

  if (!id) {
    return <EmptyState icon={Icons.clock} title="Karyawan tidak dipilih" description="Buka karyawan dari halaman Absensi Harian." />;
  }

  const employee = data?.employee;
  const summary = data?.summary;
  const month = get("month") || (data ? toMonthInput(data.month) : "");
  const rows: Row[] = Object.entries(data?.days ?? {}).map(([key, day]) => ({ ...day, key }));
  const chronological = [...rows].reverse();

  const columns: Column<Row>[] = [
    {
      key: "date",
      header: "Tanggal",
      primary: true,
      cell: (d) => <span className={cn("whitespace-nowrap", d.isWorkday ? "text-ink" : "text-stone-400")}>{formatShortDay(d.key)}</span>,
    },
    { key: "in", header: "Masuk", cell: (d) => <PunchTime punch={d.checkIn} /> },
    { key: "out", header: "Pulang", cell: (d) => <PunchTime punch={d.checkOut} /> },
    { key: "status", header: "Status", cell: (d) => <DayBadge day={d} /> },
    {
      key: "punches",
      header: <span title="Setiap tap yang tercatat pada tanggal itu, dari mesin maupun HP.">Semua tap</span>,
      mobileLabel: "Semua tap",
      cell: (d) => <AllPunches punches={data?.punches[d.key] ?? []} />,
    },
    { key: "notes", header: "Keterangan", cell: (d) => <span className="block max-w-xs text-xs text-stone-500">{dayNote(d) ?? ""}</span> },
  ];

  const shift = employee?.work_shift;
  const subtitle = employee
    ? [employee.code, employee.position, shift ? `Jam kerja ${shift.name} ${shift.time_range}` : "Belum diatur jam kerja", `Absen: ${employee.method_label}`]
        .filter(Boolean)
        .join(" · ")
    : null;

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/attendance">Absensi Harian</BackLink>}
        title={employee?.name ?? "Memuat…"}
        summary={subtitle}
        actions={
          <>
            <Input type="month" aria-label="Bulan" value={month} onChange={(e) => update({ month: e.target.value || null, date: null })} className="w-44" />
            <Can ability="employees.update">
              <Button asChild variant="secondary">
                <Link href={`/employees/detail/edit?id=${id}`}>
                  <Icons.pencil /> Ubah Karyawan
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : (
        <>
          <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
            <StatCard label="Hari kerja" value={summary ? formatNumber(summary.workdays) : "…"} icon={<Icons.calendarDays />} />
            <StatCard label="Hadir" tone="success" value={summary ? formatNumber(summary.present) : "…"} icon={<Icons.circleCheck />} />
            <StatCard
              label="Telat"
              tone={summary?.late ? "warning" : "neutral"}
              value={summary ? formatNumber(summary.late) : "…"}
              hint={summary ? `${formatNumber(summary.late_minutes)} menit total` : null}
              icon={<Icons.clock />}
            />
            <StatCard label="Pulang cepat" value={summary ? formatNumber(summary.early) : "…"} icon={<Icons.chevronLeft />} />
            <StatCard label="Izin / Sakit / Cuti" value={summary ? formatNumber(summary.izin + summary.sakit + summary.cuti) : "…"} icon={<Icons.calendar />} />
            <StatCard
              label="Tidak hadir"
              tone={summary?.absent ? "danger" : "neutral"}
              value={summary ? formatNumber(summary.absent) : "…"}
              hint={summary && summary.rate !== null ? `kehadiran ${summary.rate}%` : null}
              icon={<Icons.circleX />}
            />
          </div>

          {chronological.length ? (
            <div className="rounded-[var(--radius-card)] border border-line bg-white px-4 py-3">
              <p className="mb-2 text-xs text-stone-500">Status per hari</p>
              <ol className="flex gap-0.5" aria-label="Status per hari">
                {chronological.map((d) => (
                  <li key={d.key} className="min-w-0 flex-1">
                    <span
                      title={`${formatShortDay(d.key)}: ${d.label}`}
                      className={cn("block h-6 rounded-sm", STRIP[d.variant] ?? STRIP.neutral, !d.isWorkday && "opacity-40", data?.focus === d.key && "ring-2 ring-ink ring-offset-1")}
                    >
                      <span className="sr-only">
                        {formatShortDay(d.key)}: {d.label}
                      </span>
                    </span>
                  </li>
                ))}
              </ol>
            </div>
          ) : null}

          <Card className="overflow-hidden">
            <DataTable
              rows={rows}
              columns={columns}
              rowKey={(d) => d.key}
              loading={isLoading || (isFetching && !data)}
              activeKey={data?.focus ?? null}
              rowClassName={(d) => (data?.focus === d.key ? "bg-amber-50/60" : undefined)}
              caption={`Absensi ${employee?.name ?? ""}`}
              empty={<EmptyState icon={Icons.calendarDays} title="Belum ada hari di bulan ini" description="Pilih bulan lain." />}
            />
          </Card>
        </>
      )}
    </div>
  );
}

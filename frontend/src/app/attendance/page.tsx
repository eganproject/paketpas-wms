"use client";

import Link from "next/link";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import {
  DayBadge,
  Initials,
  PunchSource,
  PunchTime,
  dayNote,
  selfieUrl,
  toDateInput,
  type AttendanceDayData,
} from "@/components/attendance/shared";
import { Button } from "@/components/ui/button";
import { Card, DescriptionList } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Input, Select } from "@/components/ui/input";
import { PageHeader, Section } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { StatCard } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatNumber, formatTime } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface AttendanceIndex {
  date: string;
  days: Paginated<AttendanceDayData>;
  stats: { scheduled: number; present: number; late: number; not_yet: number; leave: number; izin: number; sakit: number; cuti: number; absent: number };
  statusFilters: Record<string, string>;
  hasEmployees: boolean;
}

function selfies(day: AttendanceDayData) {
  const list = [day.checkIn, day.checkOut].filter((p): p is NonNullable<typeof p> => Boolean(p?.has_selfie));
  return list.filter((p, i) => list.findIndex((q) => q.id === p.id) === i);
}

function canRecordLeave(day: AttendanceDayData) {
  return day.status === "tidak_hadir" || day.status === "belum_absen";
}

export default function AttendancePage() {
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<AttendanceIndex>("/admin/attendance", query);

  const date = get("date") || (data ? toDateInput(data.date) : "");
  const month = date.slice(0, 7);
  const days = data?.days.data ?? [];
  const stats = data?.stats;
  const filtered = Boolean(get("search") || get("status") || get("source"));
  const anyFilter = filtered || Boolean(get("date"));

  const employeeHref = (day: AttendanceDayData) => `/attendance/employees/detail?id=${day.employee.id}&month=${month}&date=${date}`;
  const leaveHref = (day?: AttendanceDayData) =>
    `/attendance-leaves/create?${new URLSearchParams({ ...(day ? { employee: String(day.employee.id) } : {}), date }).toString()}`;

  const columns: Column<AttendanceDayData>[] = [
    {
      key: "name",
      header: "Karyawan",
      sortKey: "name",
      primary: true,
      cell: (d) => (
        <div className="flex min-w-0 items-center gap-2.5">
          <Initials value={d.employee.initials} />
          <div className="min-w-0">
            <p className="truncate font-medium text-ink">{d.employee.name}</p>
            <p className="text-[11px] text-stone-400">{d.employee.position || d.employee.code}</p>
          </div>
        </div>
      ),
    },
    { key: "shift", header: "Jam kerja", sortKey: "shift", cell: (d) => <span className="text-stone-700">{d.shift?.time_range ?? "Tanpa jam kerja"}</span> },
    { key: "in", header: "Masuk", sortKey: "in", cell: (d) => <PunchTime punch={d.checkIn} /> },
    { key: "out", header: "Pulang", sortKey: "out", cell: (d) => <PunchTime punch={d.checkOut} /> },
    { key: "status", header: "Status", sortKey: "status", cell: (d) => <DayBadge day={d} /> },
    { key: "notes", header: "Keterangan", hideOnMobile: false, cell: (d) => <span className="block max-w-xs text-xs text-stone-500">{dayNote(d) ?? "—"}</span> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (d) => (
        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          {selfies(d).map((punch) => (
            <Button key={punch.id} asChild variant="ghost" size="icon-sm">
              <a
                href={selfieUrl(punch.id)}
                target="_blank"
                rel="noopener"
                aria-label={`Selfie ${punch.id === d.checkIn?.id ? "masuk" : "pulang"} ${formatTime(punch.punched_at)} — ${d.employee.name}`}
                title={`Selfie ${punch.id === d.checkIn?.id ? "masuk" : "pulang"} ${formatTime(punch.punched_at)}`}
              >
                <Icons.camera />
              </a>
            </Button>
          ))}
          {canRecordLeave(d) && can("leaves.create") ? (
            <Button asChild variant="ghost" size="icon-sm">
              <Link href={leaveHref(d)} aria-label={`Catat izin / sakit / cuti untuk ${d.employee.name}`} title="Catat izin / sakit / cuti">
                <Icons.calendar />
              </Link>
            </Button>
          ) : null}
          <Button asChild variant="ghost" size="icon-sm">
            <Link href={employeeHref(d)} aria-label={`Riwayat tap bulan ini — ${d.employee.name}`} title="Riwayat tap bulan ini">
              <Icons.eye />
            </Link>
          </Button>
        </div>
      ),
    },
  ];

  const openDay = days.find((d) => String(d.employee.id) === open);
  const presentPct = stats && stats.scheduled > 0 ? Math.round((stats.present / stats.scheduled) * 100) : null;

  return (
    <div className="space-y-5">
      <PageHeader
        title="Absensi Harian"
        summary="Siapa yang sudah masuk pada tanggal ini, dari mesin fingerprint maupun HP."
        actions={
          <>
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/attendance/export", query)} download>
                <Icons.download /> Unduh Excel
              </a>
            </Button>
            <Can ability="leaves.create">
              <Button asChild>
                <Link href={leaveHref()}>
                  <Icons.plus /> Catat Izin / Sakit / Cuti
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <StatCard
          label="Hadir"
          tone="success"
          value={stats ? formatNumber(stats.present) : "…"}
          hint={stats ? `dari ${formatNumber(stats.scheduled)} karyawan terjadwal${presentPct !== null ? ` · ${presentPct}%` : ""}` : null}
          icon={<Icons.circleCheck />}
        />
        <StatCard label="Telat" tone={stats?.late ? "warning" : "neutral"} value={stats ? formatNumber(stats.late) : "…"} hint="lewat toleransi jam masuk" icon={<Icons.clock />} />
        <StatCard label="Belum absen" value={stats ? formatNumber(stats.not_yet) : "…"} hint="shift belum selesai" icon={<Icons.warning />} />
        <StatCard
          label="Izin / Sakit / Cuti"
          value={stats ? formatNumber(stats.leave) : "…"}
          hint={stats ? `${stats.izin} izin · ${stats.sakit} sakit · ${stats.cuti} cuti` : null}
          icon={<Icons.calendar />}
        />
        <StatCard label="Tidak hadir" tone={stats?.absent ? "danger" : "neutral"} value={stats ? formatNumber(stats.absent) : "…"} hint="tanpa keterangan" icon={<Icons.circleX />} />
      </div>
      {stats && stats.scheduled > 0 ? <AttendanceMix stats={stats} /> : null}

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status"
            value={get("status")}
            onChange={(status) => update({ status })}
            chips={[{ value: "", label: "Semua status" }, ...Object.entries(data?.statusFilters ?? {}).map(([value, label]) => ({ value, label }))]}
          />
          <Toolbar>
            <Input
              type="date"
              aria-label="Tanggal"
              value={date}
              onChange={(e) => update({ date: e.target.value || null })}
              className="sm:w-44"
            />
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama, kode, atau jabatan..." className="min-w-0 flex-1" />
            <Select
              aria-label="Sumber absen"
              value={get("source")}
              onChange={(e) => update({ source: e.target.value })}
              placeholder="Mesin & HP"
              options={[
                { value: "machine", label: "Mesin" },
                { value: "phone", label: "HP" },
              ]}
              className="sm:w-40"
            />
            {anyFilter ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null, source: null, date: null, sort: null, dir: null })}>
                <Icons.refresh /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={days}
            columns={columns}
            rowKey={(d) => d.employee.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(d) => update({ buka: d.employee.id }, { resetPage: false, replace: false })}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption={`Absensi ${formatDate(date)}`}
            empty={
              <EmptyState
                icon={Icons.clock}
                title={data?.hasEmployees === false ? "Belum ada karyawan" : "Tidak ada yang cocok dengan saringan"}
                description={
                  data?.hasEmployees === false ? "Tambahkan karyawan dan jam kerjanya dulu, lalu absensinya muncul di sini." : "Ubah atau reset saringan di atas."
                }
                action={
                  data?.hasEmployees === false && can("employees.create") ? (
                    <Button asChild>
                      <Link href="/employees/create">
                        <Icons.plus /> Tambah Karyawan
                      </Link>
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={data?.days.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="karyawan" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? update({ buka: null }, { resetPage: false, replace: false }) : undefined)}
        title={openDay?.employee.name ?? "Absensi karyawan"}
        breadcrumb={
          <>
            Absensi <span className="text-stone-300">/</span> <span className="text-ink">{formatDate(date)}</span>
          </>
        }
        footer={
          openDay ? (
            <div className="flex flex-wrap justify-end gap-2">
              {canRecordLeave(openDay) && can("leaves.create") ? (
                <Button asChild variant="secondary">
                  <Link href={leaveHref(openDay)}>
                    <Icons.calendar /> Catat izin / sakit / cuti
                  </Link>
                </Button>
              ) : null}
              <Button asChild>
                <Link href={employeeHref(openDay)}>
                  <Icons.history /> Riwayat bulan ini
                </Link>
              </Button>
            </div>
          ) : null
        }
      >
        {openDay ? (
          <DayDetail day={openDay} />
        ) : !data ? (
          <div className="space-y-3" aria-busy="true">
            <Skeleton className="h-6 w-1/2" />
            <Skeleton className="h-24" />
          </div>
        ) : (
          <EmptyState icon={Icons.clock} title="Karyawan tidak ada di halaman ini" description="Tutup panel lalu pilih karyawan dari daftar." />
        )}
      </Sheet>
    </div>
  );
}

/** Komposisi status hari ini dalam satu bar (hadir, izin/sakit/cuti, belum, tidak hadir). */
function AttendanceMix({ stats }: { stats: AttendanceIndex["stats"] }) {
  const onTime = Math.max(0, stats.present - stats.late);
  const parts = [
    { label: "Tepat waktu", value: onTime, cls: "bg-emerald-500" },
    { label: "Telat", value: stats.late, cls: "bg-amber-400" },
    { label: "Izin / Sakit / Cuti", value: stats.leave, cls: "bg-violet-400" },
    { label: "Belum absen", value: stats.not_yet, cls: "bg-stone-300" },
    { label: "Tidak hadir", value: stats.absent, cls: "bg-red-500" },
  ];
  const total = Math.max(1, parts.reduce((sum, p) => sum + p.value, 0));
  return (
    <div className="rounded-[var(--radius-card)] border border-line bg-white px-4 py-3">
      <div className="flex h-2 overflow-hidden rounded-full bg-stone-100" role="img" aria-label={parts.map((p) => `${p.label} ${p.value}`).join(", ")}>
        {parts.map((p) => (p.value > 0 ? <div key={p.label} className={p.cls} style={{ width: `${(p.value / total) * 100}%` }} /> : null))}
      </div>
      <ul className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-stone-500" aria-hidden="true">
        {parts.map((p) => (
          <li key={p.label} className="inline-flex items-center gap-1.5">
            <span className={`size-2 rounded-full ${p.cls}`} />
            {p.label} <b className="tabular font-medium text-ink">{p.value}</b>
          </li>
        ))}
      </ul>
    </div>
  );
}

function DayDetail({ day }: { day: AttendanceDayData }) {
  const list = selfies(day);
  return (
    <div className="space-y-6">
      <div className="flex items-center gap-3">
        <Initials value={day.employee.initials} className="size-10 text-sm" />
        <div className="min-w-0">
          <p className="text-sm text-stone-500">{[day.employee.code, day.employee.position].filter(Boolean).join(" · ")}</p>
          <div className="mt-1">
            <DayBadge day={day} />
          </div>
        </div>
      </div>
      <DescriptionList
        items={[
          { label: "Jam kerja", value: day.shift ? `${day.shift.name} · ${day.shift.time_range}` : "Tanpa jam kerja" },
          {
            label: "Masuk",
            value: (
              <span className="inline-flex items-center gap-1.5">
                {day.checkIn ? formatTime(day.checkIn.punched_at) : "—"} <PunchSource punch={day.checkIn} />
              </span>
            ),
          },
          {
            label: "Pulang",
            value: (
              <span className="inline-flex items-center gap-1.5">
                {day.checkOut ? formatTime(day.checkOut.punched_at) : "—"} <PunchSource punch={day.checkOut} />
              </span>
            ),
          },
          { label: "Telat", value: `${day.lateMinutes} menit`, hidden: !day.lateMinutes },
          { label: "Pulang cepat", value: `${day.earlyMinutes} menit`, hidden: !day.earlyMinutes },
          { label: "Izin / sakit / cuti", value: day.leave ? `${day.leave.type_label} · ${day.leave.period_label}` : null, hidden: !day.leave },
          { label: "Hari libur", value: day.holiday, hidden: !day.holiday },
          { label: "Keterangan", value: dayNote(day) ?? "—" },
        ]}
      />
      {list.length ? (
        <Section title="Selfie">
          <div className="flex flex-wrap gap-2">
            {list.map((punch) => (
              <Button key={punch.id} asChild variant="secondary" size="sm">
                <a href={selfieUrl(punch.id)} target="_blank" rel="noopener">
                  <Icons.camera /> Selfie {punch.id === day.checkIn?.id ? "masuk" : "pulang"} {formatTime(punch.punched_at)}
                </a>
              </Button>
            ))}
          </div>
        </Section>
      ) : null}
    </div>
  );
}

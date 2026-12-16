"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { LEAVE_TYPES, formatMonth, toMonthInput, tone, type LeaveData } from "@/components/attendance/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, DescriptionList } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { MonthInput, Select } from "@/components/ui/input";
import { namedOptions, statusChips, toneOf } from "@/components/hr/shared";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { StatCard } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface LeavesIndex {
  leaves: Paginated<LeaveData>;
  month: string;
  counts: Record<string, number>;
  statusCounts: Record<string, number> | [];
  awayToday: number;
  leaveTypes: Array<{ id: number; name: string; category: string; is_active: boolean }>;
  positions: Array<{ id: number; name: string }>;
}

function duration(leave: LeaveData) {
  return leave.is_half_day ? "½ hari" : `${leave.days} hari`;
}

export default function LeavesPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<LeavesIndex>("/admin/attendance-leaves", query);
  const action = useAdminAction({ followRedirect: false });

  const leaves = data?.leaves.data ?? [];
  const counts = data?.counts ?? {};
  const month = get("month") || (data ? toMonthInput(data.month) : "");
  const statusCounts = (data && !Array.isArray(data.statusCounts) ? data.statusCounts : {}) as Record<string, number>;
  const filtered = Boolean(get("search") || get("type") || get("month") || get("status") || get("leave_type") || get("position"));
  const setOpen = (id: number | null) => update({ buka: id }, { resetPage: false, replace: false });

  const remove = async (leave: LeaveData) => {
    const ok = await confirm({
      title: "Hapus catatan ini?",
      description: `${leave.type_label} ${leave.employee?.name ?? ""} (${leave.period_label}) akan dihapus. Hari itu kembali dihitung dari tap absen.`,
      confirmLabel: "Hapus",
      danger: true,
    });
    if (!ok) return;
    action.mutate({ method: "DELETE", path: `/admin/attendance-leaves/${leave.id}` }, { onSuccess: () => setOpen(null) });
  };

  const columns: Column<LeaveData>[] = [
    {
      key: "employee",
      header: "Karyawan",
      sortKey: "employee",
      primary: true,
      cell: (l) => (
        <div className="min-w-0">
          <p className="truncate font-medium text-ink">{l.employee?.name ?? "—"}</p>
          <p className="text-[11px] text-stone-400">{l.employee?.position || l.employee?.code}</p>
        </div>
      ),
    },
    { key: "type", header: "Jenis", sortKey: "type", cell: (l) => <Badge tone={tone(l.variant)}>{l.type_label}</Badge> },
    { key: "status", header: "Status", cell: (l) => (l.status_label ? <Badge tone={toneOf(l.status_tone)}>{l.status_label}</Badge> : null) },
    { key: "date", header: "Tanggal", sortKey: "date", cell: (l) => <span className="whitespace-nowrap text-stone-700">{l.period_label}</span> },
    { key: "days", header: "Lama", align: "right", cell: (l) => <span className="tabular text-stone-700">{duration(l)}</span> },
    {
      key: "reason",
      header: "Keterangan",
      cell: (l) => (
        <span className="block max-w-xs truncate text-stone-600" title={l.reason ?? undefined}>
          {l.reason || "—"}
        </span>
      ),
    },
    {
      key: "attachment",
      header: "Lampiran",
      hideOnMobile: true,
      cell: (l) =>
        l.has_attachment ? (
          <a
            href={`/admin/attendance-leaves/${l.id}/attachment`}
            target="_blank"
            rel="noopener"
            onClick={(e) => e.stopPropagation()}
            className="inline-flex items-center gap-1 text-xs font-medium text-sky-700 hover:underline"
          >
            <Icons.clipboard className="size-3.5" aria-hidden="true" />
            Lihat<span className="sr-only"> lampiran {l.employee?.name}</span>
          </a>
        ) : (
          <span className="text-xs text-stone-400">—</span>
        ),
    },
    { key: "creator", header: "Dicatat oleh", hideOnMobile: true, cell: (l) => <span className="text-xs text-stone-500">{l.creator?.name ?? "—"}</span> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (l) => (
        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          <Can ability="leaves.update">
            <Button asChild variant="ghost" size="icon-sm">
              <Link href={`/attendance-leaves/detail/edit?id=${l.id}`} aria-label={`Ubah catatan ${l.employee?.name ?? ""}`} title="Ubah">
                <Icons.pencil />
              </Link>
            </Button>
          </Can>
          <Can ability="leaves.delete">
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus catatan ${l.employee?.name ?? ""}`} title="Hapus" onClick={() => remove(l)}>
              <Icons.trash />
            </Button>
          </Can>
        </div>
      ),
    },
  ];

  const openLeave = leaves.find((l) => String(l.id) === open);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Cuti, Izin & Sakit"
        summary="Ketidakhadiran yang punya keterangan. Yang disetujui tidak dihitung tidak hadir; yang menunggu diputus di Persetujuan HR."
        actions={
          <Can ability="leaves.create">
            <Button asChild>
              <Link href="/attendance-leaves/create">
                <Icons.plus /> Catat Izin / Sakit / Cuti
              </Link>
            </Button>
          </Can>
        }
      />

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Izin bulan ini" value={data ? formatNumber(counts.izin ?? 0) : "…"} icon={<Icons.calendar />} />
        <StatCard label="Sakit bulan ini" value={data ? formatNumber(counts.sakit ?? 0) : "…"} icon={<Icons.warning />} />
        <StatCard label="Cuti bulan ini" value={data ? formatNumber(counts.cuti ?? 0) : "…"} icon={<Icons.calendarDays />} />
        <StatCard label="Tidak masuk hari ini" value={data ? formatNumber(data.awayToday) : "…"} hint="izin/sakit/cuti sehari penuh" icon={<Icons.users />} />
      </div>

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Jenis"
            value={get("type")}
            onChange={(type) => update({ type })}
            chips={[{ value: "", label: "Semua jenis" }, ...LEAVE_TYPES.map((t) => ({ value: t.value, label: t.label, count: data ? counts[t.value] ?? 0 : undefined }))]}
          />
          <FilterChips label="Status" value={get("status")} onChange={(status) => update({ status })} chips={statusChips(data ? statusCounts : undefined)} />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama karyawan..." className="min-w-0 flex-1" />
            <Select aria-label="Jenis cuti" value={get("leave_type")} onChange={(e) => update({ leave_type: e.target.value })} placeholder="Semua jenis cuti" options={[{ value: "", label: "Semua jenis cuti" }, ...namedOptions(data?.leaveTypes)]} className="sm:w-48" />
            <Select aria-label="Jabatan" value={get("position")} onChange={(e) => update({ position: e.target.value })} placeholder="Semua jabatan" options={[{ value: "", label: "Semua jabatan" }, ...namedOptions(data?.positions)]} className="sm:w-44" />
            <MonthInput aria-label="Bulan" value={month} onChange={(e) => update({ month: e.target.value || null })} className="sm:w-44" />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, type: null, month: null, status: null, leave_type: null, position: null })}>
                <Icons.refresh /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={leaves}
            columns={columns}
            rowKey={(l) => l.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(l) => setOpen(l.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption={`Izin, sakit & cuti ${formatMonth(month)}`}
            empty={
              <EmptyState icon={Icons.calendar} title="Belum ada catatan bulan ini" description="Catat izin, sakit, atau cuti supaya hari itu tidak dihitung tidak hadir." />
            }
          />
        )}
        <Pagination meta={data?.leaves.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="catatan" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? setOpen(null) : undefined)}
        title={openLeave ? `${openLeave.type_label} · ${openLeave.employee?.name ?? ""}` : "Catatan"}
        breadcrumb={<>Izin, Sakit & Cuti</>}
        footer={
          openLeave && (can("leaves.update") || can("leaves.delete")) ? (
            <div className="flex flex-wrap justify-end gap-2">
              <Can ability="leaves.delete">
                <Button variant="danger-outline" onClick={() => remove(openLeave)} loading={action.isPending}>
                  <Icons.trash /> Hapus
                </Button>
              </Can>
              <Can ability="leaves.update">
                <Button onClick={() => router.push(`/attendance-leaves/detail/edit?id=${openLeave.id}`)}>
                  <Icons.pencil /> Ubah
                </Button>
              </Can>
            </div>
          ) : null
        }
      >
        {openLeave ? (
          <DescriptionList
            items={[
              { label: "Karyawan", value: [openLeave.employee?.name, openLeave.employee?.code].filter(Boolean).join(" · ") },
              { label: "Jabatan", value: openLeave.employee?.position, hidden: !openLeave.employee?.position },
              { label: "Jenis", value: <Badge tone={tone(openLeave.variant)}>{openLeave.type_label}</Badge> },
              { label: "Status", value: openLeave.status_label ? <Badge tone={toneOf(openLeave.status_tone)}>{openLeave.status_label}</Badge> : "—" },
              { label: "Alasan ditolak", value: openLeave.rejection_reason, hidden: !openLeave.rejection_reason },
              { label: "Tanggal", value: openLeave.period_label },
              { label: "Lama", value: duration(openLeave) },
              { label: "Alasan", value: openLeave.reason || "—" },
              {
                label: "Lampiran",
                value: openLeave.has_attachment ? (
                  <a href={`/admin/attendance-leaves/${openLeave.id}/attachment`} target="_blank" rel="noopener" className="font-medium text-sky-700 hover:underline">
                    Lihat lampiran
                  </a>
                ) : (
                  "—"
                ),
              },
              { label: "Dicatat oleh", value: openLeave.creator?.name ?? "—" },
              { label: "Dicatat pada", value: formatDateTime(openLeave.created_at) },
            ]}
          />
        ) : (
          <EmptyState icon={Icons.calendar} title="Catatan tidak ada di halaman ini" description="Tutup panel lalu pilih catatan dari daftar." />
        )}
      </Sheet>
    </div>
  );
}

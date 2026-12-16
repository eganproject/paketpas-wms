"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import type { FormEvent } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { formatShortDay, toDateInput, type WorkShiftData } from "@/components/attendance/shared";
import { ShiftTimeline } from "@/components/work-shifts/shift-timeline";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select, DateInput } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { useForm } from "@/hooks/use-form";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface Holiday {
  id: number;
  date: string;
  name: string;
  is_collective_leave?: boolean;
}

interface WorkShiftsIndex {
  shifts: Paginated<WorkShiftData & { employees_count: number }>;
  holidays: Paginated<Holiday>;
  year: number;
}

export default function WorkShiftsPage() {
  const router = useRouter();
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const canEdit = can("work-shifts.update");
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<WorkShiftsIndex>("/admin/work-shifts", query);
  const action = useAdminAction({ followRedirect: false });
  const shifts = data?.shifts.data ?? [];

  const remove = async (shift: WorkShiftData) => {
    const ok = await confirm({
      title: "Hapus jam kerja ini?",
      description: `Jam kerja ${shift.name} akan dihapus. Jam kerja yang masih dipakai karyawan tidak bisa dihapus.`,
      confirmLabel: "Hapus",
      danger: true,
    });
    if (ok) action.mutate({ method: "DELETE", path: `/admin/work-shifts/${shift.id}` });
  };

  const columns: Column<WorkShiftsIndex["shifts"]["data"][number]>[] = [
    {
      key: "name",
      header: "Nama",
      sortKey: "name",
      primary: true,
      cell: (s) => (
        <div>
          <p className="font-medium text-ink">{s.name}</p>
          <ShiftTimeline shift={s} className="mt-1.5 w-36 max-md:hidden" />
        </div>
      ),
    },
    { key: "start", header: "Masuk", sortKey: "start", cell: (s) => <span className="tabular">{s.start_time.slice(0, 5)}</span> },
    {
      key: "end",
      header: "Pulang",
      sortKey: "end",
      cell: (s) => (
        <span className="tabular">
          {s.end_time.slice(0, 5)} {s.is_overnight ? <span className="text-[11px] text-stone-400">(besoknya)</span> : null}
        </span>
      ),
    },
    { key: "break", header: "Istirahat", hideOnMobile: true, cell: (s) => <span className="text-stone-600">{s.break_range ?? "—"}</span> },
    { key: "days", header: "Hari kerja", cell: (s) => <span className="text-stone-600">{s.days_label}</span> },
    {
      key: "tolerance",
      header: (
        <span title="Masuk sampai sekian menit setelah jam masuk masih dihitung tepat waktu. Lewat dari itu, telatnya dihitung dari jam masuk.">Toleransi telat</span>
      ),
      mobileLabel: "Toleransi telat",
      sortKey: "tolerance",
      align: "right",
      cell: (s) => <span className="tabular">{s.late_tolerance_minutes} menit</span>,
    },
    { key: "employees", header: "Karyawan", sortKey: "employees", align: "right", cell: (s) => <span className="font-semibold tabular">{formatNumber(s.employees_count)}</span> },
    { key: "status", header: "Status", sortKey: "status", cell: (s) => <Badge tone={s.is_active ? "success" : "danger"}>{s.is_active ? "Aktif" : "Nonaktif"}</Badge> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (s) =>
        canEdit ? (
          <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
            <Button asChild variant="ghost" size="icon-sm">
              <Link href={`/work-shifts/detail/edit?id=${s.id}`} aria-label={`Ubah jam kerja ${s.name}`} title="Ubah">
                <Icons.pencil />
              </Link>
            </Button>
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus jam kerja ${s.name}`} title="Hapus" onClick={() => remove(s)}>
              <Icons.trash />
            </Button>
          </div>
        ) : null,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Jam Kerja"
        summary="Jam masuk dan pulang yang dipakai untuk menentukan telat dan pulang cepat."
        actions={
          <Can ability="work-shifts.update">
            <Button asChild>
              <Link href="/work-shifts/create">
                <Icons.plus /> Tambah Jam Kerja
              </Link>
            </Button>
          </Can>
        }
      />

      <Card className="overflow-hidden">
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={shifts}
            columns={columns}
            rowKey={(s) => s.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={canEdit ? (s) => router.push(`/work-shifts/detail/edit?id=${s.id}`) : undefined}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar jam kerja"
            empty={
              <EmptyState
                icon={Icons.clock}
                title="Belum ada jam kerja"
                description="Buat minimal satu jam kerja, misalnya Reguler 08:00–17:00 Senin–Sabtu, lalu pilih di data karyawan."
                action={
                  canEdit ? (
                    <Button asChild>
                      <Link href="/work-shifts/create">
                        <Icons.plus /> Tambah Jam Kerja
                      </Link>
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={data?.shifts.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="jam kerja" />
      </Card>

      <HolidaysCard data={data} canEdit={canEdit} year={get("year") || String(data?.year ?? new Date().getFullYear())} onYear={(year) => update({ year, libur: null })} onPage={(libur) => update({ libur }, { resetPage: false })} />
    </div>
  );
}

function HolidaysCard({
  data,
  canEdit,
  year,
  onYear,
  onPage,
}: {
  data: WorkShiftsIndex | undefined;
  canEdit: boolean;
  year: string;
  onYear: (year: string) => void;
  onPage: (page: number) => void;
}) {
  const confirm = useConfirm();
  const remove = useAdminAction();
  const holidays = data?.holidays.data ?? [];
  const now = new Date().getFullYear();

  const destroy = async (holiday: Holiday) => {
    const ok = await confirm({ title: "Hapus hari libur ini?", description: `${holiday.name} akan kembali dihitung hari kerja.`, confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/holidays/${holiday.id}` });
  };

  return (
    <Card>
      <CardHeader
        title="Hari Libur Nasional & Cuti Bersama"
        description="Tanggal di sini tidak dihitung hari kerja untuk semua karyawan."
        action={
          <Select
            aria-label="Tahun"
            value={year}
            onChange={(e) => onYear(e.target.value)}
            options={[now - 1, now, now + 1].map((y) => ({ value: String(y), label: String(y) }))}
            className="w-28"
          />
        }
      />
      <CardBody className="space-y-4">
        {canEdit ? <NewHolidayForm /> : null}
        {data && holidays.length === 0 ? (
          <p className="text-sm text-stone-500">Belum ada hari libur di tahun {data.year}.</p>
        ) : (
          <ul className="divide-y divide-line rounded-xl border border-line">
            {holidays.map((holiday) => (
              <li key={holiday.id} className="flex items-center justify-between gap-3 px-3 py-2">
                <div className="flex min-w-0 flex-col gap-0.5 sm:flex-row sm:items-center sm:gap-3">
                  <span className="text-sm tabular text-stone-700 sm:w-36">
                    {formatShortDay(holiday.date)} {toDateInput(holiday.date).slice(0, 4)}
                  </span>
                  <span className="text-sm text-ink">
                    {holiday.name}
                    {holiday.is_collective_leave ? <span className="ml-2 rounded bg-amber-50 px-1.5 py-0.5 text-[11px] text-amber-800">Cuti bersama</span> : null}
                  </span>
                </div>
                {canEdit ? (
                  <Button variant="ghost" size="icon-sm" aria-label={`Hapus hari libur ${holiday.name}`} title="Hapus" onClick={() => destroy(holiday)}>
                    <Icons.trash />
                  </Button>
                ) : null}
              </li>
            ))}
          </ul>
        )}
        {holidays.length ? <Pagination meta={data?.holidays.meta} onPageChange={onPage} label="hari libur" /> : null}
      </CardBody>
    </Card>
  );
}

function NewHolidayForm() {
  const form = useForm({ date: "", name: "", is_collective_leave: false });
  const action = useAdminAction();
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "POST", path: "/admin/holidays", body: form.values },
      { onSuccess: () => form.reset({ date: "", name: "", is_collective_leave: false }), onError: (e) => form.setErrors(e.errors) },
    );
  };
  return (
    <form onSubmit={submit} noValidate className="flex flex-col gap-3 sm:flex-row sm:items-start">
      <Field error={form.error("date")} className="sm:w-48">
        <DateInput aria-label="Tanggal libur" value={form.values.date} onChange={(e) => form.set("date", e.target.value)} />
      </Field>
      <Field error={form.error("name")} className="flex-1">
        <Input aria-label="Nama hari libur" value={form.values.name} onChange={(e) => form.set("name", e.target.value)} placeholder="Nama hari libur, misalnya Idul Fitri" maxLength={120} />
      </Field>
      <div className="flex h-10 items-center">
        <Checkbox checked={form.values.is_collective_leave} onChange={(e) => form.set("is_collective_leave", e.target.checked)} label="Cuti bersama" />
      </div>
      <Button type="submit" variant="secondary" loading={action.isPending}>
        <Icons.plus /> Tambah
      </Button>
    </form>
  );
}

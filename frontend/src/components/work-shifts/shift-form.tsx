"use client";

import Link from "next/link";
import type { FormEvent } from "react";
import { Icons } from "@/components/icons";
import { BackLink, type WorkShiftData } from "@/components/attendance/shared";
import { ShiftTimeline } from "@/components/work-shifts/shift-timeline";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { cn } from "@/lib/utils";

const DAY_NAMES: Array<[number, string]> = [
  [1, "Sen"],
  [2, "Sel"],
  [3, "Rab"],
  [4, "Kam"],
  [5, "Jum"],
  [6, "Sab"],
  [7, "Min"],
];

export function ShiftFormPage({ id }: { id: string | null }) {
  const isEdit = id !== null;
  const { data, error, refetch, isLoading } = useAdminPage<{ shift: WorkShiftData | null }>(isEdit ? `/admin/work-shifts/${id}/edit` : "/admin/work-shifts/create");
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/work-shifts">Jam Kerja</BackLink>}
        title={isEdit ? (data?.shift ? `Ubah Jam Kerja ${data.shift.name}` : "Ubah Jam Kerja") : "Tambah Jam Kerja"}
        summary="Perubahan berlaku juga untuk hari-hari yang sudah lewat."
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : isEdit && !data.shift ? (
        <EmptyState title="Jam kerja tidak ditemukan" />
      ) : (
        <ShiftForm key={data.shift?.id ?? "new"} shift={data.shift} />
      )}
    </div>
  );
}

function ShiftForm({ shift }: { shift: WorkShiftData | null }) {
  const form = useForm({
    name: shift?.name ?? "",
    start_time: shift ? shift.start_time.slice(0, 5) : "08:00",
    end_time: shift ? shift.end_time.slice(0, 5) : "17:00",
    break_start: shift?.break_start ? shift.break_start.slice(0, 5) : "",
    break_end: shift?.break_end ? shift.break_end.slice(0, 5) : "",
    work_days: (shift?.work_days ?? [1, 2, 3, 4, 5, 6]).map(Number),
    late_tolerance_minutes: String(shift?.late_tolerance_minutes ?? 10),
    is_active: shift?.is_active ?? true,
  });
  const action = useAdminAction();
  const v = form.values;

  const toggleDay = (day: number) => form.set("work_days", v.work_days.includes(day) ? v.work_days.filter((d) => d !== day) : [...v.work_days, day].sort());

  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      {
        method: shift ? "PUT" : "POST",
        path: shift ? `/admin/work-shifts/${shift.id}` : "/admin/work-shifts",
        body: { ...v, break_start: v.break_start || null, break_end: v.break_end || null },
      },
      { onError: (e) => form.setErrors(e.errors) },
    );
  };

  return (
    <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-5 lg:grid-cols-3">
      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader title="Jam" />
          <CardBody className="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <Field label="Nama" error={form.error("name")} required className="sm:col-span-2">
              <Input value={v.name} onChange={(e) => form.set("name", e.target.value)} placeholder="Reguler, Pagi, Siang..." maxLength={60} autoFocus />
            </Field>
            <Field label="Jam masuk" error={form.error("start_time")} required>
              <Input type="time" value={v.start_time} onChange={(e) => form.set("start_time", e.target.value)} />
            </Field>
            <Field label="Jam pulang" error={form.error("end_time")} required hint="Lebih kecil dari jam masuk berarti pulang keesokan harinya (shift malam).">
              <Input type="time" value={v.end_time} onChange={(e) => form.set("end_time", e.target.value)} />
            </Field>
            <Field label="Istirahat mulai" error={form.error("break_start")}>
              <Input type="time" value={v.break_start} onChange={(e) => form.set("break_start", e.target.value)} />
            </Field>
            <Field label="Istirahat selesai" error={form.error("break_end")} hint="Hanya keterangan; tidak perlu tap saat istirahat.">
              <Input type="time" value={v.break_end} onChange={(e) => form.set("break_end", e.target.value)} />
            </Field>
            <div className="sm:col-span-2">
              <p className="mb-1.5 text-xs text-stone-500">Pratinjau 24 jam</p>
              <ShiftTimeline shift={{ ...v, name: v.name || "Jam kerja" }} className="h-2.5" />
              <div className="mt-1 flex justify-between text-[10px] tabular text-stone-400" aria-hidden="true">
                <span>00</span>
                <span>06</span>
                <span>12</span>
                <span>18</span>
                <span>24</span>
              </div>
            </div>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Hari Kerja" />
          <CardBody>
            <fieldset>
              <legend className="sr-only">Hari kerja</legend>
              <div className="flex flex-wrap gap-2">
                {DAY_NAMES.map(([value, label]) => {
                  const checked = v.work_days.includes(value);
                  return (
                    <label
                      key={value}
                      className={cn(
                        "flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-1.5 text-sm transition-colors",
                        checked ? "border-brand-500 bg-brand-50 font-semibold" : "border-line hover:bg-stone-50",
                      )}
                    >
                      <input type="checkbox" checked={checked} onChange={() => toggleDay(value)} className="size-4 accent-brand-500" />
                      {label}
                    </label>
                  );
                })}
              </div>
            </fieldset>
            {form.error("work_days") ? (
              <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                {form.error("work_days")}
              </p>
            ) : null}
          </CardBody>
        </Card>
      </div>

      <div className="space-y-5">
        <Card>
          <CardHeader title="Aturan" />
          <CardBody className="space-y-4">
            <Field label="Toleransi telat (menit)" error={form.error("late_tolerance_minutes")} required hint="Masuk sampai sekian menit setelah jam masuk masih dihitung tepat waktu.">
              <Input type="number" min={0} max={240} inputMode="numeric" value={v.late_tolerance_minutes} onChange={(e) => form.set("late_tolerance_minutes", e.target.value)} />
            </Field>
            <Checkbox
              checked={v.is_active}
              onChange={(e) => form.set("is_active", e.target.checked)}
              label="Aktif"
              description="Jam kerja nonaktif tidak bisa dipilih untuk karyawan baru."
            />
          </CardBody>
        </Card>
        <div className="flex justify-end gap-2">
          <Button asChild variant="secondary">
            <Link href="/work-shifts">Batal</Link>
          </Button>
          <Button type="submit" loading={action.isPending}>
            <Icons.check /> Simpan
          </Button>
        </div>
      </div>
    </form>
  );
}

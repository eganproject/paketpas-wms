"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { BackLink, LEAVE_TYPES, toDateInput, type LeaveData } from "@/components/attendance/shared";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select, Textarea } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { toFormData } from "@/lib/api";
import { todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";

export interface LeaveFormData {
  leave: LeaveData | null;
  employees: Array<{ id: number; code: string; name: string; position: string | null }>;
  selectedEmployee: number | null;
  selectedDate: string | null;
}

/** Halaman Catat / Ubah Izin, Sakit & Cuti (form.blade.php). */
export function LeaveFormPage({ id, query }: { id: string | null; query: Record<string, string> }) {
  const isEdit = id !== null;
  const path = isEdit ? `/admin/attendance-leaves/${id}/edit` : "/admin/attendance-leaves/create";
  const { data, error, refetch, isLoading } = useAdminPage<LeaveFormData>(path, isEdit ? undefined : query);
  const title = isEdit ? "Ubah Izin / Sakit / Cuti" : "Catat Izin / Sakit / Cuti";

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/attendance-leaves">Izin, Sakit & Cuti</BackLink>}
        title={title}
        summary="Dicatat oleh admin, tanpa persetujuan. Hari-hari ini tidak dihitung tidak hadir."
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : isEdit && !data.leave ? (
        <EmptyState title="Catatan tidak ditemukan" />
      ) : (
        <LeaveForm key={data.leave?.id ?? "new"} data={data} />
      )}
    </div>
  );
}

function LeaveForm({ data }: { data: LeaveFormData }) {
  const leave = data.leave;
  const fallbackDate = data.selectedDate || todayIso();
  const form = useForm({
    employee_id: String(data.selectedEmployee ?? ""),
    type: (leave?.type ?? "izin") as string,
    start_date: leave ? toDateInput(leave.start_date) : fallbackDate,
    end_date: leave ? toDateInput(leave.end_date) : fallbackDate,
    is_half_day: Boolean(leave?.is_half_day),
    reason: leave?.reason ?? "",
    remove_attachment: false,
  });
  const [attachment, setAttachment] = useState<File | null>(null);
  const action = useAdminAction();
  const v = form.values;

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const body = toFormData({
      ...v,
      end_date: v.is_half_day ? v.start_date : v.end_date,
      remove_attachment: leave?.has_attachment && v.remove_attachment ? true : undefined,
      attachment: attachment ?? undefined,
    });
    action.mutate(
      { method: leave ? "PUT" : "POST", path: leave ? `/admin/attendance-leaves/${leave.id}` : "/admin/attendance-leaves", body },
      { onError: (e) => form.setErrors(e.errors) },
    );
  };

  const typeLabel = LEAVE_TYPES.find((t) => t.value === v.type)?.label ?? "Izin";

  return (
    <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-5 lg:grid-cols-3">
      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader title="Keterangan Tidak Masuk" />
          <CardBody className="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <Field label="Karyawan" error={form.error("employee_id")} required className="sm:col-span-2">
              <Select
                value={v.employee_id}
                onChange={(e) => form.set("employee_id", e.target.value)}
                placeholder="Pilih karyawan"
                options={data.employees.map((e) => ({ value: String(e.id), label: `${e.name}${e.position ? ` · ${e.position}` : ""}` }))}
              />
            </Field>

            <fieldset className="sm:col-span-2">
              <legend className="text-[13px] font-medium text-stone-700">
                Jenis<span className="ml-0.5 text-red-500" aria-hidden="true">*</span>
              </legend>
              <div className="mt-1.5 flex flex-wrap gap-2">
                {LEAVE_TYPES.map((t) => (
                  <label
                    key={t.value}
                    className={cn(
                      "cursor-pointer rounded-lg border px-4 py-1.5 text-sm transition-colors has-[:focus-visible]:ring-3 has-[:focus-visible]:ring-brand-500/30",
                      v.type === t.value ? "border-brand-500 bg-brand-50 font-semibold text-ink ring-1 ring-brand-500" : "border-line text-stone-700 hover:bg-stone-50",
                    )}
                  >
                    <input type="radio" name="type" value={t.value} checked={v.type === t.value} onChange={() => form.set("type", t.value)} className="sr-only" />
                    {t.label}
                  </label>
                ))}
              </div>
              {form.error("type") ? (
                <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                  {form.error("type")}
                </p>
              ) : null}
            </fieldset>

            <Field label="Dari tanggal" error={form.error("start_date")} required>
              <Input
                type="date"
                value={v.start_date}
                onChange={(e) => {
                  const start = e.target.value;
                  form.set("start_date", start);
                  if (v.end_date < start || v.is_half_day) form.set("end_date", start);
                }}
              />
            </Field>
            <Field label="Sampai tanggal" error={form.error("end_date")} required>
              <Input
                type="date"
                value={v.is_half_day ? v.start_date : v.end_date}
                min={v.start_date}
                disabled={v.is_half_day}
                onChange={(e) => form.set("end_date", e.target.value)}
              />
            </Field>

            <div className="sm:col-span-2">
              <Checkbox
                checked={v.is_half_day}
                onChange={(e) => {
                  form.set("is_half_day", e.target.checked);
                  if (e.target.checked) form.set("end_date", v.start_date);
                }}
                label="Setengah hari"
                description="Untuk datang siang atau pulang lebih awal dengan izin. Jam datang/pulang hari itu tidak dihitung telat atau pulang cepat."
              />
              {form.error("is_half_day") ? (
                <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                  {form.error("is_half_day")}
                </p>
              ) : null}
            </div>

            <Field label="Alasan" error={form.error("reason")} className="sm:col-span-2">
              <Textarea
                rows={3}
                maxLength={500}
                value={v.reason}
                onChange={(e) => form.set("reason", e.target.value)}
                placeholder="Misalnya: demam, acara keluarga, urus dokumen"
              />
            </Field>
          </CardBody>
        </Card>
      </div>

      <div className="space-y-5">
        <Card>
          <CardHeader title="Lampiran" />
          <CardBody className="space-y-3">
            <Field error={form.error("attachment")} hint="Foto surat dokter atau dokumen lain. JPG/PNG/PDF, maks 5 MB. Opsional." label="Berkas lampiran">
              <Input
                type="file"
                accept="image/*,application/pdf"
                onChange={(e) => {
                  setAttachment(e.target.files?.[0] ?? null);
                  form.setErrors((prev) => {
                    const next = { ...prev };
                    delete next.attachment;
                    return next;
                  });
                }}
              />
            </Field>
            {leave?.has_attachment ? (
              <div className="flex items-center justify-between gap-2 rounded-lg bg-stone-50 px-3 py-2 text-sm">
                <a href={`/admin/attendance-leaves/${leave.id}/attachment`} target="_blank" rel="noopener" className="font-medium text-sky-700 hover:underline">
                  Lampiran saat ini
                </a>
                <Checkbox checked={v.remove_attachment} onChange={(e) => form.set("remove_attachment", e.target.checked)} label="Hapus" />
              </div>
            ) : null}
          </CardBody>
        </Card>

        <div className="rounded-[var(--radius-card)] border border-line bg-stone-50 p-4 text-sm text-stone-600" aria-live="polite">
          Absensi tanggal ini otomatis berubah jadi <b className="text-ink">{typeLabel}</b> dan tidak dihitung tidak hadir di rekap.
        </div>

        <div className="flex justify-end gap-2">
          <Button asChild variant="secondary">
            <Link href="/attendance-leaves">Batal</Link>
          </Button>
          <Button type="submit" loading={action.isPending}>
            <Icons.check /> Simpan
          </Button>
        </div>
      </div>
    </form>
  );
}

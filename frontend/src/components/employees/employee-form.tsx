"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { ATTENDANCE_METHODS, BackLink, toDateInput, type EmployeeData, type WorkShiftData } from "@/components/attendance/shared";
import type { BadgeTone } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select, DateInput } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";

export const METHOD_TONES: Record<string, BadgeTone> = { machine: "neutral", phone: "info", both: "purple" };

const METHOD_HELP: Record<string, { icon: keyof typeof Icons; text: string }> = {
  machine: { icon: "fingerprint", text: "Tap jari di mesin fingerprint gudang." },
  phone: { icon: "phone", text: "Absen dari aplikasi Android: selfie + lokasi GPS." },
  both: { icon: "circleCheck", text: "Boleh dua-duanya, misalnya mesin saat di gudang, HP saat tugas luar." },
};

export interface EmployeeFormData {
  employee: EmployeeData | null;
  positions: Array<{ id: number; name: string; role_id: number | null; role: { id: number; name: string } | null }>;
  code: string;
  users: Array<{ id: number; name: string; email: string; role_id: number | null }>;
  shifts: WorkShiftData[];
  supervisors?: Array<{ id: number; code: string; name: string; position: string | null }>;
  patterns?: Array<{ id: number; name: string }>;
  employmentStatuses?: Record<string, string>;
  defaultMethod: string;
}

/** Tambah / Ubah Karyawan (create/edit.blade.php + form.blade.php). */
export function EmployeeFormPage({ id }: { id: string | null }) {
  const isEdit = id !== null;
  const { data, error, refetch, isLoading } = useAdminPage<EmployeeFormData>(isEdit ? `/admin/employees/${id}/edit` : "/admin/employees/create");

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/employees">Karyawan</BackLink>}
        title={isEdit ? (data?.employee ? `Ubah ${data.employee.name}` : "Ubah Karyawan") : "Tambah Karyawan"}
        summary={isEdit ? "Perubahan jam kerja berlaku juga untuk hari-hari yang sudah lewat." : "Daftarkan karyawan dan pilih cara absennya."}
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : isEdit && !data.employee ? (
        <EmptyState title="Karyawan tidak ditemukan" />
      ) : (
        <EmployeeForm key={data.employee?.id ?? "new"} data={data} />
      )}
    </div>
  );
}

function EmployeeForm({ data }: { data: EmployeeFormData }) {
  const { can } = useSession();
  const employee = data.employee;
  const form = useForm({
    name: employee?.name ?? "",
    job_position_id: employee?.job_position_id ? String(employee.job_position_id) : "",
    phone: employee?.phone ?? "",
    attendance_method: (employee?.attendance_method ?? data.defaultMethod ?? "both") as string,
    machine_pin: employee?.machine_pin ?? "",
    user_id: employee?.user_id ? String(employee.user_id) : "",
    work_shift_id: employee?.work_shift_id ? String(employee.work_shift_id) : "",
    joined_at: employee ? toDateInput(employee.joined_at) : todayIso(),
    supervisor_id: employee?.supervisor_id ? String(employee.supervisor_id) : "",
    shift_pattern_id: employee?.shift_pattern_id ? String(employee.shift_pattern_id) : "",
    pattern_start_date: employee?.pattern_start_date ? toDateInput(employee.pattern_start_date) : "",
    employment_status: employee?.employment_status ?? "tetap",
    contract_end_date: employee?.contract_end_date ? toDateInput(employee.contract_end_date) : "",
    is_active: employee?.is_active ?? true,
  });
  const [syncRole, setSyncRole] = useState(true);
  const action = useAdminAction();
  const v = form.values;

  const targetRole = data.positions.find((p) => String(p.id) === v.job_position_id)?.role ?? null;
  const user = data.users.find((u) => String(u.id) === v.user_id);
  const roleDiffers = v.attendance_method !== "machine" && Boolean(user) && targetRole !== null && Number(user?.role_id) !== targetRole.id;
  const canSync = can("users.update");

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const body = {
      ...v,
      job_position_id: v.job_position_id || null,
      user_id: v.user_id || null,
      work_shift_id: v.work_shift_id || null,
      joined_at: v.joined_at || null,
      supervisor_id: v.supervisor_id || null,
      shift_pattern_id: v.shift_pattern_id || null,
      pattern_start_date: v.shift_pattern_id ? v.pattern_start_date || null : null,
      employment_status: v.employment_status || null,
      contract_end_date: v.employment_status === "kontrak" || v.employment_status === "percobaan" ? v.contract_end_date || null : null,
      // Blade: kotak "Samakan peran" selalu ikut terkirim (tercentang) bagi yang boleh mengubah pengguna.
      ...(canSync && syncRole ? { sync_role: true } : {}),
    };
    action.mutate(
      { method: employee ? "PUT" : "POST", path: employee ? `/admin/employees/${employee.id}` : "/admin/employees", body },
      { onError: (e) => form.setErrors(e.errors) },
    );
  };

  return (
    <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-5 lg:grid-cols-3">
      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader title="Identitas" />
          <CardBody className="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <Field label="Kode" hint="Dibuat otomatis oleh sistem.">
              <Input value={data.code} className="font-mono" disabled readOnly />
            </Field>
            <Field label="Nama Lengkap" error={form.error("name")} required>
              <Input value={v.name} onChange={(e) => form.set("name", e.target.value)} maxLength={120} autoFocus />
            </Field>
            <Field
              label="Jabatan"
              error={form.error("job_position_id")}
              hint={data.positions.length === 0 ? "Belum ada jabatan. Tambahkan dulu di tab Jabatan." : "Pilihan jabatan dan peran bawaannya diatur di tab Jabatan."}
            >
              <Select
                value={v.job_position_id}
                onChange={(e) => form.set("job_position_id", e.target.value)}
                placeholder="Belum diatur"
                options={data.positions.map((p) => ({ value: String(p.id), label: `${p.name}${p.role ? ` · peran ${p.role.name}` : ""}` }))}
              />
            </Field>
            <Field label="Nomor HP" error={form.error("phone")}>
              <Input value={v.phone} onChange={(e) => form.set("phone", e.target.value)} placeholder="08xxxxxxxxxx" maxLength={30} inputMode="tel" />
            </Field>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Cara Absen" description="Pilih bagaimana karyawan ini mencatat jam masuk dan pulang." />
          <CardBody>
            <fieldset>
              <legend className="sr-only">Metode absen</legend>
              <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                {ATTENDANCE_METHODS.map((m) => {
                  const Icon = Icons[METHOD_HELP[m.value].icon];
                  return (
                    <label
                      key={m.value}
                      className={cn(
                        "flex cursor-pointer flex-col gap-1 rounded-xl border p-3.5 transition-colors has-[:focus-visible]:ring-3 has-[:focus-visible]:ring-brand-500/30",
                        v.attendance_method === m.value ? "border-brand-500 bg-brand-50/50 ring-1 ring-brand-500" : "border-line hover:bg-stone-50",
                      )}
                    >
                      <span className="flex items-center gap-2 text-sm font-semibold text-ink">
                        <input
                          type="radio"
                          name="attendance_method"
                          value={m.value}
                          checked={v.attendance_method === m.value}
                          onChange={() => form.set("attendance_method", m.value)}
                          className="size-4 accent-brand-500"
                        />
                        <Icon className="size-4 text-stone-500" aria-hidden="true" /> {m.label}
                      </span>
                      <span className="text-xs text-stone-500">{METHOD_HELP[m.value].text}</span>
                    </label>
                  );
                })}
              </div>
            </fieldset>
            {form.error("attendance_method") ? (
              <p role="alert" className="mt-1.5 text-xs font-medium text-red-600">
                {form.error("attendance_method")}
              </p>
            ) : null}

            <div className="mt-5 grid grid-cols-1 gap-5 sm:grid-cols-2">
              {v.attendance_method !== "phone" ? (
                <Field
                  label="PIN di Mesin"
                  required={v.attendance_method === "machine"}
                  error={form.error("machine_pin")}
                  hint={`Nomor ID yang dipakai saat mendaftarkan sidik jari karyawan ini di mesin. ${v.attendance_method === "machine" ? "Wajib untuk metode Mesin." : "Isi kalau karyawan juga tap di mesin."}`}
                >
                  <Input value={v.machine_pin} onChange={(e) => form.set("machine_pin", e.target.value)} className="font-mono" maxLength={20} placeholder="Misalnya 101" />
                </Field>
              ) : null}
              {v.attendance_method !== "machine" ? (
                <Field
                  label="Akun Login WMS"
                  required={v.attendance_method === "phone"}
                  error={form.error("user_id")}
                  hint={`Karyawan login ke aplikasi HP dengan akun ini untuk absen. ${
                    v.attendance_method === "phone"
                      ? "Wajib untuk metode HP. Belum ada akunnya? Buat di menu Pengguna & Akses, lalu pilih karyawan ini di sana."
                      : "Isi kalau karyawan juga absen dari HP."
                  }`}
                >
                  <Select
                    value={v.user_id}
                    onChange={(e) => form.set("user_id", e.target.value)}
                    placeholder="Tanpa akun"
                    options={data.users.map((u) => ({ value: String(u.id), label: `${u.name} · ${u.email}` }))}
                  />
                </Field>
              ) : null}
            </div>

            {canSync && roleDiffers && targetRole ? (
              <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50/60 p-3.5">
                <Checkbox
                  checked={syncRole}
                  onChange={(e) => setSyncRole(e.target.checked)}
                  label={
                    <>
                      Samakan peran akun dengan jabatan: jadikan <strong>{targetRole.name}</strong>.
                    </>
                  }
                  description="Hilangkan centang kalau akun ini memang diberi peran lain."
                />
              </div>
            ) : null}
          </CardBody>
        </Card>
      </div>

      <div className="space-y-5">
        <Card>
          <CardHeader title="Jam Kerja" />
          <CardBody className="space-y-4">
            <Field label="Jam kerja" error={form.error("work_shift_id")} hint="Dipakai untuk menentukan telat dan pulang cepat. Atur pilihannya di menu Jam Kerja.">
              <Select
                value={v.work_shift_id}
                onChange={(e) => form.set("work_shift_id", e.target.value)}
                placeholder="Belum diatur"
                options={data.shifts.map((s) => ({ value: String(s.id), label: `${s.name} · ${s.time_range} · ${s.days_label}` }))}
              />
            </Field>
            {data.patterns?.length ? (
              <Field label="Pola shift" error={form.error("shift_pattern_id")} hint="Kosongkan bila jadwal mengikuti jam kerja di atas. Bisa juga dipasang massal di Jadwal Shift.">
                <Select
                  value={v.shift_pattern_id}
                  onChange={(e) => form.set("shift_pattern_id", e.target.value)}
                  options={[{ value: "", label: "Tanpa pola" }, ...data.patterns.map((p) => ({ value: String(p.id), label: p.name }))]}
                />
              </Field>
            ) : null}
            {v.shift_pattern_id ? (
              <Field label="Hari pertama pola" error={form.error("pattern_start_date")} required>
                <DateInput value={v.pattern_start_date} onChange={(e) => form.set("pattern_start_date", e.target.value)} />
              </Field>
            ) : null}
            <Field label="Tanggal mulai kerja" error={form.error("joined_at")} hint="Hari sebelum tanggal ini tidak dihitung tidak hadir. Dipakai juga untuk hak cuti dan THR.">
              <DateInput value={v.joined_at} onChange={(e) => form.set("joined_at", e.target.value)} />
            </Field>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Kepegawaian" />
          <CardBody className="space-y-4">
            <Field label="Atasan langsung" error={form.error("supervisor_id")} hint="Menyetujui pengajuan cuti, lembur, dan lainnya di tingkat pertama (atasan harus punya akun).">
              <Select
                value={v.supervisor_id}
                onChange={(e) => form.set("supervisor_id", e.target.value)}
                options={[{ value: "", label: "Tanpa atasan" }, ...(data.supervisors ?? []).map((e) => ({ value: String(e.id), label: `${e.name}${e.position ? ` · ${e.position}` : ""}` }))]}
              />
            </Field>
            <Field label="Status karyawan" error={form.error("employment_status")}>
              <Select value={v.employment_status} onChange={(e) => form.set("employment_status", e.target.value)} options={Object.entries(data.employmentStatuses ?? {}).map(([value, label]) => ({ value, label }))} />
            </Field>
            {v.employment_status === "kontrak" || v.employment_status === "percobaan" ? (
              <Field label="Kontrak/percobaan berakhir" error={form.error("contract_end_date")} hint="Muncul di saringan Kontrak berakhir ≤ 30 hari.">
                <DateInput value={v.contract_end_date} onChange={(e) => form.set("contract_end_date", e.target.value)} />
              </Field>
            ) : null}
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Status" />
          <CardBody>
            <Checkbox
              checked={v.is_active}
              onChange={(e) => form.set("is_active", e.target.checked)}
              label="Aktif"
              description="Karyawan nonaktif tidak dihitung di absensi dan tidak bisa absen dari HP."
            />
          </CardBody>
        </Card>

        <div className="flex justify-end gap-2">
          <Button asChild variant="secondary">
            <Link href="/employees">Batal</Link>
          </Button>
          <Button type="submit" loading={action.isPending}>
            <Icons.check /> Simpan
          </Button>
        </div>
      </div>
    </form>
  );
}

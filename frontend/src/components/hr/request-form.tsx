"use client";

import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Modal } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { Checkbox, DateInput, Input, MonthInput, Select, Textarea } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { toFormData } from "@/lib/api";
import { formatRupiah, todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";
import { employeeOptions, type EmployeeOption, type RequestType } from "./shared";

export interface LeaveTypeOption {
  id: number;
  name: string;
  category: string;
  uses_balance?: boolean;
  allow_half_day?: boolean;
  requires_attachment?: boolean;
  max_days_per_request?: number | null;
  min_notice_days?: number | null;
}

export interface ShiftOption {
  id: number;
  name: string;
  start_time: string;
  end_time: string;
}

export interface ReimbursementTypeOption {
  id: number;
  name: string;
  per_claim_limit?: number | string | null;
  annual_limit?: number | string | null;
  requires_receipt?: boolean;
}

export const FORM_TITLES: Record<RequestType, string> = {
  leave: "Cuti / Izin / Sakit",
  overtime: "Lembur",
  correction: "Koreksi Absen",
  shift_change: "Tukar Shift",
  reimbursement: "Reimbursement",
  loan: "Kasbon / Pinjaman",
};

/**
 * Form pengajuan untuk satu jenis. Dipakai admin (dengan pilihan karyawan,
 * langsung disetujui) dan Pengajuan Saya (karyawan sendiri, lewat alur
 * persetujuan).
 */
export function RequestFormModal({
  kind,
  path,
  employees,
  leaveTypes = [],
  shifts = [],
  reimbursementTypes = [],
  byAdmin = false,
  onClose,
}: {
  kind: RequestType;
  path: string;
  employees?: EmployeeOption[];
  leaveTypes?: LeaveTypeOption[];
  shifts?: ShiftOption[];
  reimbursementTypes?: ReimbursementTypeOption[];
  byAdmin?: boolean;
  onClose: () => void;
}) {
  const action = useAdminAction({ followRedirect: false });
  const today = todayIso();
  const [v, setValues] = useState<Record<string, string | boolean>>({
    employee_id: "",
    leave_type_id: String(leaveTypes[0]?.id ?? ""),
    start_date: today,
    end_date: today,
    is_half_day: false,
    date: today,
    start_time: "17:00",
    end_time: "19:00",
    compensation: "paid",
    check_in: "",
    check_out: "",
    to_shift_id: "",
    reimbursement_type_id: String(reimbursementTypes[0]?.id ?? ""),
    expense_date: today,
    amount: "",
    description: "",
    payout: "payroll",
    kind: "kasbon",
    principal: "",
    installments: "1",
    start_period: today.slice(0, 7),
    reason: "",
  });
  const [file, setFile] = useState<File | null>(null);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const set = (key: string, value: string | boolean) => {
    setValues((prev) => ({ ...prev, [key]: value }));
    setErrors((prev) => {
      if (!prev[key]) return prev;
      const next = { ...prev };
      delete next[key];
      return next;
    });
  };
  const err = (key: string) => errors[key]?.[0];
  const s = (key: string) => String(v[key] ?? "");

  const leaveType = leaveTypes.find((t) => String(t.id) === s("leave_type_id"));
  const claimType = reimbursementTypes.find((t) => String(t.id) === s("reimbursement_type_id"));
  const perInstallment = Number(s("principal")) > 0 && Number(s("installments")) > 0 ? Number(s("principal")) / Number(s("installments")) : null;

  const fields: Record<RequestType, string[]> = {
    leave: ["leave_type_id", "start_date", "end_date", "is_half_day", "reason"],
    overtime: ["date", "start_time", "end_time", "compensation", "reason"],
    correction: ["date", "check_in", "check_out", "reason"],
    shift_change: ["date", "to_shift_id", "reason"],
    reimbursement: ["reimbursement_type_id", "expense_date", "amount", "description", "payout"],
    loan: ["kind", "principal", "installments", "start_period", "reason"],
  };
  const fileKey = kind === "reimbursement" ? "receipt" : kind === "leave" || kind === "correction" ? "attachment" : null;

  const submit = (event?: FormEvent) => {
    event?.preventDefault();
    const body: Record<string, unknown> = {};
    if (employees) body.employee_id = s("employee_id");
    for (const key of fields[kind]) body[key] = v[key];
    if (kind === "leave" && v.is_half_day) body.end_date = v.start_date;
    if (fileKey && file) body[fileKey] = file;
    action.mutate({ method: "POST", path, body: toFormData(body) }, { onSuccess: onClose, onError: (e) => setErrors(e.errors ?? {}) });
  };

  return (
    <Modal
      open
      size="lg"
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title={`${byAdmin ? "Catat" : "Ajukan"} ${FORM_TITLES[kind]}`}
      description={byAdmin ? "Dicatat admin: langsung disetujui tanpa alur persetujuan." : "Dikirim ke penyetuju sesuai alur perusahaan."}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Batal
          </Button>
          <Button onClick={() => submit()} loading={action.isPending}>
            <Icons.send /> {byAdmin ? "Simpan" : "Kirim pengajuan"}
          </Button>
        </>
      }
    >
      <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        {employees ? (
          <Field label="Karyawan" error={err("employee_id")} required className="sm:col-span-2">
            <Select value={s("employee_id")} onChange={(e) => set("employee_id", e.target.value)} placeholder="Pilih karyawan" options={employeeOptions(employees)} />
          </Field>
        ) : null}

        {kind === "leave" ? (
          <>
            <Field label="Jenis" error={err("leave_type_id")} required className="sm:col-span-2">
              <Select value={s("leave_type_id")} onChange={(e) => set("leave_type_id", e.target.value)} options={leaveTypes.map((t) => ({ value: String(t.id), label: t.name }))} />
            </Field>
            <Field label="Dari tanggal" error={err("start_date")} required>
              <DateInput
                value={s("start_date")}
                onChange={(e) => {
                  set("start_date", e.target.value);
                  if (s("end_date") < e.target.value) set("end_date", e.target.value);
                }}
              />
            </Field>
            <Field label="Sampai tanggal" error={err("end_date")} required>
              <DateInput value={v.is_half_day ? s("start_date") : s("end_date")} min={s("start_date")} disabled={Boolean(v.is_half_day)} onChange={(e) => set("end_date", e.target.value)} />
            </Field>
            {leaveType?.allow_half_day !== false ? (
              <div className="sm:col-span-2">
                <Checkbox checked={Boolean(v.is_half_day)} onChange={(e) => set("is_half_day", e.target.checked)} label="Setengah hari" />
              </div>
            ) : null}
            {leaveType && (leaveType.max_days_per_request || leaveType.min_notice_days || leaveType.uses_balance) ? (
              <p className="text-xs text-stone-500 sm:col-span-2">
                {[
                  leaveType.uses_balance ? "Memotong saldo cuti." : null,
                  leaveType.max_days_per_request ? `Maks ${leaveType.max_days_per_request} hari sekali ajukan.` : null,
                  leaveType.min_notice_days && !byAdmin ? `Ajukan paling lambat H-${leaveType.min_notice_days}.` : null,
                ]
                  .filter(Boolean)
                  .join(" ")}
              </p>
            ) : null}
          </>
        ) : null}

        {kind === "overtime" ? (
          <>
            <Field label="Tanggal" error={err("date")} required className="sm:col-span-2">
              <DateInput value={s("date")} onChange={(e) => set("date", e.target.value)} />
            </Field>
            <Field label="Mulai" error={err("start_time")} required>
              <Input type="time" value={s("start_time")} onChange={(e) => set("start_time", e.target.value)} />
            </Field>
            <Field label="Selesai" hint="Lewat tengah malam boleh (mis. 22:00–01:00)." error={err("end_time")} required>
              <Input type="time" value={s("end_time")} onChange={(e) => set("end_time", e.target.value)} />
            </Field>
            <ChoiceField
              label="Kompensasi"
              value={s("compensation")}
              onChange={(value) => set("compensation", value)}
              options={[
                { value: "paid", label: "Dibayar (upah lembur)" },
                { value: "leave", label: "Ganti cuti" },
              ]}
              error={err("compensation")}
            />
          </>
        ) : null}

        {kind === "correction" ? (
          <>
            <Field label="Tanggal" error={err("date")} required className="sm:col-span-2">
              <DateInput value={s("date")} max={todayIso()} onChange={(e) => set("date", e.target.value)} />
            </Field>
            <Field label="Jam masuk" error={err("check_in")}>
              <Input type="time" value={s("check_in")} onChange={(e) => set("check_in", e.target.value)} />
            </Field>
            <Field label="Jam pulang" hint="Isi salah satu atau keduanya." error={err("check_out")}>
              <Input type="time" value={s("check_out")} onChange={(e) => set("check_out", e.target.value)} />
            </Field>
          </>
        ) : null}

        {kind === "shift_change" ? (
          <>
            <Field label="Tanggal" error={err("date")} required>
              <DateInput value={s("date")} min={byAdmin ? undefined : todayIso()} onChange={(e) => set("date", e.target.value)} />
            </Field>
            <Field label="Jadi shift" error={err("to_shift_id")}>
              <Select value={s("to_shift_id")} onChange={(e) => set("to_shift_id", e.target.value)} options={[{ value: "", label: "Libur" }, ...shifts.map((x) => ({ value: String(x.id), label: `${x.name} ${x.start_time.slice(0, 5)}–${x.end_time.slice(0, 5)}` }))]} />
            </Field>
          </>
        ) : null}

        {kind === "reimbursement" ? (
          <>
            <Field label="Jenis" error={err("reimbursement_type_id")} required>
              <Select value={s("reimbursement_type_id")} onChange={(e) => set("reimbursement_type_id", e.target.value)} options={reimbursementTypes.map((t) => ({ value: String(t.id), label: t.name }))} />
            </Field>
            <Field label="Tanggal nota" error={err("expense_date")} required>
              <DateInput value={s("expense_date")} max={todayIso()} onChange={(e) => set("expense_date", e.target.value)} />
            </Field>
            <Field
              label="Jumlah (Rp)"
              hint={[claimType?.per_claim_limit ? `Maks ${formatRupiah(claimType.per_claim_limit)} per klaim.` : null, claimType?.annual_limit ? `Maks ${formatRupiah(claimType.annual_limit)} per tahun.` : null].filter(Boolean).join(" ") || undefined}
              error={err("amount")}
              required
            >
              <Input type="number" inputMode="numeric" min={1} value={s("amount")} onChange={(e) => set("amount", e.target.value)} />
            </Field>
            <ChoiceField
              label="Dibayar"
              value={s("payout")}
              onChange={(value) => set("payout", value)}
              options={[
                { value: "payroll", label: "Bersama gaji" },
                { value: "direct", label: "Langsung" },
              ]}
              error={err("payout")}
            />
            <Field label="Keterangan" error={err("description")} required className="sm:col-span-2">
              <Textarea rows={2} maxLength={500} value={s("description")} onChange={(e) => set("description", e.target.value)} />
            </Field>
          </>
        ) : null}

        {kind === "loan" ? (
          <>
            <ChoiceField
              label="Jenis"
              value={s("kind")}
              onChange={(value) => set("kind", value)}
              options={[
                { value: "kasbon", label: "Kasbon" },
                { value: "pinjaman", label: "Pinjaman" },
              ]}
              error={err("kind")}
            />
            <Field label="Jumlah (Rp)" error={err("principal")} required>
              <Input type="number" inputMode="numeric" min={1} value={s("principal")} onChange={(e) => set("principal", e.target.value)} />
            </Field>
            <Field label="Dicicil (kali)" hint={perInstallment ? `± ${formatRupiah(Math.floor(perInstallment))} per bulan, dipotong dari gaji.` : "Dipotong dari gaji setiap bulan."} error={err("installments")} required>
              <Input type="number" inputMode="numeric" min={1} max={60} value={s("installments")} onChange={(e) => set("installments", e.target.value)} />
            </Field>
            <Field label="Mulai dipotong" error={err("start_period")} required>
              <MonthInput value={s("start_period")} onChange={(e) => set("start_period", e.target.value)} />
            </Field>
          </>
        ) : null}

        {kind !== "reimbursement" ? (
          <Field label="Alasan" error={err("reason")} required={!byAdmin || kind !== "leave"} className="sm:col-span-2">
            <Textarea rows={2} maxLength={500} value={s("reason")} onChange={(e) => set("reason", e.target.value)} />
          </Field>
        ) : null}

        {fileKey ? (
          <Field
            label={kind === "reimbursement" ? "Foto nota" : "Lampiran"}
            hint={`JPG/PNG/PDF, maks 5 MB.${(kind === "leave" && leaveType?.requires_attachment) || (kind === "reimbursement" && claimType?.requires_receipt) ? " Wajib untuk jenis ini." : " Opsional."}`}
            error={err(fileKey)}
            className="sm:col-span-2"
          >
            <Input type="file" accept="image/*,application/pdf" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
          </Field>
        ) : null}
        {err("status") || err("days") || err("balance") ? <p className="text-xs font-medium text-red-600 sm:col-span-2">{err("status") ?? err("days") ?? err("balance")}</p> : null}
      </form>
    </Modal>
  );
}

function ChoiceField({ label, value, onChange, options, error }: { label: string; value: string; onChange: (value: string) => void; options: Array<{ value: string; label: string }>; error?: string }) {
  return (
    <fieldset>
      <legend className="text-[13px] font-medium text-stone-700">{label}</legend>
      <div className="mt-1.5 flex flex-wrap gap-2">
        {options.map((o) => (
          <label key={o.value} className={cn("cursor-pointer rounded-lg border px-3 py-1.5 text-sm", value === o.value ? "border-brand-500 bg-brand-50 font-semibold text-ink ring-1 ring-brand-500" : "border-line text-stone-700 hover:bg-stone-50")}>
            <input type="radio" className="sr-only" checked={value === o.value} onChange={() => onChange(o.value)} />
            {o.label}
          </label>
        ))}
      </div>
      {error ? <p className="mt-1.5 text-xs font-medium text-red-600">{error}</p> : null}
    </fieldset>
  );
}

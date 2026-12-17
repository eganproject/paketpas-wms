"use client";

import type { FormEvent } from "react";
import { Icons } from "@/components/icons";
import { money, type ManualLine, type PayslipData, type PayslipLineData } from "@/components/payroll/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select, Textarea } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { formatNumber, formatPercent } from "@/lib/format";

const GROUPS: Array<{ group: PayslipLineData["group"]; title: string; total?: keyof PayslipData }> = [
  { group: "earning", title: "Pendapatan", total: "total_earnings" },
  { group: "deduction", title: "Potongan", total: "total_deductions" },
  { group: "employer", title: "Dibayar perusahaan (tidak memotong gaji)" },
];

function LineList({ lines }: { lines: PayslipLineData[] }) {
  return (
    <ul className="divide-y divide-line">
      {lines.map((line) => (
        <li key={line.id} className="flex items-start justify-between gap-3 py-1.5 text-sm">
          <div className="min-w-0">
            <p className="text-ink">{line.label}</p>
            {line.note ? <p className="text-[11px] text-stone-400">{line.note}</p> : null}
          </div>
          <span className="shrink-0 tabular text-stone-800">{money(line.line_amount)}</span>
        </li>
      ))}
    </ul>
  );
}

/** Rincian slip gaji + isian (lembur, baris tambahan, masa pajak terakhir) selama draft. */
export function PayslipPanel({ payslip, runId, editable }: { payslip: PayslipData; runId: number; editable: boolean }) {
  const info = payslip.lines.filter((l) => l.group === "info");
  const infoValue = (code: string) => info.find((l) => l.code === code);

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap gap-2">
        <Badge>{payslip.position || "Tanpa jabatan"}</Badge>
        <Badge>PTKP {payslip.ptkp_status}</Badge>
        {payslip.ter_category ? <Badge>TER {payslip.ter_category}</Badge> : null}
        {payslip.is_final_period ? <Badge tone="info">Masa pajak terakhir</Badge> : null}
        <Badge tone="neutral">{payslip.pay_basis === "daily" ? "Upah harian" : "Gaji bulanan"}</Badge>
      </div>

      <dl className="grid grid-cols-3 gap-2 text-center text-xs">
        {[
          ["Hari kerja", payslip.period_workdays],
          ["Hadir", payslip.present_days],
          ["Tidak hadir", payslip.absent_days],
          ["Izin/Sakit/Cuti", `${payslip.permission_days}/${payslip.sick_days}/${payslip.leave_days}`],
          ["Telat", `${payslip.late_count}x · ${payslip.late_minutes} mnt`],
          ["Lembur", `${formatNumber(Number(payslip.overtime_hours) + Number(payslip.overtime_holiday_hours))} jam`],
        ].map(([label, value]) => (
          <div key={String(label)} className="rounded-lg bg-stone-50 px-2 py-2">
            <dt className="text-stone-500">{label}</dt>
            <dd className="mt-0.5 font-semibold text-ink tabular">{value}</dd>
          </div>
        ))}
      </dl>

      {GROUPS.map(({ group, title, total }) => {
        const lines = payslip.lines.filter((l) => l.group === group);
        if (!lines.length && group === "employer") return null;
        return (
          <section key={group}>
            <h3 className="mb-1 text-xs font-semibold uppercase tracking-wide text-stone-500">{title}</h3>
            {lines.length ? <LineList lines={lines} /> : <p className="py-1.5 text-sm text-stone-400">Tidak ada.</p>}
            {total ? (
              <div className="mt-1 flex justify-between border-t border-stone-300 pt-1.5 text-sm font-semibold">
                <span>Total {title.toLowerCase()}</span>
                <span className="tabular">{money(payslip[total])}</span>
              </div>
            ) : null}
          </section>
        );
      })}

      <div className="flex items-center justify-between rounded-xl bg-brand-100 px-4 py-3">
        <span className="text-sm font-semibold text-ink">Gaji bersih</span>
        <span className="text-lg font-semibold tabular text-ink">{money(payslip.net_pay)}</span>
      </div>
      <p className="text-xs text-stone-500">
        {payslip.bank_account_number
          ? `Transfer ke ${payslip.bank_name ?? ""} ${payslip.bank_account_number} a.n. ${payslip.bank_account_name || payslip.employee_name}`
          : "Nomor rekening belum diisi di profil gaji."}
      </p>

      {info.length ? (
        <section className="rounded-xl border border-line p-3 text-xs text-stone-600">
          <h3 className="mb-1 font-semibold text-stone-700">Dasar perhitungan</h3>
          <ul className="space-y-0.5">
            {infoValue("tax_gross") ? <li>Bruto PPh 21: {money(infoValue("tax_gross")?.line_amount)}</li> : null}
            {infoValue("ter") ? (
              <li>
                {infoValue("ter")?.label}: {formatPercent(infoValue("ter")?.line_amount, 2)}
              </li>
            ) : null}
            {infoValue("annual_tax") ? (
              <li>
                Masa terakhir: PPh setahun {money(infoValue("annual_tax")?.line_amount)} (PKP {money(infoValue("annual_pkp")?.line_amount)}, PTKP{" "}
                {money(infoValue("annual_ptkp")?.line_amount)}) − sudah dipotong {money(infoValue("annual_withheld")?.line_amount)}
              </li>
            ) : null}
            {infoValue("bpjs_base") ? <li>Dasar upah BPJS: {money(infoValue("bpjs_base")?.line_amount)}</li> : null}
            <li>Metode PPh 21: {payslip.tax_method_label}</li>
          </ul>
        </section>
      ) : null}

      {editable ? <PayslipForm payslip={payslip} runId={runId} /> : payslip.note ? <p className="text-sm text-stone-600">Catatan: {payslip.note}</p> : null}
    </div>
  );
}

function PayslipForm({ payslip, runId }: { payslip: PayslipData; runId: number }) {
  const form = useForm({
    overtime_days: String(payslip.overtime_days ?? 0),
    overtime_hours: String(payslip.overtime_hours ?? 0),
    overtime_holiday_hours: String(payslip.overtime_holiday_hours ?? 0),
    is_final_period: payslip.is_final_period,
    note: payslip.note ?? "",
    manual_lines: (payslip.manual_lines ?? []) as ManualLine[],
  });
  const action = useAdminAction({ followRedirect: false });
  const v = form.values;

  const setLine = (index: number, patch: Partial<ManualLine>) =>
    form.set(
      "manual_lines",
      v.manual_lines.map((line, i) => (i === index ? { ...line, ...patch } : line)),
    );

  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "PUT", path: `/admin/payroll/${runId}/payslips/${payslip.id}`, body: { ...v, note: v.note || null } },
      { onError: (e) => form.setErrors(e.errors) },
    );
  };

  return (
    <form onSubmit={submit} noValidate className="space-y-4 border-t border-line pt-4">
      <h3 className="text-sm font-semibold text-ink">Ubah slip</h3>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <Field label="Hari lembur" error={form.error("overtime_days")} hint="Jam pertama tiap hari 1,5x">
          <Input type="number" min={0} inputMode="numeric" value={v.overtime_days} onChange={(e) => form.set("overtime_days", e.target.value)} />
        </Field>
        <Field label="Jam lembur hari kerja" error={form.error("overtime_hours")}>
          <Input type="number" min={0} step="0.5" inputMode="decimal" value={v.overtime_hours} onChange={(e) => form.set("overtime_hours", e.target.value)} />
        </Field>
        <Field label="Jam lembur hari libur" error={form.error("overtime_holiday_hours")}>
          <Input type="number" min={0} step="0.5" inputMode="decimal" value={v.overtime_holiday_hours} onChange={(e) => form.set("overtime_holiday_hours", e.target.value)} />
        </Field>
      </div>

      <div className="space-y-2">
        <div className="flex items-center justify-between">
          <p className="text-sm font-medium text-ink">Baris tambahan</p>
          <Button
            type="button"
            size="sm"
            variant="secondary"
            onClick={() => form.set("manual_lines", [...v.manual_lines, { kind: "earning", label: "", amount: "", is_taxable: true }])}
          >
            <Icons.plus /> Tambah baris
          </Button>
        </div>
        {v.manual_lines.length === 0 ? <p className="text-xs text-stone-500">Untuk bonus, THR, insentif, kasbon, atau potongan sekali.</p> : null}
        {v.manual_lines.map((line, index) => (
          <div key={index} className="grid grid-cols-1 gap-2 rounded-lg border border-line p-2 sm:grid-cols-[8rem_1fr_9rem_auto]">
            <Select
              aria-label="Jenis"
              value={line.kind}
              onChange={(e) => setLine(index, { kind: e.target.value as ManualLine["kind"] })}
              options={[
                { value: "earning", label: "Pendapatan" },
                { value: "deduction", label: "Potongan" },
              ]}
            />
            <Field error={form.error(`manual_lines.${index}.label`)}>
              <Input aria-label="Keterangan" placeholder="mis. Bonus target" value={line.label} onChange={(e) => setLine(index, { label: e.target.value })} maxLength={80} />
            </Field>
            <Field error={form.error(`manual_lines.${index}.amount`)}>
              <MoneyInput aria-label="Nominal" value={line.amount} onValueChange={(raw) => setLine(index, { amount: raw })} />
            </Field>
            <div className="flex items-center gap-2">
              {line.kind === "earning" ? (
                <Checkbox label="Kena pajak" checked={line.is_taxable} onChange={(e) => setLine(index, { is_taxable: e.target.checked })} />
              ) : null}
              <Button
                type="button"
                variant="ghost"
                size="icon-sm"
                aria-label="Hapus baris"
                onClick={() =>
                  form.set(
                    "manual_lines",
                    v.manual_lines.filter((_, i) => i !== index),
                  )
                }
              >
                <Icons.trash />
              </Button>
            </div>
          </div>
        ))}
      </div>

      <Checkbox
        label="Masa pajak terakhir"
        description="Untuk Desember atau karyawan yang berhenti bulan ini: PPh 21 dihitung setahun dengan tarif Pasal 17."
        checked={v.is_final_period}
        onChange={(e) => form.set("is_final_period", e.target.checked)}
      />
      <Field label="Catatan di slip" error={form.error("note")}>
        <Textarea value={v.note} onChange={(e) => form.set("note", e.target.value)} rows={2} maxLength={500} />
      </Field>
      <div className="flex justify-end">
        <Button type="submit" variant="primary" loading={action.isPending}>
          Simpan & hitung ulang
        </Button>
      </div>
    </form>
  );
}

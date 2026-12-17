"use client";

import type { FormEvent } from "react";
import { BackLink } from "@/components/attendance/shared";
import type { EmployeeData } from "@/components/attendance/shared";
import { componentValue, type EmployeePayrollData, type Option, type PayrollComponentData } from "@/components/payroll/shared";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { useQueryState } from "@/hooks/use-query-state";

interface PayrollEmployeeEdit {
  employee: EmployeeData;
  profile: EmployeePayrollData | null;
  components: PayrollComponentData[];
  assigned: Record<string, number> | [];
  options: { ptkp: Option[]; bases: Option[]; tax_methods: Option[] };
  defaultTaxMethod: string;
}

export default function PayrollEmployeeEditPage() {
  const { id } = useQueryState();
  const { data, error, refetch, isLoading } = useAdminPage<PayrollEmployeeEdit>(id ? `/admin/payroll-employees/${id}/edit` : null);

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/payroll-employees">Profil Gaji</BackLink>}
        title={data?.employee ? `Gaji ${data.employee.name}` : "Profil gaji"}
        summary="Perubahan berlaku untuk proses gaji draft setelah dihitung ulang. Slip yang sudah disetujui tidak berubah."
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : !data.employee ? (
        <EmptyState title="Karyawan tidak ditemukan" />
      ) : (
        <ProfileForm key={data.employee.id} data={data} />
      )}
    </div>
  );
}

function ProfileForm({ data }: { data: PayrollEmployeeEdit }) {
  const p = data.profile;
  const assigned = (Array.isArray(data.assigned) ? {} : data.assigned) as Record<string, number>;
  const form = useForm({
    pay_basis: p?.pay_basis ?? "monthly",
    base_salary: p?.base_salary !== undefined && p ? String(Number(p.base_salary)) : "",
    daily_wage: p?.daily_wage !== undefined && p ? String(Number(p.daily_wage)) : "",
    ptkp_status: p?.ptkp_status ?? "TK/0",
    tax_number: p?.tax_number ?? "",
    tax_method: p?.tax_method ?? "",
    is_taxable: p?.is_taxable ?? true,
    bpjs_kesehatan: p?.bpjs_kesehatan ?? true,
    bpjs_kes_extra_members: String(p?.bpjs_kes_extra_members ?? 0),
    bpjs_kes_number: p?.bpjs_kes_number ?? "",
    bpjs_ketenagakerjaan: p?.bpjs_ketenagakerjaan ?? true,
    bpjs_pension: p?.bpjs_pension ?? true,
    bpjs_tk_number: p?.bpjs_tk_number ?? "",
    bank_name: p?.bank_name ?? "",
    bank_account_number: p?.bank_account_number ?? "",
    bank_account_name: p?.bank_account_name ?? "",
    is_active: p?.is_active ?? true,
    components: Object.fromEntries(Object.entries(assigned).map(([key, value]) => [key, String(value)])) as Record<string, string>,
  });
  const action = useAdminAction();
  const v = form.values;

  const toggleComponent = (component: PayrollComponentData, on: boolean) => {
    const next = { ...v.components };
    if (on) next[component.id] = String(Number(component.default_amount));
    else delete next[component.id];
    form.set("components", next);
  };

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const { components, ...rest } = v;
    action.mutate(
      {
        method: "PUT",
        path: `/admin/payroll-employees/${data.employee.id}`,
        body: {
          ...rest,
          tax_method: v.tax_method || null,
          base_salary: v.base_salary === "" ? null : v.base_salary,
          daily_wage: v.daily_wage === "" ? null : v.daily_wage,
          components: Object.entries(components).map(([payroll_component_id, amount]) => ({ payroll_component_id: Number(payroll_component_id), amount: amount === "" ? 0 : amount })),
        },
      },
      { onError: (e) => form.setErrors(e.errors) },
    );
  };

  const optional = data.components.filter((c) => !c.applies_to_all);
  const automatic = data.components.filter((c) => c.applies_to_all);

  return (
    <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-5 lg:grid-cols-3">
      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader title="Gaji" />
          <CardBody className="grid grid-cols-1 gap-5 sm:grid-cols-2">
            <Field label="Cara bayar" error={form.error("pay_basis")} required>
              <Select value={v.pay_basis} onChange={(e) => form.set("pay_basis", e.target.value as "monthly" | "daily")} options={data.options.bases} />
            </Field>
            {v.pay_basis === "daily" ? (
              <Field label="Upah per hari" error={form.error("daily_wage")} hint="Dibayar per hari hadir." required>
                <MoneyInput value={v.daily_wage} onValueChange={(raw) => form.set("daily_wage", raw)} />
              </Field>
            ) : (
              <Field label="Gaji pokok sebulan" error={form.error("base_salary")} required>
                <MoneyInput value={v.base_salary} onValueChange={(raw) => form.set("base_salary", raw)} />
              </Field>
            )}
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Komponen gaji" description="Tunjangan dan potongan berulang. Nominal bisa berbeda per karyawan." />
          <CardBody className="space-y-3">
            {data.components.length === 0 ? <p className="text-sm text-stone-500">Belum ada komponen. Tambahkan di tab Komponen Gaji.</p> : null}
            {automatic.length ? (
              <p className="text-xs text-stone-500">
                Otomatis untuk semua karyawan: {automatic.map((c) => `${c.name} (${componentValue(c.calculation, assigned[c.id] ?? c.default_amount)})`).join(", ")}. Centang untuk mengubah nominalnya.
              </p>
            ) : null}
            {[...optional, ...automatic].map((component) => {
              const on = v.components[component.id] !== undefined;
              return (
                <div key={component.id} className="grid grid-cols-1 items-center gap-2 rounded-lg border border-line p-3 sm:grid-cols-[1fr_12rem]">
                  <Checkbox
                    label={component.name}
                    description={`${component.kind_label} · ${component.calculation_label}${component.is_fixed ? " · tunjangan tetap" : ""}`}
                    checked={on}
                    onChange={(e) => toggleComponent(component, e.target.checked)}
                  />
                  {on ? (
                    <Field error={form.error("components")}>
                      {component.calculation === "percent_of_base" ? (
                        <div className="relative">
                          <Input
                            aria-label={`Nilai ${component.name} (persen)`}
                            type="number"
                            min={0}
                            step="0.01"
                            inputMode="decimal"
                            value={v.components[component.id]}
                            onChange={(e) => form.set("components", { ...v.components, [component.id]: e.target.value })}
                            className="pr-8 text-right tabular"
                          />
                          <span aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-stone-400">%</span>
                        </div>
                      ) : (
                        <MoneyInput
                          aria-label={`Nilai ${component.name}`}
                          inputClassName="text-right"
                          value={v.components[component.id]}
                          onValueChange={(raw) => form.set("components", { ...v.components, [component.id]: raw })}
                        />
                      )}
                    </Field>
                  ) : (
                    <span className="text-right text-xs text-stone-400">{component.applies_to_all ? `Bawaan ${componentValue(component.calculation, component.default_amount)}` : "Tidak dipakai"}</span>
                  )}
                </div>
              );
            })}
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Rekening gaji" />
          <CardBody className="grid grid-cols-1 gap-5 sm:grid-cols-3">
            <Field label="Bank" error={form.error("bank_name")}>
              <Input value={v.bank_name} onChange={(e) => form.set("bank_name", e.target.value)} maxLength={60} placeholder="mis. BCA" />
            </Field>
            <Field label="Nomor rekening" error={form.error("bank_account_number")}>
              <Input value={v.bank_account_number} onChange={(e) => form.set("bank_account_number", e.target.value)} inputMode="numeric" maxLength={40} />
            </Field>
            <Field label="Atas nama" error={form.error("bank_account_name")}>
              <Input value={v.bank_account_name} onChange={(e) => form.set("bank_account_name", e.target.value)} maxLength={120} placeholder={data.employee.name} />
            </Field>
          </CardBody>
        </Card>
      </div>

      <div className="space-y-5">
        <Card>
          <CardHeader title="Pajak (PPh 21)" />
          <CardBody className="space-y-4">
            <Checkbox label="Dipotong PPh 21" checked={v.is_taxable} onChange={(e) => form.set("is_taxable", e.target.checked)} />
            <Field label="Status PTKP" error={form.error("ptkp_status")} required>
              <Select value={v.ptkp_status} onChange={(e) => form.set("ptkp_status", e.target.value)} options={data.options.ptkp} />
            </Field>
            <Field label="NPWP / NIK" error={form.error("tax_number")}>
              <Input value={v.tax_number} onChange={(e) => form.set("tax_number", e.target.value)} inputMode="numeric" maxLength={30} />
            </Field>
            <Field label="Metode PPh 21" error={form.error("tax_method")} hint={`Kosong = ikut pengaturan (${data.defaultTaxMethod}).`}>
              <Select value={v.tax_method} onChange={(e) => form.set("tax_method", e.target.value)} placeholder="Ikut pengaturan" options={data.options.tax_methods} />
            </Field>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="BPJS" />
          <CardBody className="space-y-4">
            <Checkbox label="Ikut BPJS Kesehatan" checked={v.bpjs_kesehatan} onChange={(e) => form.set("bpjs_kesehatan", e.target.checked)} />
            {v.bpjs_kesehatan ? (
              <>
                <Field label="No. BPJS Kesehatan" error={form.error("bpjs_kes_number")}>
                  <Input value={v.bpjs_kes_number} onChange={(e) => form.set("bpjs_kes_number", e.target.value)} maxLength={30} />
                </Field>
                <Field label="Anggota keluarga tambahan" hint="Anak ke-4 dst. atau orang tua; dipotong 1% per orang." error={form.error("bpjs_kes_extra_members")}>
                  <Input type="number" inputMode="numeric" min={0} max={10} value={v.bpjs_kes_extra_members} onChange={(e) => form.set("bpjs_kes_extra_members", e.target.value)} />
                </Field>
              </>
            ) : null}
            <Checkbox label="Ikut BPJS Ketenagakerjaan" checked={v.bpjs_ketenagakerjaan} onChange={(e) => form.set("bpjs_ketenagakerjaan", e.target.checked)} />
            {v.bpjs_ketenagakerjaan ? (
              <>
                <Checkbox
                  label="Ikut Jaminan Pensiun (JP)"
                  description="Matikan untuk karyawan yang sudah melewati usia pensiun."
                  checked={v.bpjs_pension}
                  onChange={(e) => form.set("bpjs_pension", e.target.checked)}
                />
                <Field label="No. BPJS Ketenagakerjaan" error={form.error("bpjs_tk_number")}>
                  <Input value={v.bpjs_tk_number} onChange={(e) => form.set("bpjs_tk_number", e.target.value)} maxLength={30} />
                </Field>
              </>
            ) : null}
          </CardBody>
        </Card>

        <Card>
          <CardBody className="space-y-4">
            <Checkbox label="Ikut proses gaji" description="Matikan untuk karyawan yang sementara tidak digaji lewat Paketpas." checked={v.is_active} onChange={(e) => form.set("is_active", e.target.checked)} />
            <Button type="submit" variant="primary" className="w-full" loading={action.isPending}>
              Simpan profil gaji
            </Button>
          </CardBody>
        </Card>
      </div>
    </form>
  );
}

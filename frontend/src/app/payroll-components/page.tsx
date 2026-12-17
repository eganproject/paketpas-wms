"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { componentValue, type Option, type PayrollComponentData } from "@/components/payroll/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatRupiah } from "@/lib/format";

interface ComponentsIndex {
  components: PayrollComponentData[];
  kinds: Option[];
  calculations: Option[];
  settings: Record<string, string | number | boolean>;
  labels: { tax_methods: Record<string, string>; absence: Record<string, string>; late: Record<string, string>; bpjs_bases: Record<string, string> };
}

const pct = (v: unknown) => `${Number(v).toLocaleString("id-ID", { maximumFractionDigits: 2 })}%`;
const onOff = (v: unknown) => (v ? "Aktif" : "Mati");

export default function PayrollComponentsPage() {
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, error, refetch } = useAdminPage<ComponentsIndex>("/admin/payroll-components");
  const [editing, setEditing] = useState<PayrollComponentData | "new" | null>(null);
  const remove = useAdminAction({ followRedirect: false });

  const destroy = async (c: PayrollComponentData) => {
    const ok = await confirm({
      title: `Hapus komponen ${c.name}?`,
      description: "Komponen dilepas dari semua karyawan. Slip yang sudah disetujui tidak berubah. Untuk menyimpan riwayat, nonaktifkan saja.",
      confirmLabel: "Hapus",
      danger: true,
    });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/payroll-components/${c.id}` });
  };

  const columns: Column<PayrollComponentData>[] = [
    {
      key: "name",
      header: "Komponen",
      primary: true,
      cell: (c) => (
        <div>
          <p className="font-medium text-ink">{c.name}</p>
          <p className="font-mono text-[11px] text-stone-400">{c.code}</p>
        </div>
      ),
    },
    { key: "kind", header: "Jenis", cell: (c) => <Badge tone={c.kind === "earning" ? "success" : "danger"}>{c.kind === "earning" ? "Tunjangan" : "Potongan"}</Badge> },
    { key: "calc", header: "Cara hitung", hideOnMobile: true, cell: (c) => c.calculation_label },
    { key: "amount", header: "Nilai bawaan", align: "right", cell: (c) => <span className="tabular">{componentValue(c.calculation, c.default_amount)}</span> },
    {
      key: "flags",
      header: "Sifat",
      hideOnMobile: true,
      cell: (c) => (
        <div className="flex flex-wrap gap-1">
          {c.applies_to_all ? <Badge tone="info">Semua karyawan</Badge> : <Badge>{c.assignments_count ?? 0} karyawan</Badge>}
          {c.is_fixed ? <Badge tone="purple">Tetap</Badge> : null}
          {c.kind === "earning" ? <Badge>{c.is_taxable ? "Kena pajak" : "Tidak kena pajak"}</Badge> : null}
          {!c.is_active ? <Badge tone="danger">Nonaktif</Badge> : null}
        </div>
      ),
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (c) =>
        can("payroll.settings") ? (
          <div className="flex justify-end gap-1">
            <Button variant="ghost" size="icon-sm" aria-label={`Ubah ${c.name}`} onClick={() => setEditing(c)}>
              <Icons.pencil />
            </Button>
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${c.name}`} onClick={() => destroy(c)}>
              <Icons.trash />
            </Button>
          </div>
        ) : null,
    },
  ];

  const s = data?.settings;

  return (
    <div className="space-y-5">
      <PageHeader
        title="Komponen Gaji"
        summary="Tunjangan dan potongan berulang, mis. tunjangan jabatan, uang makan per hari hadir, transport, atau potongan koperasi."
        actions={
          <Can ability="payroll.settings">
            <Button onClick={() => setEditing("new")}>
              <Icons.plus /> Tambah Komponen
            </Button>
          </Can>
        }
      />

      <Card className="overflow-hidden">
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={data?.components ?? []}
            columns={columns}
            rowKey={(c) => c.id}
            loading={isLoading}
            caption="Komponen gaji"
            empty={<EmptyState icon={Icons.clipboard} title="Belum ada komponen" description="Gaji tetap bisa dihitung hanya dari gaji pokok, BPJS, dan PPh 21." />}
          />
        )}
      </Card>

      {s && data ? (
        <Card>
          <CardHeader
            title="Pengaturan BPJS, PPh 21, kehadiran, dan lembur"
            description="Semua tarif bisa diubah. Matikan BPJS atau PPh 21 bila perusahaan belum memakainya."
            action={
              can("payroll.settings") ? (
                <Button asChild size="sm" variant="secondary">
                  <Link href="/settings">
                    <Icons.settings /> Ubah pengaturan
                  </Link>
                </Button>
              ) : null
            }
          />
          <CardBody className="grid grid-cols-1 gap-6 md:grid-cols-2">
            <DescriptionList
              items={[
                { label: "BPJS Kesehatan", value: s.bpjs_kesehatan ? `${pct(s.bpjs_kes_company_rate)} perusahaan + ${pct(s.bpjs_kes_employee_rate)} karyawan, batas ${formatRupiah(s.bpjs_kes_wage_cap)}` : "Mati" },
                { label: "JHT", value: s.bpjs_ketenagakerjaan && s.jht ? `${pct(s.jht_company_rate)} + ${pct(s.jht_employee_rate)}` : "Mati" },
                { label: "JKK / JKM", value: s.bpjs_ketenagakerjaan ? `${s.jkk ? pct(s.jkk_rate) : "mati"} / ${s.jkm ? pct(s.jkm_rate) : "mati"}` : "Mati" },
                { label: "JP", value: s.bpjs_ketenagakerjaan && s.jp ? `${pct(s.jp_company_rate)} + ${pct(s.jp_employee_rate)}, batas ${formatRupiah(s.jp_wage_cap)}` : "Mati" },
                { label: "Dasar upah BPJS", value: data.labels.bpjs_bases[String(s.bpjs_wage_basis)] },
              ]}
            />
            <DescriptionList
              items={[
                { label: "PPh 21", value: s.pph21 ? data.labels.tax_methods[String(s.pph21_method)] : "Tidak dipotong" },
                { label: "PPh 21 DTP", value: onOff(s.pph21_dtp) },
                { label: "PTKP", value: `${formatRupiah(s.ptkp_base)} + ${formatRupiah(s.ptkp_married)} kawin + ${formatRupiah(s.ptkp_dependent)}/tanggungan` },
                { label: "Tidak hadir", value: data.labels.absence[String(s.absence_deduction)] },
                { label: "Telat", value: data.labels.late[String(s.late_deduction)] },
                { label: "Lembur", value: s.overtime ? `1/${s.overtime_divisor} upah sebulan, ${s.overtime_first_hour_rate}x lalu ${s.overtime_next_hour_rate}x` : "Mati" },
              ]}
            />
          </CardBody>
        </Card>
      ) : null}

      {data && editing ? (
        <ComponentModal key={editing === "new" ? "new" : editing.id} component={editing === "new" ? null : editing} data={data} onClose={() => setEditing(null)} />
      ) : null}
    </div>
  );
}

function ComponentModal({ component, data, onClose }: { component: PayrollComponentData | null; data: ComponentsIndex; onClose: () => void }) {
  const form = useForm({
    name: component?.name ?? "",
    code: component?.code ?? "",
    kind: component?.kind ?? "earning",
    calculation: component?.calculation ?? "fixed",
    default_amount: component ? String(Number(component.default_amount)) : "",
    is_fixed: component?.is_fixed ?? false,
    is_taxable: component?.is_taxable ?? true,
    applies_to_all: component?.applies_to_all ?? false,
    is_active: component?.is_active ?? true,
    sort: String(component?.sort ?? 0),
  });
  const action = useAdminAction({ followRedirect: false });
  const v = form.values;
  const earning = v.kind === "earning";

  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: component ? "PUT" : "POST", path: component ? `/admin/payroll-components/${component.id}` : "/admin/payroll-components", body: v },
      { onError: (e) => form.setErrors(e.errors), onSuccess: (r) => (r.flash?.error ? null : onClose()) },
    );
  };

  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title={component ? `Ubah ${component.name}` : "Tambah komponen gaji"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Batal
          </Button>
          <Button variant="primary" type="submit" form="payroll-component" loading={action.isPending}>
            Simpan
          </Button>
        </>
      }
    >
      <form id="payroll-component" onSubmit={submit} noValidate className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field label="Nama" error={form.error("name")} required className="sm:col-span-2">
          <Input value={v.name} onChange={(e) => form.set("name", e.target.value)} maxLength={80} autoFocus />
        </Field>
        <Field label="Jenis" error={form.error("kind")} required>
          <Select value={v.kind} onChange={(e) => form.set("kind", e.target.value as "earning" | "deduction")} options={data.kinds} />
        </Field>
        <Field label="Cara hitung" error={form.error("calculation")} required>
          <Select value={v.calculation} onChange={(e) => form.set("calculation", e.target.value as PayrollComponentData["calculation"])} options={data.calculations} />
        </Field>
        <Field label={v.calculation === "percent_of_base" ? "Persen dari gaji pokok" : v.calculation === "per_present_day" ? "Nominal per hari hadir" : "Nominal per bulan"} error={form.error("default_amount")} required hint="Bisa diubah per karyawan.">
          {v.calculation === "percent_of_base" ? (
            <Input type="number" min={0} max={100} step="0.01" inputMode="decimal" value={v.default_amount} onChange={(e) => form.set("default_amount", e.target.value)} />
          ) : (
            <MoneyInput value={v.default_amount} onValueChange={(raw) => form.set("default_amount", raw)} />
          )}
        </Field>
        <Field label="Kode" error={form.error("code")} hint="Kosongkan untuk dibuat dari nama.">
          <Input value={v.code} onChange={(e) => form.set("code", e.target.value)} maxLength={30} className="font-mono" />
        </Field>
        <div className="space-y-3 sm:col-span-2">
          <Checkbox label="Berlaku untuk semua karyawan" description="Tanpa perlu dipasang satu per satu di profil gaji." checked={v.applies_to_all} onChange={(e) => form.set("applies_to_all", e.target.checked)} />
          {earning ? (
            <>
              <Checkbox label="Kena PPh 21" checked={v.is_taxable} onChange={(e) => form.set("is_taxable", e.target.checked)} />
              {v.calculation !== "per_present_day" ? (
                <Checkbox
                  label="Tunjangan tetap"
                  description="Ikut dasar upah BPJS dan upah lembur (bukan yang dibayar per kehadiran)."
                  checked={v.is_fixed}
                  onChange={(e) => form.set("is_fixed", e.target.checked)}
                />
              ) : null}
            </>
          ) : null}
          <Checkbox label="Aktif" checked={v.is_active} onChange={(e) => form.set("is_active", e.target.checked)} />
        </div>
      </form>
    </Modal>
  );
}

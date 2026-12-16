"use client";

import Link from "next/link";
import { useState, type FormEvent } from "react";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { RUN_TONES, money, type PayrollRunData } from "@/components/payroll/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Alert, EmptyState, ErrorState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { FilterChips, Toolbar } from "@/components/ui/filters";
import { Checkbox, DateInput, MonthInput, Select, Textarea } from "@/components/ui/input";
import { Modal } from "@/components/ui/dialog";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate } from "@/lib/format";
import type { Paginated } from "@/lib/types";

export interface PayrollConfigSummary {
  bpjs_kesehatan: boolean;
  bpjs_ketenagakerjaan: boolean;
  programs: string[];
  pph21: boolean;
  pph21_method: string;
  pph21_dtp: boolean;
  absence_deduction: string | null;
  late_deduction: string | null;
  use_cutoff: boolean;
  cutoff_day: number;
  overtime: boolean;
}

interface PayrollIndex {
  runs: Paginated<PayrollRunData>;
  years: string[];
  suggestedPeriod: string;
  suggestedRange: { start: string; end: string };
  setup: { employees_with_profile: number; employees_without_profile: number };
  config: PayrollConfigSummary;
}

export default function PayrollPage() {
  const router = useRouter();
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<PayrollIndex>("/admin/payroll", query);
  const [creating, setCreating] = useState(false);
  const runs = data?.runs.data ?? [];

  const columns: Column<PayrollRunData>[] = [
    {
      key: "period",
      header: "Periode",
      sortKey: "period",
      primary: true,
      cell: (r) => (
        <div className="min-w-0">
          <p className="font-medium text-ink">{r.period_label}</p>
          <p className="text-[11px] text-stone-400">
            <span className="font-mono">{r.code}</span> · absensi {formatDate(r.period_start)} – {formatDate(r.period_end)}
          </p>
        </div>
      ),
    },
    { key: "employees", header: "Karyawan", sortKey: "employees", align: "right", cell: (r) => <span className="tabular">{r.employees_count}</span> },
    { key: "earnings", header: "Total pendapatan", align: "right", hideOnMobile: true, cell: (r) => <span className="tabular">{money(r.total_earnings)}</span> },
    { key: "pph21", header: "PPh 21", align: "right", hideOnMobile: true, cell: (r) => <span className="tabular">{money(r.total_pph21)}</span> },
    { key: "net", header: "Gaji bersih", sortKey: "net", align: "right", cell: (r) => <span className="tabular font-medium">{money(r.total_net_pay)}</span> },
    {
      key: "status",
      header: "Status",
      sortKey: "status",
      cell: (r) => (
        <div>
          <Badge tone={RUN_TONES[r.status] ?? "neutral"}>{r.status_label}</Badge>
          {r.pay_date ? <p className="mt-0.5 text-[11px] text-stone-400">Dibayar {formatDate(r.pay_date)}</p> : null}
        </div>
      ),
    },
  ];

  const config = data?.config;

  return (
    <div className="space-y-5">
      <PageHeader
        title="Proses Gaji"
        summary="Hitung gaji bulanan dari absensi, komponen gaji, BPJS, dan PPh 21. Setujui, unduh slip, lalu tandai dibayar."
        actions={
          <Can ability="payroll.manage">
            <Button onClick={() => setCreating(true)}>
              <Icons.plus /> Proses Gaji Baru
            </Button>
          </Can>
        }
      />

      {data && data.setup.employees_without_profile > 0 ? (
        <Alert
          tone="warning"
          title={`${data.setup.employees_without_profile} karyawan aktif belum punya profil gaji`}
          action={
            <Button asChild size="sm" variant="secondary">
              <Link href="/payroll-employees?profile=missing">Lengkapi</Link>
            </Button>
          }
        >
          Karyawan tanpa profil gaji tidak ikut dihitung.
        </Alert>
      ) : null}

      {config ? (
        <Card>
          <CardHeader
            title="Aturan yang dipakai"
            description="Diatur sendiri per perusahaan. Perubahan berlaku saat proses gaji draft dihitung ulang."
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
          <CardBody className="flex flex-wrap gap-2">
            <Badge tone={config.bpjs_kesehatan ? "success" : "neutral"}>BPJS Kesehatan {config.bpjs_kesehatan ? "aktif" : "mati"}</Badge>
            <Badge tone={config.bpjs_ketenagakerjaan ? "success" : "neutral"}>
              BPJS Ketenagakerjaan {config.bpjs_ketenagakerjaan ? (config.programs.length ? config.programs.join(", ") : "tanpa program") : "mati"}
            </Badge>
            <Badge tone={config.pph21 ? "success" : "neutral"}>PPh 21 {config.pph21 ? config.pph21_method : "tidak dipotong"}</Badge>
            {config.pph21 && config.pph21_dtp ? <Badge tone="info">PPh 21 DTP aktif</Badge> : null}
            <Badge>Tidak hadir: {config.absence_deduction}</Badge>
            <Badge>Telat: {config.late_deduction}</Badge>
            <Badge>{config.use_cutoff ? `Tutup buku tanggal ${config.cutoff_day}` : "Periode 1 – akhir bulan"}</Badge>
            <Badge>{config.overtime ? "Lembur dihitung" : "Tanpa lembur"}</Badge>
          </CardBody>
        </Card>
      ) : null}

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <Toolbar>
            <FilterChips
              label="Status"
              value={get("status")}
              onChange={(status) => update({ status })}
              chips={[
                { value: "", label: "Semua" },
                { value: "draft", label: "Draft" },
                { value: "approved", label: "Disetujui" },
                { value: "paid", label: "Dibayar" },
              ]}
            />
            {data?.years.length ? (
              <Select
                aria-label="Tahun"
                value={get("year")}
                onChange={(e) => update({ year: e.target.value })}
                placeholder="Semua tahun"
                options={data.years.map((y) => ({ value: y, label: y }))}
                className="sm:w-40"
              />
            ) : null}
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={runs}
            columns={columns}
            rowKey={(r) => r.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(r) => router.push(`/payroll/detail?id=${r.id}`)}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar proses gaji"
            empty={
              <EmptyState
                icon={Icons.wallet}
                title="Belum ada proses gaji"
                description="Lengkapi profil gaji karyawan, lalu buat proses gaji untuk satu bulan."
                action={
                  can("payroll.manage") ? (
                    <Button onClick={() => setCreating(true)}>
                      <Icons.plus /> Proses Gaji Baru
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={data?.runs.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="proses gaji" />
      </Card>

      {data ? <CreateRunModal open={creating} onOpenChange={setCreating} data={data} /> : null}
    </div>
  );
}

function CreateRunModal({ open, onOpenChange, data }: { open: boolean; onOpenChange: (open: boolean) => void; data: PayrollIndex }) {
  const form = useForm({ period: data.suggestedPeriod, notes: "", with_thr: false, thr_date: "" });
  const action = useAdminAction();

  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "POST", path: "/admin/payroll", body: { period: form.values.period, notes: form.values.notes || null, thr_date: form.values.with_thr ? form.values.thr_date || null : null } },
      { onError: (e) => form.setErrors(e.errors), onSuccess: () => onOpenChange(false) },
    );
  };

  return (
    <Modal
      open={open}
      onOpenChange={onOpenChange}
      title="Proses gaji baru"
      description={`Slip dibuat untuk ${data.setup.employees_with_profile} karyawan aktif yang punya profil gaji, dari absensi periode itu.`}
      footer={
        <>
          <Button variant="secondary" onClick={() => onOpenChange(false)}>
            Batal
          </Button>
          <Button type="submit" form="payroll-create" loading={action.isPending}>
            Buat & hitung
          </Button>
        </>
      }
    >
      <form id="payroll-create" onSubmit={submit} className="space-y-4" noValidate>
        <Field label="Bulan gaji" error={form.error("period")} required>
          <MonthInput value={form.values.period} onChange={(e) => form.set("period", e.target.value)} />
        </Field>
        <Checkbox
          checked={form.values.with_thr}
          onChange={(e) => form.set("with_thr", e.target.checked)}
          label="Sertakan THR"
          description="THR keagamaan (PP 36/2021): masa kerja ≥ 12 bulan dapat 1 bulan upah, di bawahnya proporsional. Dasar upah diatur di Pengaturan Modul › Penggajian."
        />
        {form.values.with_thr ? (
          <Field label="Tanggal hari raya" hint="Masa kerja dihitung sampai tanggal ini." error={form.error("thr_date")} required>
            <DateInput value={form.values.thr_date} onChange={(e) => form.set("thr_date", e.target.value)} />
          </Field>
        ) : null}
        <Field label="Catatan" error={form.error("notes")}>
          <Textarea value={form.values.notes} onChange={(e) => form.set("notes", e.target.value)} maxLength={500} rows={2} />
        </Field>
      </form>
    </Modal>
  );
}

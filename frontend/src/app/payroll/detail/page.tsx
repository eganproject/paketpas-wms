"use client";

import { useState, type FormEvent } from "react";
import { BackLink } from "@/components/attendance/shared";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { PayslipPanel } from "@/components/payroll/payslip-panel";
import { RUN_TONES, money, type PayrollRunData, type PayslipData } from "@/components/payroll/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { DropdownMenu } from "@/components/ui/dropdown";
import { Alert, EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { DateInput } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatDateTime, todayIso } from "@/lib/format";

interface JournalLine {
  account: string;
  debit: number;
  credit: number;
  memo: string;
}

interface PayrollShow {
  run: PayrollRunData;
  payslips: PayslipData[];
  summary: { employer_bpjs?: number; employee_bpjs?: number; pph21_dtp?: number; missing_bank: number };
  journal: { available: boolean; accrual: JournalLine[] };
  periodOpen: boolean;
}

const ACCOUNT_LABELS: Record<string, string> = {
  salary_expense: "Beban Gaji & Tunjangan",
  bpjs_expense: "Beban BPJS Perusahaan",
  bpjs_payable: "Utang BPJS",
  pph21_payable: "Utang PPh 21",
  payroll_deductions_payable: "Utang Potongan Gaji Lain",
  salaries_payable: "Utang Gaji",
  cash: "Kas & Bank",
};

export default function PayrollRunPage() {
  const { id, query, get, update, open } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, error, refetch } = useAdminPage<PayrollShow>(id ? `/admin/payroll/${id}` : null, { search: get("search") || undefined, sort: query.sort as string | undefined, dir: query.dir as string | undefined });
  const action = useAdminAction({ followRedirect: false });
  const remove = useAdminAction();
  const [paying, setPaying] = useState(false);

  if (error) {
    return (
      <Card>
        <ErrorState error={error} onRetry={() => refetch()} />
      </Card>
    );
  }
  if (isLoading || !data) return <PageSkeleton />;

  const { run, payslips, summary } = data;
  const draft = run.status === "draft";
  const base = `/admin/payroll/${run.id}`;
  const post = (path: string, success?: () => void) => action.mutate({ method: "POST", path: `${base}/${path}` }, { onSuccess: success });
  const setOpen = (value: number | null) => update({ buka: value }, { resetPage: false, replace: false });
  const openSlip = payslips.find((p) => String(p.id) === open) ?? null;

  const approve = async () => {
    const ok = await confirm({
      title: `Setujui gaji ${run.period_label}?`,
      description: "Gaji dihitung sekali lagi dari data terbaru, lalu dikunci. Slip bisa diunduh dan dibagikan. Selama belum dibayar, proses ini masih bisa dibuka kembali.",
      confirmLabel: "Setujui",
    });
    if (ok) post("approve");
  };

  const reopen = async () => {
    const ok = await confirm({
      title: "Buka kembali sebagai draft?",
      description: "Slip bisa diubah dan dihitung ulang lagi. Jurnal gaji (bila modul Akuntansi aktif) dibatalkan.",
      confirmLabel: "Buka kembali",
    });
    if (ok) post("reopen");
  };

  const destroy = async () => {
    const ok = await confirm({ title: "Hapus proses gaji ini?", description: "Semua slip draft di dalamnya ikut terhapus.", confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: base });
  };

  const columns: Column<PayslipData>[] = [
    {
      key: "name",
      header: "Karyawan",
      sortKey: "name",
      primary: true,
      cell: (p) => (
        <div className="min-w-0">
          <p className="truncate font-medium text-ink">{p.employee_name}</p>
          <p className="text-[11px] text-stone-400">
            <span className="font-mono">{p.employee_code}</span> · {p.position || "—"} · {p.ptkp_status}
          </p>
        </div>
      ),
    },
    {
      key: "present",
      header: "Kehadiran",
      sortKey: "present",
      cell: (p) => (
        <span className="text-stone-700">
          {p.present_days}/{p.period_workdays} hari
          {p.absent_days ? <span className="text-red-600"> · {p.absent_days} absen</span> : null}
          {p.late_count ? <span className="text-amber-700"> · telat {p.late_count}x</span> : null}
        </span>
      ),
    },
    { key: "earnings", header: "Pendapatan", sortKey: "earnings", align: "right", hideOnMobile: true, cell: (p) => <span className="tabular">{money(p.total_earnings)}</span> },
    { key: "deductions", header: "Potongan", sortKey: "deductions", align: "right", hideOnMobile: true, cell: (p) => <span className="tabular">{money(p.total_deductions)}</span> },
    { key: "pph21", header: "PPh 21", sortKey: "pph21", align: "right", hideOnMobile: true, cell: (p) => <span className="tabular">{money(p.pph21_amount)}</span> },
    { key: "net", header: "Gaji bersih", sortKey: "net", align: "right", cell: (p) => <span className="tabular font-semibold">{money(p.net_pay)}</span> },
  ];

  const downloads = [
    { label: "Slip gaji semua karyawan (PDF)", href: `${base}/slips/pdf` },
    { label: "Rekap gaji (Excel)", href: `${base}/export` },
    { label: "Daftar transfer bank (Excel)", href: `${base}/bank/export` },
    { label: "Rekap iuran BPJS (Excel)", href: `${base}/bpjs/export` },
    { label: "Rekap PPh 21 (Excel)", href: `${base}/tax/export` },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/payroll">Proses Gaji</BackLink>}
        title={`Gaji ${run.period_label}`}
        summary={
          <span className="inline-flex flex-wrap items-center gap-2">
            <Badge tone={RUN_TONES[run.status] ?? "neutral"}>{run.status_label}</Badge>
            <span className="font-mono">{run.code}</span>
            <span>
              · absensi {formatDate(run.period_start)} – {formatDate(run.period_end)}
            </span>
          </span>
        }
        actions={
          <div className="flex flex-wrap gap-2">
            <Can ability="fields.salary">
              <DropdownMenu
                trigger={
                  <Button variant="secondary">
                    <Icons.download /> Unduh
                  </Button>
                }
                items={downloads.map((d) => ({ label: d.label, href: buildUrl(d.href) }))}
              />
            </Can>
            {draft ? (
              <>
                <Can ability="payroll.manage">
                  <Button variant="secondary" onClick={() => post("recalculate")} loading={action.isPending}>
                    <Icons.refresh /> Hitung ulang
                  </Button>
                </Can>
                <Can ability="payroll.approve">
                  <Button variant="primary" onClick={approve} loading={action.isPending}>
                    <Icons.circleCheck /> Setujui
                  </Button>
                </Can>
              </>
            ) : null}
            {run.status === "approved" ? (
              <Can ability="payroll.approve">
                <Button variant="secondary" onClick={reopen}>
                  Buka kembali
                </Button>
                <Button variant="primary" onClick={() => setPaying(true)}>
                  <Icons.wallet /> Tandai dibayar
                </Button>
              </Can>
            ) : null}
          </div>
        }
      />

      {draft && data.periodOpen ? (
        <Alert tone="info" title="Periode absensi belum selesai">
          Hari yang belum lewat belum dihitung. Hitung ulang setelah periode berakhir sebelum menyetujui.
        </Alert>
      ) : null}
      {summary.missing_bank > 0 ? (
        <Alert tone="warning">{summary.missing_bank} karyawan belum punya nomor rekening di profil gaji.</Alert>
      ) : null}

      <StatGrid>
        <StatCard label="Karyawan" value={run.employees_count} />
        <StatCard label="Total pendapatan" value={money(run.total_earnings)} />
        <StatCard label="PPh 21" value={money(run.total_pph21)} hint={summary.pph21_dtp ? `DTP ${money(summary.pph21_dtp)}` : undefined} />
        <StatCard label="Gaji bersih ditransfer" value={money(run.total_net_pay)} tone="brand" />
      </StatGrid>

      <Card className="overflow-hidden">
        <div className="border-b border-line p-3 sm:p-4">
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search }, { resetPage: false })} placeholder="Cari nama atau kode karyawan..." className="min-w-0 flex-1" />
          </Toolbar>
        </div>
        <DataTable
          rows={payslips}
          columns={columns}
          rowKey={(p) => p.id}
          onRowClick={(p) => setOpen(p.id)}
          activeKey={open ? Number(open) : null}
          sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
          onSortChange={(s) => update({ sort: s.key, dir: s.direction }, { resetPage: false })}
          caption="Slip gaji"
          empty={<EmptyState icon={Icons.users} title="Belum ada slip" description="Lengkapi profil gaji karyawan, lalu hitung ulang." />}
        />
      </Card>

      <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
        <Card>
          <CardHeader title="Beban perusahaan" description="Dibayar perusahaan di luar gaji bersih." />
          <CardBody>
            <DescriptionList
              items={[
                { label: "Iuran BPJS perusahaan", value: money(summary.employer_bpjs) },
                { label: "Iuran BPJS karyawan (dipotong)", value: money(summary.employee_bpjs) },
                { label: "Total beban perusahaan di luar gaji", value: money(run.total_employer_contributions) },
              ]}
            />
          </CardBody>
        </Card>
        <Card>
          <CardHeader title="Riwayat" />
          <CardBody>
            <DescriptionList
              items={[
                { label: "Dibuat", value: run.creator?.name ?? "—" },
                { label: "Disetujui", value: run.approved_at ? `${run.approver?.name ?? "—"} · ${formatDateTime(run.approved_at)}` : "Belum" },
                { label: "Dibayar", value: run.paid_at ? `${formatDate(run.pay_date)} · ${run.payer?.name ?? "—"}` : "Belum" },
                { label: "Catatan", value: run.notes || "—" },
              ]}
            />
          </CardBody>
        </Card>
      </div>

      {data.journal.accrual.length ? (
        <Card>
          <CardHeader
            title="Jurnal gaji"
            description={
              data.journal.available
                ? "Dibukukan otomatis ke modul Akuntansi saat disetujui, dan Utang Gaji dilunasi saat ditandai dibayar."
                : "Pratinjau. Akan dibukukan otomatis bila modul Akuntansi aktif."
            }
          />
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="text-left text-xs text-stone-500">
                <tr>
                  <th className="px-4 py-2 font-medium">Akun</th>
                  <th className="px-4 py-2 text-right font-medium">Debit</th>
                  <th className="px-4 py-2 text-right font-medium">Kredit</th>
                </tr>
              </thead>
              <tbody>
                {data.journal.accrual.map((line) => (
                  <tr key={line.account} className="border-t border-line">
                    <td className="px-4 py-2">{ACCOUNT_LABELS[line.account] ?? line.account}</td>
                    <td className="px-4 py-2 text-right tabular">{line.debit ? money(line.debit) : ""}</td>
                    <td className="px-4 py-2 text-right tabular">{line.credit ? money(line.credit) : ""}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      ) : null}

      {draft ? (
        <Can ability="payroll.manage">
          <div className="flex justify-end">
            <Button variant="danger-outline" onClick={destroy} loading={remove.isPending}>
              <Icons.trash /> Hapus proses gaji
            </Button>
          </div>
        </Can>
      ) : null}

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? setOpen(null) : undefined)}
        title={openSlip?.employee_name ?? "Slip gaji"}
        breadcrumb={
          <>
            Gaji {run.period_label} <span className="text-stone-300">/</span> <span className="text-ink">{openSlip?.employee_code ?? `#${open}`}</span>
          </>
        }
        footer={
          openSlip ? (
            <div className="flex justify-end">
              <Button asChild variant="secondary">
                <a href={buildUrl(`${base}/payslips/${openSlip.id}/pdf`)} target="_blank" rel="noreferrer">
                  <Icons.download /> Slip PDF
                </a>
              </Button>
            </div>
          ) : null
        }
      >
        {openSlip ? (
          <PayslipPanel key={openSlip.id} payslip={openSlip} runId={run.id} editable={draft && can("payroll.manage")} />
        ) : (
          <EmptyState icon={Icons.users} title="Slip tidak ada di daftar ini" description="Tutup panel lalu pilih karyawan dari daftar." />
        )}
      </Sheet>

      <PayModal open={paying} onOpenChange={setPaying} runId={run.id} />
    </div>
  );
}

function PayModal({ open, onOpenChange, runId }: { open: boolean; onOpenChange: (open: boolean) => void; runId: number }) {
  const form = useForm({ pay_date: todayIso() });
  const action = useAdminAction({ followRedirect: false });

  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "POST", path: `/admin/payroll/${runId}/pay`, body: form.values },
      { onError: (e) => form.setErrors(e.errors), onSuccess: (r) => (r.flash?.error ? null : onOpenChange(false)) },
    );
  };

  return (
    <Modal
      open={open}
      onOpenChange={onOpenChange}
      title="Tandai gaji sudah dibayar"
      description="Pastikan transfer ke semua karyawan sudah selesai. Gaji yang sudah dibayar tidak bisa dibuka kembali."
      footer={
        <>
          <Button variant="secondary" onClick={() => onOpenChange(false)}>
            Batal
          </Button>
          <Button variant="primary" type="submit" form="payroll-pay" loading={action.isPending}>
            Tandai dibayar
          </Button>
        </>
      }
    >
      <form id="payroll-pay" onSubmit={submit} noValidate>
        <Field label="Tanggal transfer" error={form.error("pay_date")} required>
          <DateInput value={form.values.pay_date} onChange={(e) => form.set("pay_date", e.target.value)} />
        </Field>
      </form>
    </Modal>
  );
}

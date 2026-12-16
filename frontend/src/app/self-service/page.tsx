"use client";

import { useState } from "react";
import { Icons } from "@/components/icons";
import { RequestFormModal, type LeaveTypeOption, type ReimbursementTypeOption, type ShiftOption } from "@/components/hr/request-form";
import { REQUEST_TYPES, RequestSheet, STATUS_OPTIONS, requestColumns, type HrRequest, type RequestType } from "@/components/hr/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { formatMonth } from "@/components/ui/date-picker";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Tabs } from "@/components/ui/tabs";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber, formatRupiah } from "@/lib/format";
import type { PaginationMeta } from "@/lib/types";
import { cn } from "@/lib/utils";

interface SelfServiceData {
  employee: { id: number; code: string; name: string; position: string | null; supervisor: string | null; joined_at: string | null } | null;
  approvals: HrRequest[];
  features: { claims: boolean; payslips: boolean; correction_max_days: number; overtime_max_hours: number };
  today: { status: string; label: string; variant: string; check_in: string | null; check_out: string | null; shift: string | null; late_minutes: number; note: string | null } | null;
  schedule: Array<{ date: string; label: string; shift: string | null }>;
  balances: Array<{ type: { id: number; name: string }; remaining: number; used: number; pending: number; entitled: number }>;
  requests: { data: HrRequest[]; meta: PaginationMeta | null };
  leaveTypes: LeaveTypeOption[];
  shifts: ShiftOption[];
  reimbursementTypes: ReimbursementTypeOption[];
  payslips: Array<{ id: number; period: string; status: string; take_home: number; pdf_url: string }>;
}

const TONES: Record<string, string> = {
  success: "bg-emerald-50 text-emerald-800",
  warning: "bg-amber-50 text-amber-800",
  danger: "bg-red-50 text-red-800",
  info: "bg-sky-50 text-sky-800",
};

/** Pengajuan Saya: halaman mandiri karyawan (ESS) dan kotak persetujuan atasan. */
export default function SelfServicePage() {
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<SelfServiceData>("/admin/self-service", query);
  const [form, setForm] = useState<RequestType | null>(null);
  const tab = ["approvals", "payslips"].includes(get("tab")) ? get("tab") : "mine";
  const setOpen = (key: string | null) => update({ buka: key }, { resetPage: false, replace: false });

  if (error) {
    return (
      <Card>
        <ErrorState error={error} onRetry={() => refetch()} />
      </Card>
    );
  }
  if (isLoading || !data) return <PageSkeleton />;

  const kinds = REQUEST_TYPES.filter((t) => data.features.claims || (t.value !== "reimbursement" && t.value !== "loan"));
  const allRows = [...data.requests.data, ...data.approvals];

  if (!data.employee) {
    return (
      <div className="space-y-5">
        <PageHeader title="Pengajuan Saya" />
        {data.approvals.length ? (
          <ApprovalsCard rows={data.approvals} open={open} setOpen={setOpen} />
        ) : (
          <Card>
            <EmptyState icon={Icons.user} title="Akunmu belum terhubung ke data karyawan" description="Minta admin menghubungkan akunmu di menu Karyawan supaya bisa mengajukan cuti, lembur, dan lainnya." />
          </Card>
        )}
        <RequestSheet rows={allRows} open={open} onClose={() => setOpen(null)} breadcrumb={<>Pengajuan Saya</>} />
      </div>
    );
  }

  const icons: Record<RequestType, typeof Icons.calendar> = {
    leave: Icons.calendar,
    overtime: Icons.clock,
    correction: Icons.pencil,
    shift_change: Icons.refresh,
    reimbursement: Icons.receipt,
    loan: Icons.wallet,
  };

  return (
    <div className="space-y-5">
      <PageHeader
        title={`Halo, ${data.employee.name.split(" ")[0]}`}
        summary={[data.employee.position, data.employee.supervisor ? `Atasan: ${data.employee.supervisor}` : null].filter(Boolean).join(" · ") || undefined}
      />

      <div className="grid grid-cols-3 gap-2 sm:grid-cols-6">
        {kinds.map((k) => {
          const Icon = icons[k.value];
          return (
            <button
              key={k.value}
              type="button"
              onClick={() => setForm(k.value)}
              className="flex flex-col items-center gap-1.5 rounded-[var(--radius-card)] border border-line bg-white px-2 py-3 text-center text-xs font-medium text-ink transition-colors hover:border-stone-300 hover:bg-stone-50 focus-visible:ring-3 focus-visible:ring-brand-500/30 focus-visible:outline-none"
            >
              <span className="flex size-9 items-center justify-center rounded-xl bg-brand-50 text-brand-700">
                <Icon className="size-4" aria-hidden="true" />
              </span>
              Ajukan {k.label}
            </button>
          );
        })}
      </div>

      <div className="grid grid-cols-1 gap-3 lg:grid-cols-3">
        <Card>
          <CardHeader title="Hari ini" />
          <CardBody className="space-y-2 text-sm">
            {data.today ? (
              <>
                <span className={cn("inline-block rounded-md px-2 py-0.5 text-xs font-medium", TONES[data.today.variant] ?? "bg-stone-100 text-stone-700")}>{data.today.label}</span>
                <p className="text-stone-600">{data.today.shift ?? "Libur"}</p>
                <p className="tabular text-ink">
                  Masuk {data.today.check_in ?? "—"} · Pulang {data.today.check_out ?? "—"}
                </p>
                {data.today.late_minutes > 0 ? <p className="text-xs text-amber-700">Telat {data.today.late_minutes} menit</p> : null}
              </>
            ) : (
              <p className="text-stone-500">Belum ada data.</p>
            )}
          </CardBody>
        </Card>
        <Card>
          <CardHeader title="Jadwal 7 hari" />
          <CardBody>
            <ul className="space-y-1 text-sm">
              {data.schedule.map((d) => (
                <li key={d.date} className="flex justify-between gap-2">
                  <span className="text-stone-500">{d.label}</span>
                  <span className={cn("truncate", d.shift ? "text-ink" : "text-stone-400")}>{d.shift ?? "Libur"}</span>
                </li>
              ))}
            </ul>
          </CardBody>
        </Card>
        <Card>
          <CardHeader title="Saldo cuti" />
          <CardBody>
            {data.balances.length === 0 ? (
              <p className="text-sm text-stone-500">Tidak ada jenis cuti bersaldo.</p>
            ) : (
              <ul className="space-y-2 text-sm">
                {data.balances.map((b) => (
                  <li key={b.type.id} className="flex items-baseline justify-between gap-2">
                    <span className="text-stone-600">{b.type.name}</span>
                    <span className="tabular">
                      <b className="text-lg text-ink">{formatNumber(b.remaining)}</b> hari
                      {b.pending ? <span className="ml-1 text-xs text-amber-700">({formatNumber(b.pending)} menunggu)</span> : null}
                    </span>
                  </li>
                ))}
              </ul>
            )}
          </CardBody>
        </Card>
      </div>

      <Tabs
        value={tab}
        onValueChange={(value) => update({ tab: value === "mine" ? null : value, type: null, status: null })}
        tabs={[
          {
            value: "mine",
            label: "Pengajuanku",
            content: (
              <Card className="overflow-hidden">
                <div className="border-b border-line p-3 sm:p-4">
                  <Toolbar>
                    <Select aria-label="Jenis" value={get("type")} onChange={(e) => update({ type: e.target.value })} options={[{ value: "", label: "Semua jenis" }, ...kinds]} className="sm:w-48" />
                    <Select aria-label="Status" value={get("status")} onChange={(e) => update({ status: e.target.value })} options={[{ value: "", label: "Semua status" }, ...STATUS_OPTIONS]} className="sm:w-44" />
                  </Toolbar>
                </div>
                <DataTable
                  rows={data.requests.data}
                  columns={requestColumns({ withType: true }).filter((c) => c.key !== "employee").map((c, i) => (i === 0 ? { ...c, primary: true } : c))}
                  rowKey={(r) => r.key}
                  onRowClick={(r) => setOpen(r.key)}
                  activeKey={open}
                  caption="Pengajuanku"
                  empty={<EmptyState icon={Icons.send} title="Belum ada pengajuan" description="Pilih tombol di atas untuk mengajukan." />}
                />
                {data.requests.meta ? <Pagination meta={data.requests.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="pengajuan" /> : null}
              </Card>
            ),
          },
          {
            value: "approvals",
            label: `Perlu persetujuanku${data.approvals.length ? ` (${data.approvals.length})` : ""}`,
            hidden: data.approvals.length === 0 && tab !== "approvals",
            content: <ApprovalsCard rows={data.approvals} open={open} setOpen={setOpen} />,
          },
          {
            value: "payslips",
            label: "Slip gaji",
            hidden: !data.features.payslips,
            content: (
              <Card>
                {data.payslips.length === 0 ? (
                  <EmptyState icon={Icons.wallet} title="Belum ada slip gaji" description="Slip muncul setelah proses gaji disetujui." />
                ) : (
                  <ul className="divide-y divide-line">
                    {data.payslips.map((p) => (
                      <li key={p.id} className="flex items-center gap-3 px-4 py-3 text-sm">
                        <div className="min-w-0 flex-1">
                          <p className="font-medium text-ink">{formatMonth(p.period)}</p>
                          <p className="text-xs text-stone-500">
                            Diterima {formatRupiah(p.take_home)} · <Badge tone={p.status === "paid" ? "success" : "info"}>{p.status === "paid" ? "Dibayar" : "Disetujui"}</Badge>
                          </p>
                        </div>
                        <Button asChild variant="secondary" size="sm">
                          <a href={p.pdf_url} target="_blank" rel="noopener">
                            <Icons.download /> PDF
                          </a>
                        </Button>
                      </li>
                    ))}
                  </ul>
                )}
              </Card>
            ),
          },
        ]}
      />

      <RequestSheet rows={allRows} open={open} onClose={() => setOpen(null)} breadcrumb={<>Pengajuan Saya</>} />
      {form ? (
        <RequestFormModal
          kind={form}
          path={`/admin/self-service/${form}`}
          leaveTypes={data.leaveTypes}
          shifts={data.shifts}
          reimbursementTypes={data.reimbursementTypes}
          onClose={() => setForm(null)}
        />
      ) : null}
    </div>
  );
}

function ApprovalsCard({ rows, open, setOpen }: { rows: HrRequest[]; open: string | null; setOpen: (key: string | null) => void }) {
  return (
    <Card className="overflow-hidden">
      <DataTable
        rows={rows}
        columns={requestColumns({ withType: true })}
        rowKey={(r) => r.key}
        onRowClick={(r) => setOpen(r.key)}
        activeKey={open}
        caption="Perlu persetujuanku"
        empty={<EmptyState icon={Icons.circleCheck} title="Tidak ada yang menunggu" />}
      />
    </Card>
  );
}

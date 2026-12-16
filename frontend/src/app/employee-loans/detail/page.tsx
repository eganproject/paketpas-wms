"use client";

import { BackLink } from "@/components/attendance/shared";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { RequestActions, RequestDetail, type HrRequest } from "@/components/hr/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatRupiah } from "@/lib/format";
import { formatMonth } from "@/components/ui/date-picker";

interface Installment {
  id: number;
  number: number;
  period: string;
  amount: number | string;
  paid_at: string | null;
  paid_via: "payroll" | "manual" | null;
  note: string | null;
  payroll_run_id: number | null;
  payroll_run?: { id: number; code: string; period: string } | null;
}

interface LoanShow {
  loan: {
    id: number;
    code: string;
    principal: number | string;
    status: string;
    paid_amount: number | null;
    remaining_amount: number | null;
    schedule: Installment[];
  };
  request: HrRequest;
}

/** Detail kasbon: jadwal cicilan dan pembayaran tunai. */
export default function EmployeeLoanDetailPage() {
  const { id } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });
  const { data, isLoading, error, refetch } = useAdminPage<LoanShow>(`/admin/employee-loans/${id}`);

  const payCash = async (i: Installment) => {
    if (await confirm({ title: `Catat cicilan ke-${i.number} dibayar tunai?`, description: `${formatRupiah(i.amount)} tidak akan dipotong dari gaji.`, confirmLabel: "Catat lunas" })) {
      action.mutate({ method: "POST", path: `/admin/employee-loans/${id}/installments/${i.id}/pay`, body: {} });
    }
  };

  const columns: Column<Installment>[] = [
    { key: "number", header: "Ke", primary: true, cell: (i) => <span className="font-medium">Cicilan {i.number}</span> },
    { key: "period", header: "Periode", cell: (i) => formatMonth(i.period) },
    { key: "amount", header: "Jumlah", align: "right", cell: (i) => <span className="tabular">{formatRupiah(i.amount)}</span> },
    {
      key: "status",
      header: "Status",
      cell: (i) =>
        i.paid_at ? (
          <Badge tone="success">Lunas {i.paid_via === "manual" ? "(tunai)" : "(gaji)"}</Badge>
        ) : i.payroll_run ? (
          <Badge tone="info">Masuk {i.payroll_run.code}</Badge>
        ) : (
          <Badge tone="neutral">Terjadwal</Badge>
        ),
    },
    { key: "paid_at", header: "Dibayar", hideOnMobile: true, cell: (i) => (i.paid_at ? formatDate(i.paid_at) : "—") },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (i) =>
        can("loans.manage") && !i.paid_at && !i.payroll_run_id && data?.loan.status === "approved" ? (
          <Button variant="secondary" size="sm" onClick={() => payCash(i)}>
            Bayar tunai
          </Button>
        ) : null,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/employee-loans">Kasbon & Pinjaman</BackLink>}
        title={data ? `${data.loan.code} · ${data.request.employee?.name ?? ""}` : "Kasbon"}
        summary={data?.request.summary}
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
          <div className="space-y-5 lg:col-span-2">
            <div className="grid grid-cols-3 gap-3">
              <StatCard label="Jumlah" value={formatRupiah(data.loan.principal)} />
              <StatCard label="Terbayar" value={formatRupiah(data.loan.paid_amount ?? 0)} tone="success" />
              <StatCard label="Sisa" value={formatRupiah(data.loan.remaining_amount ?? 0)} />
            </div>
            <Card className="overflow-hidden">
              <CardHeader title="Jadwal cicilan" />
              <DataTable rows={data.loan.schedule} columns={columns} rowKey={(i) => i.id} caption="Jadwal cicilan" empty={<EmptyState icon={Icons.calendar} title="Jadwal dibuat setelah disetujui" />} />
            </Card>
          </div>
          <Card>
            <CardHeader title="Pengajuan" />
            <CardBody className="space-y-4">
              <RequestDetail request={data.request} />
              <RequestActions request={data.request} />
            </CardBody>
          </Card>
        </div>
      )}
    </div>
  );
}

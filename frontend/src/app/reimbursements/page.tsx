"use client";

import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { RequestFormModal } from "@/components/hr/request-form";
import { RequestSheet, namedOptions, requestColumns, statusChips, type EmployeeOption, type HrRequest } from "@/components/hr/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { FilterBar } from "@/components/ui/filter-bar";
import { Checkbox, Input } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard } from "@/components/ui/stat";
import { Tabs } from "@/components/ui/tabs";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber, formatRupiah } from "@/lib/format";
import type { PaginationMeta } from "@/lib/types";

interface ReimbursementType {
  id: number;
  name: string;
  per_claim_limit: number | string | null;
  annual_limit: number | string | null;
  requires_receipt: boolean;
  is_taxable: boolean;
  is_active: boolean;
  reimbursements_count: number;
}

interface ReimbursementsIndex {
  reimbursements: { data: HrRequest[]; meta: PaginationMeta };
  counts: Record<string, number>;
  totals: { pending: number; unpaid: number };
  types: ReimbursementType[];
  employees: EmployeeOption[];
  positions: Array<{ id: number; name: string }>;
  payrollActive: boolean;
}

/** Reimbursement: klaim biaya karyawan, dibayar langsung atau bersama gaji. */
export default function ReimbursementsPage() {
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<ReimbursementsIndex>("/admin/reimbursements", query);
  const action = useAdminAction({ followRedirect: false });
  const confirm = useConfirm();
  const [creating, setCreating] = useState(false);
  const tab = get("tab") === "types" ? "types" : "claims";
  const rows = data?.reimbursements.data ?? [];
  const setOpen = (key: string | null) => update({ buka: key }, { resetPage: false, replace: false });

  const pay = async (r: HrRequest) => {
    if (await confirm({ title: "Tandai sudah dibayar?", description: `${r.code} ${r.employee?.name ?? ""} ${formatRupiah(r.details.payable_amount)} dibayar langsung (di luar gaji).`, confirmLabel: "Tandai dibayar" })) {
      action.mutate({ method: "POST", path: `/admin/reimbursements/${r.id}/pay`, body: {} });
    }
  };

  const payColumn: Column<HrRequest> = {
    key: "pay",
    header: "Pembayaran",
    hideOnMobile: true,
    cell: (r) => <span className="text-xs text-stone-600">{[r.details.payout_label, r.details.pay_status_label].filter(Boolean).join(" · ")}</span>,
  };

  return (
    <div className="space-y-5">
      <PageHeader
        title="Reimbursement"
        summary="Klaim biaya karyawan dengan batas per jenis. Yang ikut gaji otomatis masuk slip saat proses gaji dihitung."
        actions={
          <Can ability="reimbursements.manage">
            <Button onClick={() => setCreating(true)}>
              <Icons.plus /> Catat reimbursement
            </Button>
          </Can>
        }
      />
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Menunggu persetujuan" value={data ? formatNumber(data.counts.pending ?? 0) : "…"} hint={data ? formatRupiah(data.totals.pending) : undefined} tone="warning" icon={<Icons.clock />} />
        <StatCard label="Disetujui, belum dibayar" value={data ? formatRupiah(data.totals.unpaid) : "…"} icon={<Icons.wallet />} />
        <StatCard label="Disetujui" value={data ? formatNumber(data.counts.approved ?? 0) : "…"} icon={<Icons.check />} />
        <StatCard label="Jenis aktif" value={data ? formatNumber(data.types.filter((t) => t.is_active).length) : "…"} icon={<Icons.list />} />
      </div>

      <Tabs
        value={tab}
        onValueChange={(value) => update({ tab: value === "types" ? "types" : null })}
        tabs={[
          {
            value: "claims",
            label: "Klaim",
            content: (
              <Card className="overflow-hidden">
                <div className="border-b border-line p-3 sm:p-4">
                  <FilterBar
                    search="Cari karyawan..."
                    chips={{ key: "status", label: "Status", chips: statusChips(data?.counts), all: false }}
                    filters={[
                      { kind: "date", label: "Tanggal nota", primary: true },
                      { kind: "select", key: "type", label: "Jenis", primary: true, options: namedOptions(data?.types) },
                      {
                        kind: "select",
                        key: "paid",
                        label: "Pembayaran",
                        options: [
                          { value: "unpaid", label: "Belum dibayar" },
                          { value: "paid", label: "Sudah dibayar" },
                        ],
                      },
                      {
                        kind: "select",
                        key: "payout",
                        label: "Cara bayar",
                        placeholder: "Semua cara",
                        options: [
                          { value: "payroll", label: "Bersama gaji" },
                          { value: "direct", label: "Langsung" },
                        ],
                      },
                      { kind: "select", key: "position", label: "Jabatan", options: namedOptions(data?.positions) },
                    ]}
                  />
                </div>
                {error ? (
                  <ErrorState error={error} onRetry={() => refetch()} />
                ) : (
                  <DataTable
                    rows={rows}
                    columns={requestColumns({ extra: [payColumn] })}
                    rowKey={(r) => r.key}
                    loading={isLoading || (isFetching && !data)}
                    onRowClick={(r) => setOpen(r.key)}
                    activeKey={open}
                    sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
                    onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
                    caption="Reimbursement"
                    empty={<EmptyState icon={Icons.receipt} title="Belum ada klaim" description="Karyawan mengajukan dari Pengajuan Saya dengan foto nota." />}
                  />
                )}
                <Pagination meta={data?.reimbursements.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="klaim" />
              </Card>
            ),
          },
          { value: "types", label: "Jenis & batas", content: data ? <TypesTab types={data.types} /> : null },
        ]}
      />

      <RequestSheet
        rows={rows}
        open={open}
        onClose={() => setOpen(null)}
        breadcrumb={<>Reimbursement</>}
        extraFooter={(r) =>
          can("reimbursements.manage") && r.status === "approved" && !r.details.paid_at && !r.details.payroll_run_id ? (
            <Button variant="secondary" onClick={() => pay(r)} loading={action.isPending}>
              <Icons.wallet /> Tandai dibayar
            </Button>
          ) : null
        }
      />
      {creating && data ? (
        <RequestFormModal
          kind="reimbursement"
          path="/admin/reimbursements"
          employees={data.employees}
          reimbursementTypes={data.types.filter((t) => t.is_active)}
          byAdmin
          onClose={() => setCreating(false)}
        />
      ) : null}
    </div>
  );
}

function TypesTab({ types }: { types: ReimbursementType[] }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });
  const [editing, setEditing] = useState<ReimbursementType | "new" | null>(null);
  const remove = async (t: ReimbursementType) => {
    if (await confirm({ title: `Hapus jenis ${t.name}?`, description: "Jenis yang sudah dipakai tidak bisa dihapus; nonaktifkan saja.", confirmLabel: "Hapus", danger: true })) {
      action.mutate({ method: "DELETE", path: `/admin/reimbursement-types/${t.id}` });
    }
  };
  const columns: Column<ReimbursementType>[] = [
    { key: "name", header: "Jenis", primary: true, cell: (t) => <span className="font-medium text-ink">{t.name} {!t.is_active ? <Badge tone="neutral">Nonaktif</Badge> : null}</span> },
    { key: "claim", header: "Batas per klaim", align: "right", cell: (t) => (t.per_claim_limit ? formatRupiah(t.per_claim_limit) : "Tanpa batas") },
    { key: "annual", header: "Batas per tahun", align: "right", cell: (t) => (t.annual_limit ? formatRupiah(t.annual_limit) : "Tanpa batas") },
    { key: "rules", header: "Aturan", hideOnMobile: true, cell: (t) => <span className="text-xs text-stone-600">{[t.requires_receipt ? "wajib nota" : null, t.is_taxable ? "kena pajak (ikut PPh 21)" : "tidak kena pajak"].filter(Boolean).join(" · ")}</span> },
    { key: "count", header: "Dipakai", align: "right", hideOnMobile: true, cell: (t) => `${formatNumber(t.reimbursements_count)}×` },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (t) =>
        can("reimbursements.manage") ? (
          <div className="flex justify-end gap-1">
            <Button variant="ghost" size="icon-sm" aria-label={`Ubah ${t.name}`} onClick={() => setEditing(t)}>
              <Icons.pencil />
            </Button>
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${t.name}`} onClick={() => remove(t)}>
              <Icons.trash />
            </Button>
          </div>
        ) : null,
    },
  ];
  return (
    <Card className="overflow-hidden">
      {can("reimbursements.manage") ? (
        <div className="flex justify-end border-b border-line p-3">
          <Button variant="secondary" onClick={() => setEditing("new")}>
            <Icons.plus /> Jenis baru
          </Button>
        </div>
      ) : null}
      <DataTable rows={types} columns={columns} rowKey={(t) => t.id} caption="Jenis reimbursement" empty={<EmptyState icon={Icons.receipt} title="Belum ada jenis" />} />
      {editing ? <TypeForm type={editing === "new" ? null : editing} onClose={() => setEditing(null)} /> : null}
    </Card>
  );
}

function TypeForm({ type, onClose }: { type: ReimbursementType | null; onClose: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const [v, setV] = useState({
    name: type?.name ?? "",
    per_claim_limit: type?.per_claim_limit ? String(Number(type.per_claim_limit)) : "",
    annual_limit: type?.annual_limit ? String(Number(type.annual_limit)) : "",
    requires_receipt: type?.requires_receipt ?? true,
    is_taxable: type?.is_taxable ?? false,
    is_active: type?.is_active ?? true,
  });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const set = <K extends keyof typeof v>(key: K, value: (typeof v)[K]) => setV((prev) => ({ ...prev, [key]: value }));
  const submit = () =>
    action.mutate(
      { method: type ? "PUT" : "POST", path: type ? `/admin/reimbursement-types/${type.id}` : "/admin/reimbursement-types", body: { ...v, per_claim_limit: v.per_claim_limit || null, annual_limit: v.annual_limit || null } },
      { onSuccess: onClose, onError: (e) => setErrors(e.errors ?? {}) },
    );
  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title={type ? `Ubah ${type.name}` : "Jenis reimbursement baru"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Batal
          </Button>
          <Button onClick={submit} loading={action.isPending}>
            <Icons.check /> Simpan
          </Button>
        </>
      }
    >
      <div className="grid grid-cols-2 gap-4">
        <Field label="Nama" error={errors.name?.[0]} required className="col-span-2">
          <Input maxLength={80} value={v.name} onChange={(e) => set("name", e.target.value)} />
        </Field>
        <Field label="Batas per klaim" error={errors.per_claim_limit?.[0]}>
          <MoneyInput value={v.per_claim_limit} onValueChange={(raw) => set("per_claim_limit", raw)} placeholder="tanpa batas" />
        </Field>
        <Field label="Batas per tahun" error={errors.annual_limit?.[0]}>
          <MoneyInput value={v.annual_limit} onValueChange={(raw) => set("annual_limit", raw)} placeholder="tanpa batas" />
        </Field>
        <div className="col-span-2 space-y-2">
          <Checkbox checked={v.requires_receipt} onChange={(e) => set("requires_receipt", e.target.checked)} label="Wajib foto nota" />
          <Checkbox checked={v.is_taxable} onChange={(e) => set("is_taxable", e.target.checked)} label="Kena pajak" description="Bila dibayar bersama gaji, ikut dihitung PPh 21." />
          <Checkbox checked={v.is_active} onChange={(e) => set("is_active", e.target.checked)} label="Aktif" />
        </div>
      </div>
    </Modal>
  );
}

"use client";

import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { EmployeeCell, namedOptions } from "@/components/hr/shared";
import { Alert, EmptyState, ErrorState } from "@/components/ui/feedback";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatDateTime, formatNumber } from "@/lib/format";
import type { PaginationMeta } from "@/lib/types";
import { cn } from "@/lib/utils";

interface Balance {
  entitled: number;
  carried: number;
  adjusted: number;
  collective: number;
  used: number;
  pending: number;
  remaining: number;
}

interface Row {
  employee: { id: number; code: string; name: string; position: string | null; joined_at: string | null };
  balance: Balance | null;
}

interface Adjustment {
  id: number;
  days: number | string;
  kind: "manual" | "opening" | "overtime";
  note: string | null;
  created_at: string;
  creator?: { id: number; name: string } | null;
}

interface BalancesIndex {
  rows: { data: Row[]; meta: PaginationMeta };
  types: Array<{ id: number; name: string; annual_quota: number | string | null }>;
  typeId: number | null;
  year: number;
  positions: Array<{ id: number; name: string }>;
  adjustments: Adjustment[];
  policy: { balance_enabled: boolean; eligible_months: number; accrual: string; carry_over_max: number; carry_over_expiry_month: number; collective_deducts: boolean };
}

const KIND_LABEL: Record<string, string> = { manual: "Penyesuaian", opening: "Saldo awal", overtime: "Dari lembur" };
const days = (n: number | string | null | undefined) => `${formatNumber(Number(n ?? 0))}`;

/** Saldo Cuti: jatah, terpakai, sisa per karyawan, plus penyesuaian manual. */
export default function LeaveBalancesPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<BalancesIndex>("/admin/leave-balances", query);
  const [selected, setSelected] = useState<Array<string | number>>([]);
  const [adjustFor, setAdjustFor] = useState<number[] | null>(null);
  const rows = data?.rows.data ?? [];
  const year = get("year") || String(data?.year ?? "");
  const typeId = get("type") || String(data?.typeId ?? "");
  const employeeId = get("employee");
  const openRow = rows.find((r) => String(r.employee.id) === employeeId);
  const thisYear = new Date().getFullYear();
  const filtered = Boolean(get("search") || get("position") || get("balance"));

  const columns: Column<Row>[] = [
    { key: "employee", header: "Karyawan", primary: true, cell: (r) => <EmployeeCell employee={r.employee} sub={r.employee.joined_at ? `Masuk ${formatDate(r.employee.joined_at)}` : r.employee.position} /> },
    { key: "entitled", header: "Hak", align: "right", cell: (r) => <span className="tabular">{days(r.balance?.entitled)}</span> },
    { key: "carried", header: "Sisa thn lalu", align: "right", hideOnMobile: true, cell: (r) => <span className="tabular">{days(r.balance?.carried)}</span> },
    { key: "adjusted", header: "Penyesuaian", align: "right", hideOnMobile: true, cell: (r) => <span className="tabular">{days(r.balance?.adjusted)}</span> },
    { key: "collective", header: "Cuti bersama", align: "right", hideOnMobile: true, cell: (r) => <span className="tabular">{days(r.balance?.collective)}</span> },
    { key: "used", header: "Terpakai", align: "right", cell: (r) => <span className="tabular">{days(r.balance?.used)}</span> },
    { key: "pending", header: "Menunggu", align: "right", hideOnMobile: true, cell: (r) => (r.balance?.pending ? <Badge tone="warning">{days(r.balance.pending)}</Badge> : <span className="text-stone-400">0</span>) },
    {
      key: "remaining",
      header: "Sisa",
      align: "right",
      cell: (r) => <span className={cn("tabular font-semibold", (r.balance?.remaining ?? 0) <= 0 ? "text-red-600" : (r.balance?.remaining ?? 0) <= 2 ? "text-amber-600" : "text-ink")}>{days(r.balance?.remaining)}</span>,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Saldo Cuti"
        summary="Sisa = hak + sisa tahun lalu + penyesuaian − cuti bersama − cuti disetujui. Angka dihitung saat dibuka."
        actions={
          <Can ability="leaves.balances">
            <Button variant="secondary" onClick={() => setAdjustFor(selected.map(Number))} disabled={selected.length === 0}>
              <Icons.sliders /> Sesuaikan {selected.length ? `(${selected.length})` : ""}
            </Button>
          </Can>
        }
      />
      {data && !data.policy.balance_enabled ? <Alert tone="warning" title="Pemeriksaan saldo dimatikan">Pengajuan cuti tidak dicek terhadap saldo. Nyalakan di Pengaturan Modul › Cuti & Lembur.</Alert> : null}
      {data ? (
        <p className="text-xs text-stone-500">
          Kebijakan: hak muncul setelah {data.policy.eligible_months} bulan kerja, {data.policy.accrual === "monthly" ? "bertambah tiap bulan" : "langsung penuh di awal tahun"}
          {data.policy.carry_over_max > 0 ? `, sisa tahun lalu maks ${data.policy.carry_over_max} hari berlaku s/d bulan ke-${data.policy.carry_over_expiry_month}` : ", sisa tahun lalu hangus"}
          {data.policy.collective_deducts ? ", cuti bersama memotong saldo." : "."}
        </p>
      ) : null}

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Saldo"
            value={get("balance")}
            onChange={(balance) => update({ balance })}
            chips={[
              { value: "", label: "Semua" },
              { value: "low", label: "Sisa ≤ 2 hari" },
              { value: "unused", label: "Belum dipakai" },
            ]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari karyawan..." className="min-w-0 flex-1" />
            <Select aria-label="Jenis cuti" value={typeId} onChange={(e) => update({ type: e.target.value })} options={namedOptions(data?.types)} className="sm:w-48" />
            <Select aria-label="Tahun" value={year} onChange={(e) => update({ year: e.target.value })} options={[thisYear + 1, thisYear, thisYear - 1, thisYear - 2].map((y) => ({ value: String(y), label: String(y) }))} className="sm:w-28" />
            <Select aria-label="Jabatan" value={get("position")} onChange={(e) => update({ position: e.target.value })} placeholder="Semua jabatan" options={[{ value: "", label: "Semua jabatan" }, ...namedOptions(data?.positions)]} className="sm:w-44" />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, position: null, balance: null })}>
                <Icons.refresh /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(r) => r.employee.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(r) => update({ employee: r.employee.id }, { resetPage: false })}
            activeKey={employeeId ? Number(employeeId) : null}
            selectable={can("leaves.balances")}
            selected={selected}
            onSelectedChange={setSelected}
            caption="Saldo cuti"
            empty={<EmptyState icon={Icons.calendar} title="Tidak ada karyawan" description="Ubah saringan." />}
          />
        )}
        <Pagination meta={data?.rows.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="karyawan" />
      </Card>

      <Sheet
        open={Boolean(employeeId)}
        onOpenChange={(open) => (!open ? update({ employee: null }, { resetPage: false }) : undefined)}
        title={openRow ? `Saldo ${openRow.employee.name}` : "Saldo cuti"}
        breadcrumb={<>Saldo Cuti · {year}</>}
        footer={
          openRow && can("leaves.balances") ? (
            <Button onClick={() => setAdjustFor([openRow.employee.id])}>
              <Icons.sliders /> Sesuaikan saldo
            </Button>
          ) : null
        }
      >
        {openRow?.balance ? (
          <div className="space-y-5">
            <dl className="grid grid-cols-2 gap-3 text-sm">
              {(
                [
                  ["Hak tahun ini", openRow.balance.entitled],
                  ["Sisa tahun lalu", openRow.balance.carried],
                  ["Penyesuaian", openRow.balance.adjusted],
                  ["Cuti bersama", -openRow.balance.collective],
                  ["Terpakai", -openRow.balance.used],
                  ["Menunggu persetujuan", openRow.balance.pending],
                ] as Array<[string, number]>
              ).map(([label, value]) => (
                <div key={label} className="rounded-lg bg-stone-50 px-3 py-2">
                  <dt className="text-xs text-stone-500">{label}</dt>
                  <dd className="tabular font-medium text-ink">{days(value)} hari</dd>
                </div>
              ))}
              <div className="col-span-2 rounded-lg bg-ink px-3 py-2 text-white">
                <dt className="text-xs opacity-75">Sisa</dt>
                <dd className="tabular text-lg font-semibold">{days(openRow.balance.remaining)} hari</dd>
              </div>
            </dl>
            <AdjustmentList adjustments={data?.adjustments ?? []} />
          </div>
        ) : (
          <EmptyState icon={Icons.calendar} title="Pilih karyawan dari daftar" />
        )}
      </Sheet>

      {adjustFor && data ? (
        <AdjustDialog
          employeeIds={adjustFor}
          typeId={typeId}
          year={year}
          types={data.types}
          onClose={() => setAdjustFor(null)}
          onDone={() => setSelected([])}
        />
      ) : null}
    </div>
  );
}

function AdjustmentList({ adjustments }: { adjustments: Adjustment[] }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });
  const remove = async (a: Adjustment) => {
    if (await confirm({ title: "Hapus penyesuaian ini?", confirmLabel: "Hapus", danger: true })) action.mutate({ method: "DELETE", path: `/admin/leave-balances/adjustments/${a.id}` });
  };
  return (
    <div>
      <p className="mb-2 text-xs font-semibold tracking-wide text-stone-500 uppercase">Riwayat penyesuaian</p>
      {adjustments.length === 0 ? (
        <p className="text-sm text-stone-500">Belum ada.</p>
      ) : (
        <ul className="divide-y divide-line rounded-lg border border-line">
          {adjustments.map((a) => (
            <li key={a.id} className="flex items-center gap-3 px-3 py-2 text-sm">
              <span className={cn("tabular w-14 shrink-0 font-semibold", Number(a.days) < 0 ? "text-red-600" : "text-emerald-700")}>
                {Number(a.days) > 0 ? "+" : ""}
                {days(a.days)}
              </span>
              <div className="min-w-0 flex-1">
                <p className="truncate text-ink">{a.note || KIND_LABEL[a.kind]}</p>
                <p className="text-xs text-stone-500">
                  {KIND_LABEL[a.kind]} · {formatDateTime(a.created_at)}
                  {a.creator ? ` · ${a.creator.name}` : ""}
                </p>
              </div>
              {can("leaves.balances") && a.kind !== "overtime" ? (
                <Button variant="ghost" size="icon-sm" aria-label="Hapus penyesuaian" onClick={() => remove(a)}>
                  <Icons.trash />
                </Button>
              ) : null}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

function AdjustDialog({ employeeIds, typeId, year, types, onClose, onDone }: { employeeIds: number[]; typeId: string; year: string; types: BalancesIndex["types"]; onClose: () => void; onDone: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const [v, setV] = useState({ leave_type_id: typeId, year, days: "", kind: "manual", note: "" });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const set = (key: keyof typeof v, value: string) => setV((prev) => ({ ...prev, [key]: value }));
  const submit = () =>
    action.mutate(
      { method: "POST", path: "/admin/leave-balances/adjust", body: { ...v, employee_ids: employeeIds } },
      {
        onSuccess: () => {
          onDone();
          onClose();
        },
        onError: (e) => setErrors(e.errors ?? {}),
      },
    );

  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title="Sesuaikan saldo cuti"
      description={`${employeeIds.length} karyawan`}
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
        <Field label="Jenis cuti" error={errors.leave_type_id?.[0]} required>
          <Select value={v.leave_type_id} onChange={(e) => set("leave_type_id", e.target.value)} options={namedOptions(types)} />
        </Field>
        <Field label="Tahun" error={errors.year?.[0]} required>
          <Input type="number" inputMode="numeric" min={2000} max={2100} value={v.year} onChange={(e) => set("year", e.target.value)} />
        </Field>
        <Field label="Hari" hint="Negatif untuk mengurangi. Boleh 0,5." error={errors.days?.[0]} required>
          <Input type="number" inputMode="decimal" step="0.5" placeholder="mis. 2 atau -1" value={v.days} onChange={(e) => set("days", e.target.value)} />
        </Field>
        <Field label="Jenis penyesuaian" error={errors.kind?.[0]} required>
          <Select
            value={v.kind}
            onChange={(e) => set("kind", e.target.value)}
            options={[
              { value: "manual", label: "Penyesuaian" },
              { value: "opening", label: "Saldo awal (pindahan)" },
            ]}
          />
        </Field>
        <Field label="Alasan" error={errors.note?.[0]} required className="col-span-2">
          <Input maxLength={255} value={v.note} onChange={(e) => set("note", e.target.value)} />
        </Field>
        {errors.employee_ids ? <p className="col-span-2 text-xs font-medium text-red-600">{errors.employee_ids[0]}</p> : null}
      </div>
    </Modal>
  );
}

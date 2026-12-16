"use client";

import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { CardTitle, firstError, type ChannelAccountRow } from "@/components/channels/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { MeterRow } from "@/components/ui/charts";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { ValidationErrors } from "@/lib/types";

interface AllocationOverride {
  id: number;
  channel_account_id: number;
  product_id: number;
  mode: "percent" | "fixed";
  value: number;
  description?: string;
  product?: { id: number; sku: string; name: string } | null;
  account?: { id: number; name: string; channel?: string } | null;
}

interface AllocationsIndex {
  accounts: ChannelAccountRow[];
  participants: ChannelAccountRow[];
  remainder: string;
  remainderLabels: Record<string, string>;
  overrides: AllocationOverride[];
  preview: { available: number; shares: Record<string, number> | number[] } | null;
  previewProduct: { id: number; sku: string; name: string } | null;
  canUpdate: boolean;
}

const MODE_OPTIONS = [
  { value: "percent", label: "Persen" },
  { value: "fixed", label: "Jumlah tetap" },
];
const SHARE_COLORS = ["#f59e0b", "#0ea5e9", "#8b5cf6", "#10b981", "#f43f5e", "#64748b"];

/** Jatah bawaan satu toko: mode + nilai (PUT /admin/channels/allocations/accounts/{id}). */
function AccountAllocationForm({ account }: { account: ChannelAccountRow }) {
  const [mode, setMode] = useState(account.stock_allocation_mode ?? "");
  const [value, setValue] = useState(account.stock_allocation_value != null ? String(account.stock_allocation_value) : "");
  const [error, setError] = useState<string | undefined>();
  const save = useAdminAction({ followRedirect: false });

  const submit = (event: FormEvent) => {
    event.preventDefault();
    setError(undefined);
    save.mutate(
      { method: "PUT", path: `/admin/channels/allocations/accounts/${account.id}`, body: { mode, value } },
      { onError: (e) => (e.isValidation ? setError(firstError(e.errors, ["mode", "value"]) ?? e.message) : undefined) },
    );
  };

  return (
    <form onSubmit={submit} className="space-y-1">
      <div className="flex flex-wrap items-center gap-2">
        <Select aria-label={`Mode jatah ${account.name}`} value={mode} onChange={(e) => setMode(e.target.value)} className="h-9 w-36" placeholder="Ikut sisa" options={MODE_OPTIONS} />
        <Input
          type="number"
          min={0}
          step={1}
          inputMode="numeric"
          aria-label={`Nilai jatah ${account.name}`}
          aria-invalid={error ? true : undefined}
          value={value}
          onChange={(e) => setValue(e.target.value)}
          className="h-9 w-24 text-right tabular"
        />
        <Button type="submit" size="sm" variant="secondary" loading={save.isPending}>
          <Icons.check /> Simpan
        </Button>
      </div>
      {error ? (
        <p className="text-xs text-red-600" role="alert">
          {error}
        </p>
      ) : null}
    </form>
  );
}

function RemainderForm({ remainder, labels }: { remainder: string; labels: Record<string, string> }) {
  const [value, setValue] = useState(remainder);
  const save = useAdminAction({ followRedirect: false });

  return (
    <form
      className="mt-3 space-y-2"
      onSubmit={(event) => {
        event.preventDefault();
        save.mutate({ method: "PUT", path: "/admin/channels/allocations/remainder", body: { remainder: value } });
      }}
    >
      <fieldset className="space-y-2">
        <legend className="sr-only">Aturan sisa stok</legend>
        {Object.entries(labels).map(([key, label]) => (
          <label key={key} className="flex cursor-pointer items-start gap-2 rounded-lg border border-line p-2.5 text-[13px] text-stone-700 has-[:checked]:border-brand-400 has-[:checked]:bg-brand-50/50">
            <input type="radio" name="remainder" value={key} checked={value === key} onChange={() => setValue(key)} className="mt-0.5 accent-brand-500" />
            <span>{label}</span>
          </label>
        ))}
      </fieldset>
      <div className="flex justify-end">
        <Button type="submit" size="sm" variant="secondary" loading={save.isPending} disabled={value === remainder}>
          <Icons.check /> Simpan
        </Button>
      </div>
    </form>
  );
}

function OverrideForm({ accounts }: { accounts: ChannelAccountRow[] }) {
  const empty = { channel_account_id: String(accounts[0]?.id ?? ""), sku: "", mode: "percent", value: "" };
  const [values, setValues] = useState(empty);
  const [errors, setErrors] = useState<ValidationErrors>({});
  const save = useAdminAction({ followRedirect: false });
  const set = (key: keyof typeof empty, value: string) => setValues((prev) => ({ ...prev, [key]: value }));

  const submit = (event: FormEvent) => {
    event.preventDefault();
    setErrors({});
    save.mutate(
      { method: "POST", path: "/admin/channels/allocations/overrides", body: values },
      {
        onSuccess: () => setValues({ ...empty, channel_account_id: values.channel_account_id }),
        onError: (e) => (e.isValidation ? setErrors(e.errors) : undefined),
      },
    );
  };

  return (
    <form onSubmit={submit} className="mt-3 grid gap-2 sm:grid-cols-[minmax(0,12rem)_minmax(0,10rem)_minmax(0,9rem)_7rem_auto] sm:items-start">
      <Field label="Toko" error={firstError(errors, ["channel_account_id"])}>
        <Select value={values.channel_account_id} onChange={(e) => set("channel_account_id", e.target.value)} options={accounts.map((a) => ({ value: String(a.id), label: a.name }))} />
      </Field>
      <Field label="SKU" error={firstError(errors, ["sku"])}>
        <Input value={values.sku} onChange={(e) => set("sku", e.target.value)} placeholder="SKU" maxLength={100} required className="font-mono" />
      </Field>
      <Field label="Mode" error={firstError(errors, ["mode"])}>
        <Select value={values.mode} onChange={(e) => set("mode", e.target.value)} options={MODE_OPTIONS} />
      </Field>
      <Field label="Nilai" error={firstError(errors, ["value"])}>
        <Input type="number" min={0} step={1} inputMode="numeric" value={values.value} onChange={(e) => set("value", e.target.value)} className="text-right tabular" />
      </Field>
      <div className="sm:pt-6">
        <Button type="submit" size="sm" variant="secondary" loading={save.isPending} className="h-10">
          <Icons.plus /> Tambah
        </Button>
      </div>
    </form>
  );
}

function PreviewCard({ data }: { data: AllocationsIndex }) {
  const { get, update } = useQueryState();
  const [sku, setSku] = useState(get("sku"));
  const { preview, previewProduct, participants } = data;
  const shares = (preview?.shares ?? {}) as Record<string, number>;

  return (
    <Card className="p-4 sm:p-5" data-allocation-preview>
      <CardTitle title="Pratinjau pembagian" description="Lihat berapa unit yang ditawarkan ke tiap toko untuk satu SKU." />
      <form
        role="search"
        className="mt-3 flex gap-2"
        onSubmit={(event) => {
          event.preventDefault();
          update({ sku: sku.trim() });
        }}
      >
        <Input value={sku} onChange={(e) => setSku(e.target.value)} placeholder="SKU barang atau paket" aria-label="SKU untuk pratinjau" className="font-mono sm:w-60" maxLength={100} />
        <Button type="submit" size="sm" variant="secondary" className="h-10">
          <Icons.search /> Lihat
        </Button>
      </form>

      {get("sku") && !previewProduct ? (
        <p className="mt-3 text-sm text-red-700" role="alert">
          SKU tidak ditemukan.
        </p>
      ) : preview && previewProduct ? (
        <div className="mt-4 space-y-3">
          <p className="text-sm text-stone-600">
            <Sku value={previewProduct.sku} /> {previewProduct.name}: tersedia{" "}
            <span className="font-semibold text-ink tabular" data-preview-available>
              {formatNumber(preview.available)}
            </span>{" "}
            unit.
          </p>
          {participants.length === 0 ? (
            <p className="text-sm text-stone-500">Belum ada toko yang kirim stoknya menyala.</p>
          ) : (
            <div className="space-y-2">
              <p className="text-xs font-medium text-stone-500">Ditawarkan ke tiap toko</p>
              {participants.map((account, index) => (
                <div key={account.id} data-preview-share={account.id}>
                  <MeterRow label={account.name ?? ""} value={shares[account.id] ?? 0} max={Math.max(preview.available, 1)} color={SHARE_COLORS[index % SHARE_COLORS.length]} suffix=" unit" />
                </div>
              ))}
            </div>
          )}
        </div>
      ) : null}
    </Card>
  );
}

export default function ChannelAllocationsPage() {
  const { query } = useQueryState();
  const confirm = useConfirm();
  const remove = useAdminAction({ followRedirect: false });
  const { data, isLoading, error, refetch } = useAdminPage<AllocationsIndex>("/admin/channels/allocations", query);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const participantIds = new Set(data.participants.map((a) => a.id));
  const accountColumns: Column<ChannelAccountRow>[] = [
    { key: "name", header: "Toko", primary: true, cell: (a) => <span className="font-medium text-ink">{a.name}</span> },
    {
      key: "participant",
      header: "Ikut dibagi",
      cell: (a) => (participantIds.has(a.id) ? <Badge tone="success">Ya</Badge> : <Badge>Tidak (kirim stok mati)</Badge>),
    },
    {
      key: "allocation",
      header: "Jatah",
      cell: (a) => (data.canUpdate ? <AccountAllocationForm key={`${a.id}-${a.stock_allocation_mode}-${a.stock_allocation_value}`} account={a} /> : <span>{a.allocation_label}</span>),
    },
  ];

  const removeOverride = async (row: AllocationOverride) => {
    const ok = await confirm({
      title: `Hapus jatah ${row.product?.sku ?? "SKU"}?`,
      description: `${row.account?.name ?? "Toko"} kembali memakai jatah bawaannya untuk SKU ini.`,
      confirmLabel: "Hapus",
      danger: true,
    });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/channels/allocations/overrides/${row.id}` });
  };

  const overrideColumns: Column<AllocationOverride>[] = [
    { key: "account", header: "Toko", cell: (o) => o.account?.name ?? "—" },
    {
      key: "sku",
      header: "SKU",
      primary: true,
      cell: (o) => (
        <span>
          {o.product ? <Sku value={o.product.sku} /> : "—"} <span className="text-stone-500">{o.product?.name}</span>
        </span>
      ),
    },
    { key: "value", header: "Jatah", cell: (o) => o.description },
    ...(data.canUpdate
      ? [
          {
            key: "actions",
            header: <span className="sr-only">Aksi</span>,
            align: "right",
            cell: (o: AllocationOverride) => (
              <Button size="sm" variant="ghost" onClick={() => removeOverride(o)} aria-label={`Hapus jatah ${o.product?.sku ?? ""} di ${o.account?.name ?? ""}`}>
                <Icons.trash /> Hapus
              </Button>
            ),
          } satisfies Column<AllocationOverride>,
        ]
      : []),
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Alokasi Stok per Toko"
        summary="Bagi stok tersedia ke tiap toko marketplace: persen atau jumlah tetap. Total jatah tidak pernah melebihi stok tersedia."
      />

      <Card className="p-4 text-[13px] leading-relaxed text-stone-600">
        Stok tersedia = saldo rak dikurangi dokumen keluar yang belum diproses dan pesanan marketplace terbuka. Toko dengan jatah mendapat bagiannya lebih dulu; bila jatahnya melebihi stok,
        semua dipotong sebanding. Paket mengikuti jatah barang isinya di toko itu. Hanya toko yang tersambung dan kirim stoknya menyala yang ikut dibagi.
      </Card>

      <div className="grid gap-4 xl:grid-cols-3">
        <Card className="overflow-hidden xl:col-span-2" data-allocation-accounts>
          <div className="p-4 pb-2 sm:p-5 sm:pb-2">
            <CardTitle title="Jatah bawaan tiap toko (semua SKU)" />
          </div>
          {data.accounts.length === 0 ? (
            <p className="px-4 pb-4 text-sm text-stone-500 sm:px-5">Belum ada toko terhubung.</p>
          ) : (
            <DataTable rows={data.accounts} columns={accountColumns} rowKey={(a) => a.id} caption="Jatah bawaan tiap toko" />
          )}
        </Card>

        <Card className="p-4 sm:p-5" data-allocation-remainder>
          <CardTitle title="Sisa yang tidak dijatahkan" description='Untuk toko yang memakai "Ikut sisa".' />
          {data.canUpdate ? (
            <RemainderForm key={data.remainder} remainder={data.remainder} labels={data.remainderLabels} />
          ) : (
            <p className="mt-3 text-sm">{data.remainderLabels[data.remainder]}</p>
          )}
        </Card>
      </div>

      <Card className="overflow-hidden" data-allocation-overrides>
        <div className="p-4 sm:p-5">
          <CardTitle title="Jatah per SKU" description="Mengalahkan jatah bawaan toko untuk SKU itu. Paket tidak bisa diberi jatah sendiri." />
          {data.canUpdate && data.accounts.length > 0 ? <OverrideForm accounts={data.accounts} /> : null}
          {data.overrides.length === 0 ? <p className="mt-3 text-sm text-stone-500">Belum ada jatah per SKU.</p> : null}
        </div>
        {data.overrides.length > 0 ? <DataTable rows={data.overrides} columns={overrideColumns} rowKey={(o) => o.id} caption="Jatah per SKU" /> : null}
      </Card>

      <PreviewCard key={query.sku ?? ""} data={data} />
    </div>
  );
}

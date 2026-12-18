"use client";

import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { ErrorState, Skeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDateTime, formatNumber } from "@/lib/format";
import type { ValidationErrors } from "@/lib/types";
import { cn } from "@/lib/utils";
import { CardTitle, rupiah } from "./shared";

/** Satu baris hitungan OrderProfitCalculator::forOrder (HPP/laba hanya bila berizin). */
export interface ProfitRow {
  revenue: number | null;
  fee: number;
  shipping: number;
  voucher: number;
  other: number;
  cost?: number | null;
  profit?: number | null;
  margin?: number | null;
  source: string;
  fee_estimated: boolean;
  missing_cost: boolean;
  settlement: number | null;
  payout: number | null;
  received: number | null;
}

export interface ProfitOrder {
  id: number;
  channel_account_id: number;
  external_order_id: string;
  status?: string;
  ordered_at: string | null;
  finance_synced_at?: string | null;
  finance_error?: string | null;
  manual_updated_at?: string | null;
  account?: { id: number; name: string; channel?: string } | null;
  items?: Array<{
    id: number;
    name: string | null;
    external_sku: string | null;
    quantity: number;
    unit_price: string | number | null;
    discount_amount: string | number | null;
    unit_cost?: string | number | null;
    product?: { id: number; sku: string; name: string } | null;
  }>;
}

export interface ProfitShow {
  order: ProfitOrder;
  row: ProfitRow;
  canViewCost: boolean;
  canUpdate: boolean;
  sourceLabels: Record<string, string>;
  manual: {
    fee: string | number | null;
    shipping: string | number | null;
    voucher: string | number | null;
    other: string | number | null;
    note: string | null;
  };
}

export function SourceBadge({ source, labels }: { source: string; labels: Record<string, string> }) {
  return <Badge tone={source === "estimate" ? "warning" : source === "payout" ? "success" : "neutral"}>{labels[source] ?? source}</Badge>;
}

const plain = (value: string | number | null) => (value === null || value === undefined ? "" : String(Number(value)));

function ManualForm({ id, manual }: { id: number; manual: ProfitShow["manual"] }) {
  const [values, setValues] = useState({
    manual_fee_amount: plain(manual.fee),
    manual_shipping_cost: plain(manual.shipping),
    manual_voucher_amount: plain(manual.voucher),
    manual_other_cost: plain(manual.other),
    manual_note: manual.note ?? "",
  });
  const [errors, setErrors] = useState<ValidationErrors>({});
  const save = useAdminAction({ followRedirect: false });
  const set = (key: keyof typeof values, value: string) => setValues((prev) => ({ ...prev, [key]: value }));
  const err = (key: string) => errors[key]?.[0];

  const submit = (event: FormEvent) => {
    event.preventDefault();
    setErrors({});
    save.mutate({ method: "PUT", path: `/admin/channels/profit/${id}`, body: values }, { onError: (e) => (e.isValidation ? setErrors(e.errors) : undefined) });
  };

  return (
    <form onSubmit={submit} className="mt-3 space-y-3">
      <Field label="Potongan marketplace" error={err("manual_fee_amount")}>
        <MoneyInput value={values.manual_fee_amount} onValueChange={(raw) => set("manual_fee_amount", raw)} />
      </Field>
      <Field label="Ongkir ditanggung penjual" error={err("manual_shipping_cost")}>
        <MoneyInput value={values.manual_shipping_cost} onValueChange={(raw) => set("manual_shipping_cost", raw)} />
      </Field>
      <Field label="Voucher ditanggung penjual" error={err("manual_voucher_amount")}>
        <MoneyInput value={values.manual_voucher_amount} onValueChange={(raw) => set("manual_voucher_amount", raw)} />
      </Field>
      <Field label="Biaya lain" error={err("manual_other_cost")}>
        <MoneyInput allowNegative value={values.manual_other_cost} onValueChange={(raw) => set("manual_other_cost", raw)} />
      </Field>
      <Field label="Catatan" error={err("manual_note")}>
        <Input maxLength={255} value={values.manual_note} onChange={(e) => set("manual_note", e.target.value)} />
      </Field>
      <Button type="submit" variant="primary" size="sm" loading={save.isPending}>
        <Icons.check /> Simpan
      </Button>
    </form>
  );
}

function Line({ label, value, strong, ...rest }: { label: string; value: string; strong?: boolean } & Record<`data-${string}`, string | boolean>) {
  return (
    <div className={cn("flex items-baseline justify-between gap-3 py-1.5", strong && "border-t border-line pt-2.5 font-semibold text-ink")}>
      <dt className={strong ? undefined : "text-stone-500"}>{label}</dt>
      <dd className="tabular" {...rest}>
        {value}
      </dd>
    </div>
  );
}

/**
 * Rincian laba satu pesanan marketplace + isian manual. Dipakai di Sheet
 * daftar laba dan di halaman /channels/profit/detail.
 */
export function ProfitDetail({ id, variant = "sheet" }: { id: string | number; variant?: "sheet" | "page" }) {
  const { data, isLoading, error, refetch } = useAdminPage<ProfitShow>(`/admin/channels/profit/${id}`);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-3">
        <Skeleton className="h-40" />
        <Skeleton className="h-32" />
      </div>
    );
  }

  const { order, row, canViewCost, canUpdate, sourceLabels, manual } = data;
  const items = order.items ?? [];
  const page = variant === "page";

  const itemColumns: Column<NonNullable<ProfitOrder["items"]>[number]>[] = [
    {
      key: "name",
      header: "Barang",
      primary: true,
      cell: (item) => (
        <div className="min-w-0">
          <p className="font-medium text-ink">{item.product?.sku ?? item.external_sku ?? "—"}</p>
          <p className="text-xs text-stone-500">{item.name}</p>
        </div>
      ),
    },
    { key: "qty", header: "Jumlah", align: "right", cell: (item) => formatNumber(item.quantity) },
    { key: "price", header: "Harga", align: "right", cell: (item) => rupiah(item.unit_price) },
    { key: "discount", header: "Diskon", align: "right", cell: (item) => rupiah(item.discount_amount) },
    ...(canViewCost
      ? [
          {
            key: "unit_cost",
            header: "HPP satuan",
            align: "right",
            cell: (item: NonNullable<ProfitOrder["items"]>[number]) => (item.unit_cost === null || item.unit_cost === undefined ? "Kosong" : rupiah(item.unit_cost)),
          } satisfies Column<NonNullable<ProfitOrder["items"]>[number]>,
        ]
      : []),
  ];

  return (
    <div className="space-y-4">
      {!page ? (
        <p className="text-sm text-stone-500">
          {order.account?.name ?? "-"} · {order.ordered_at ? formatDateTime(order.ordered_at) : "-"}
        </p>
      ) : null}

      <div className={cn("grid gap-4", page && "xl:grid-cols-3")}>
        <Card className={cn("p-4 sm:p-5", page && "xl:col-span-2")} data-profit-breakdown>
          <CardTitle title="Rincian" aside={<SourceBadge source={row.source} labels={sourceLabels} />} />
          <dl className="mt-3 text-sm">
            <Line label="Penjualan" value={rupiah(row.revenue)} />
            <Line label={`Potongan marketplace${row.fee_estimated ? " (perkiraan)" : ""}`} value={`− ${rupiah(row.fee)}`} />
            <Line label="Ongkir ditanggung penjual" value={`− ${rupiah(row.shipping)}`} />
            <Line label="Voucher penjual" value={`− ${rupiah(row.voucher)}`} />
            <Line label="Biaya lain" value={`− ${rupiah(row.other)}`} />
            {canViewCost ? (
              <>
                <Line label="HPP" value={`− ${row.missing_cost ? "HPP kosong" : rupiah(row.cost)}`} data-profit-cost />
                <Line label="Laba" value={rupiah(row.profit)} strong data-profit-value />
              </>
            ) : null}
            {row.settlement !== null ? <Line label="Dana seharusnya (rincian dana pesanan)" value={rupiah(row.settlement)} /> : null}
            {row.payout !== null ? <Line label="Dana cair (Rekonsiliasi Dana)" value={rupiah(row.payout)} /> : null}
          </dl>
          <p className="mt-3 text-xs text-stone-500">
            Sumber: {sourceLabels[row.source] ?? row.source}
            {order.finance_synced_at ? ` · data marketplace diambil ${formatDateTime(order.finance_synced_at)}` : null}
            {order.finance_error ? <span className="text-red-700"> · gagal ambil: {order.finance_error}</span> : null}
          </p>
        </Card>

        <Card className="p-4 sm:p-5" data-profit-manual>
          <CardTitle
            title="Isian manual"
            description="Isi bila data marketplace belum ada atau salah. Isian manual mengalahkan data marketplace; kosongkan untuk kembali ke data marketplace."
          />
          {canUpdate ? (
            <ManualForm key={`${order.id}-${order.manual_updated_at ?? ""}`} id={order.id} manual={manual} />
          ) : (
            <dl className="mt-3 text-sm">
              <Line label="Potongan" value={rupiah(manual.fee)} />
              <Line label="Ongkir" value={rupiah(manual.shipping)} />
              <Line label="Voucher" value={rupiah(manual.voucher)} />
              <Line label="Biaya lain" value={rupiah(manual.other)} />
              {manual.note ? <Line label="Catatan" value={manual.note} /> : null}
            </dl>
          )}
          {order.manual_updated_at ? <p className="mt-2 text-xs text-stone-500">Terakhir diubah {formatDateTime(order.manual_updated_at)}</p> : null}
        </Card>
      </div>

      <Card className="overflow-hidden" data-profit-items>
        <div className="p-4 pb-2 sm:p-5 sm:pb-2">
          <CardTitle title="Barang" />
        </div>
        <DataTable rows={items} columns={itemColumns} rowKey={(item) => item.id} caption={`Barang pesanan ${order.external_order_id}`} dense />
      </Card>
    </div>
  );
}

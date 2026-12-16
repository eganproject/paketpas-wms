"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { ProfitDetail, SourceBadge, type ProfitOrder, type ProfitRow } from "@/components/channels/profit-detail";
import { AccountSelect, CardTitle, rupiah, type ChannelAccountRow } from "@/components/channels/shared";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { MeterRow } from "@/components/ui/charts";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { FilterChips } from "@/components/ui/filters";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber, todayIso } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface Totals {
  orders: number;
  revenue: number;
  fee: number;
  shipping: number;
  other: number;
  cost?: number;
  profit?: number;
  missing_cost: number;
  estimated: number;
}

interface ProfitIndex {
  orders: Paginated<ProfitOrder>;
  rows: Record<string, ProfitRow> | [];
  total: Totals;
  byAccount: Array<Totals & { id: number; name: string }>;
  accounts: Array<Pick<ChannelAccountRow, "id" | "name">>;
  from: string;
  to: string;
  accountId: string | number | null;
  canViewCost: boolean;
  sourceLabels: Record<string, string>;
}

const COLORS = ["#f59e0b", "#0ea5e9", "#8b5cf6", "#10b981", "#f43f5e", "#64748b"];

/** Tanggal (YYYY-MM-DD) dari string ISO yang membawa offset Asia/Jakarta. */
const dateOnly = (value: string | null | undefined) => (value ? value.slice(0, 10) : "");

function shiftDays(iso: string, days: number): string {
  const d = new Date(`${iso}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

function PeriodFilter({ from, to, onApply }: { from: string; to: string; onApply: (from: string, to: string) => void }) {
  const [values, setValues] = useState({ from, to });
  return (
    <form
      className="flex flex-wrap items-end gap-2"
      data-profit-filter
      onSubmit={(event) => {
        event.preventDefault();
        onApply(values.from, values.to);
      }}
    >
      <Field label="Dari" className="w-40">
        <Input type="date" value={values.from} onChange={(e) => setValues((v) => ({ ...v, from: e.target.value }))} />
      </Field>
      <Field label="Sampai" className="w-40">
        <Input type="date" value={values.to} onChange={(e) => setValues((v) => ({ ...v, to: e.target.value }))} />
      </Field>
      <Button type="submit" variant="secondary" size="sm" className="h-10">
        <Icons.search /> Tampilkan
      </Button>
    </form>
  );
}

export default function ChannelProfitPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<ProfitIndex>("/admin/channels/profit", query);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const { total, canViewCost, sourceLabels } = data;
  const rows = Array.isArray(data.rows) ? {} : data.rows;
  const from = dateOnly(data.from);
  const to = dateOnly(data.to);
  const today = todayIso();
  const presets = [
    { value: "7", label: "7 hari", from: shiftDays(today, -6) },
    { value: "30", label: "30 hari", from: shiftDays(today, -29) },
    { value: "90", label: "90 hari", from: shiftDays(today, -89) },
    { value: "month", label: "Bulan ini", from: `${today.slice(0, 8)}01` },
  ];
  const activePreset = to === today ? (presets.find((p) => p.from === from)?.value ?? "") : "";
  const openOrder = data.orders.data.find((o) => String(o.id) === open);
  const maxRevenue = Math.max(0, ...data.byAccount.map((sum) => Number(sum.revenue) || 0));

  const columns: Column<ProfitOrder>[] = [
    {
      key: "order",
      header: "Pesanan",
      primary: true,
      cell: (o) => (
        <div className="min-w-0">
          <p className="font-medium text-ink">{o.external_order_id}</p>
          <p className="text-xs text-stone-500">{o.ordered_at ? formatDateTime(o.ordered_at) : "-"}</p>
        </div>
      ),
    },
    { key: "account", header: "Toko", hideOnMobile: true, cell: (o) => o.account?.name ?? "-" },
    { key: "revenue", header: "Penjualan", align: "right", cell: (o) => rupiah(rows[o.id]?.revenue) },
    {
      key: "fee",
      header: "Potongan",
      align: "right",
      hideOnMobile: true,
      cell: (o) => (
        <>
          {rupiah(rows[o.id]?.fee)}
          {rows[o.id]?.fee_estimated ? (
            <span className="text-amber-700" title="Potongan perkiraan">
              *
            </span>
          ) : null}
        </>
      ),
    },
    { key: "shipping", header: "Ongkir", align: "right", hideOnMobile: true, cell: (o) => rupiah(rows[o.id]?.shipping) },
    { key: "other", header: "Biaya lain", align: "right", hideOnMobile: true, cell: (o) => rupiah(rows[o.id]?.other) },
    ...(canViewCost
      ? ([
          { key: "cost", header: "HPP", align: "right", hideOnMobile: true, cell: (o) => (rows[o.id]?.missing_cost ? "HPP kosong" : rupiah(rows[o.id]?.cost)) },
          { key: "profit", header: "Laba", align: "right", cell: (o) => <span className="font-semibold text-ink">{rupiah(rows[o.id]?.profit)}</span> },
        ] satisfies Column<ProfitOrder>[])
      : []),
    { key: "source", header: "Sumber", cell: (o) => (rows[o.id] ? <SourceBadge source={rows[o.id].source} labels={sourceLabels} /> : null) },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Laba per Pesanan Marketplace"
        summary="Harga jual dikurangi potongan marketplace, ongkir yang ditanggung penjual, biaya lain dan HPP barang (paket dihitung dari isinya)."
      />

      <Card className="space-y-3 p-3 sm:p-4">
        <FilterChips
          label="Periode cepat"
          value={activePreset}
          onChange={(value) => {
            const preset = presets.find((p) => p.value === value);
            if (preset) update({ from: preset.from, to: today });
          }}
          chips={presets.map((p) => ({ value: p.value, label: p.label }))}
        />
        <div className="flex flex-wrap items-end gap-2">
          <PeriodFilter key={`${from}-${to}`} from={from} to={to} onApply={(nextFrom, nextTo) => update({ from: nextFrom, to: nextTo })} />
          <Field label="Toko" className="w-full sm:w-56">
            <AccountSelect accounts={data.accounts} value={get("account")} onChange={(account) => update({ account })} />
          </Field>
        </div>
      </Card>

      <StatGrid>
        <StatCard label="Pesanan" value={formatNumber(total.orders)} icon={<Icons.package />} />
        <StatCard label="Penjualan" value={rupiah(total.revenue)} icon={<Icons.chart />} />
        <StatCard label="Potongan + ongkir" value={rupiah(Number(total.fee) + Number(total.shipping))} icon={<Icons.layers />} />
        {canViewCost ? (
          <StatCard
            label="Laba"
            value={<span data-profit-total>{rupiah(total.profit)}</span>}
            tone={Number(total.profit) < 0 ? "danger" : "brand"}
            hint={total.missing_cost ? `${formatNumber(total.missing_cost)} pesanan tanpa HPP tidak dihitung` : `HPP ${rupiah(total.cost)}`}
            icon={<Icons.trendingUp />}
          />
        ) : null}
      </StatGrid>

      {total.estimated ? (
        <p className="text-[13px] text-amber-700">
          {formatNumber(total.estimated)} pesanan belum punya data keuangan dari marketplace; potongannya perkiraan dari persen di Ringkasan Bisnis.
        </p>
      ) : null}

      {data.byAccount.length > 0 ? (
        <Card className="overflow-hidden" data-profit-by-account>
          <div className="space-y-3 p-4 sm:p-5">
            <CardTitle title="Ringkasan per toko" description="Bagian penjualan tiap toko pada periode ini." />
            <div className="space-y-2">
              {data.byAccount.map((sum, index) => (
                <MeterRow key={sum.id} label={sum.name} value={Number(sum.revenue) || 0} max={maxRevenue} color={COLORS[index % COLORS.length]} />
              ))}
            </div>
          </div>
          <DataTable
            rows={data.byAccount}
            rowKey={(sum) => sum.id}
            caption="Ringkasan laba per toko"
            dense
            columns={[
              { key: "name", header: "Toko", primary: true, cell: (sum) => <span className="font-medium text-ink">{sum.name}</span> },
              { key: "orders", header: "Pesanan", align: "right", cell: (sum) => formatNumber(sum.orders) },
              { key: "revenue", header: "Penjualan", align: "right", cell: (sum) => rupiah(sum.revenue) },
              { key: "fee", header: "Potongan", align: "right", cell: (sum) => rupiah(sum.fee) },
              { key: "shipping", header: "Ongkir", align: "right", cell: (sum) => rupiah(sum.shipping) },
              { key: "other", header: "Biaya lain", align: "right", cell: (sum) => rupiah(sum.other) },
              ...(canViewCost
                ? ([
                    { key: "cost", header: "HPP", align: "right", cell: (sum) => rupiah(sum.cost) },
                    { key: "profit", header: "Laba", align: "right", cell: (sum) => <span className="font-semibold text-ink">{rupiah(sum.profit)}</span> },
                  ] satisfies Column<Totals & { id: number; name: string }>[])
                : []),
            ]}
          />
        </Card>
      ) : null}

      <Card className="overflow-hidden" data-profit-orders>
        {data.orders.data.length === 0 ? (
          <EmptyState icon={Icons.chart} title="Belum ada pesanan" description="Tidak ada pesanan marketplace pada periode ini." />
        ) : (
          <>
            <DataTable
              rows={data.orders.data}
              columns={columns}
              rowKey={(o) => o.id}
              onRowClick={(o) => update({ buka: o.id }, { resetPage: false, replace: false })}
              activeKey={open ? Number(open) : null}
              caption="Laba per pesanan"
            />
            <p className="px-4 pt-2 text-xs text-stone-500">* potongan perkiraan</p>
            <Pagination meta={data.orders.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="pesanan" />
          </>
        )}
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? update({ buka: null }, { resetPage: false, replace: false }) : undefined)}
        title={openOrder ? `Laba Pesanan ${openOrder.external_order_id}` : "Laba pesanan"}
        breadcrumb={
          <>
            Laba per pesanan <span className="text-stone-300">/</span> <span className="text-ink">{openOrder?.external_order_id ?? `#${open}`}</span>
          </>
        }
        onExpand={open ? () => router.push(`/channels/profit/detail?id=${open}`) : undefined}
        wide
      >
        {open ? <ProfitDetail id={open} /> : null}
      </Sheet>
    </div>
  );
}

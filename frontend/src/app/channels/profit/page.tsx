"use client";

import { useRouter } from "next/navigation";
import { Icons } from "@/components/icons";
import { ProfitDetail, SourceBadge, type ProfitOrder, type ProfitRow } from "@/components/channels/profit-detail";
import { AccountSelect, CardTitle, rupiah, type ChannelAccountRow } from "@/components/channels/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { MeterRow } from "@/components/ui/charts";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { FilterChips } from "@/components/ui/filters";
import { RangeField } from "@/components/orders/date-range-filter";
import { DateRangePicker, shiftDate, standardPresets } from "@/components/ui/date-picker";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { Tabs } from "@/components/ui/tabs";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDateTime, formatNumber, todayIso } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface Totals {
  orders: number;
  revenue: number;
  fee: number;
  shipping: number;
  voucher: number;
  other: number;
  cost?: number;
  profit?: number;
  loss_orders?: number;
  missing_cost: number;
  estimated: number;
  paid_out: number;
}

/** Ringkasan laba satu SKU (ProfitReport); laba/HPP hanya bila berizin. */
interface SkuSummary {
  key: string;
  product_id: number | null;
  sku: string;
  name: string | null;
  mapped: boolean;
  orders: number;
  units: number;
  revenue: number;
  fee: number;
  shipping: number;
  voucher: number;
  other: number;
  cost?: number;
  profit?: number;
  margin?: number | null;
  profit_per_unit?: number | null;
  loss_orders?: number;
  missing_cost_units: number;
}

interface ProfitIndex {
  orders: Paginated<ProfitOrder>;
  rows: Record<string, ProfitRow> | [];
  total: Totals;
  byAccount: Array<Totals & { id: number; name: string }>;
  bySku: SkuSummary[];
  skuCount: number;
  lossSkuCount: number | null;
  laba: string | null;
  labaFilters: Record<string, string>;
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
    { key: "voucher", header: "Voucher", align: "right", hideOnMobile: true, cell: (o) => rupiah(rows[o.id]?.voucher) },
    { key: "other", header: "Biaya lain", align: "right", hideOnMobile: true, cell: (o) => rupiah(rows[o.id]?.other) },
    ...(canViewCost
      ? ([
          { key: "cost", header: "HPP", align: "right", hideOnMobile: true, cell: (o) => (rows[o.id]?.missing_cost ? "HPP kosong" : rupiah(rows[o.id]?.cost)) },
          { key: "profit", header: "Laba", align: "right", cell: (o) => <ProfitValue value={rows[o.id]?.profit} /> },
        ] satisfies Column<ProfitOrder>[])
      : []),
    { key: "source", header: "Sumber", cell: (o) => (rows[o.id] ? <SourceBadge source={rows[o.id].source} labels={sourceLabels} /> : null) },
  ];

  const tab = get("tab") || "pesanan";
  const labaChips = [
    { value: "", label: "Semua", count: total.orders },
    ...Object.entries(data.labaFilters).map(([value, label]) => ({
      value,
      label,
      count: value === "rugi" ? (total.loss_orders ?? null) : value === "tanpa_hpp" ? total.missing_cost : null,
    })),
  ];

  const skuColumns: Column<SkuSummary>[] = [
    {
      key: "sku",
      header: "Barang",
      primary: true,
      cell: (s) => (
        <div className="min-w-0">
          <p className="font-medium text-ink">
            {s.sku}
            {!s.mapped ? (
              <Badge tone="warning" className="ml-1.5">
                Belum dipetakan
              </Badge>
            ) : null}
          </p>
          <p className="truncate text-xs text-stone-500">{s.name ?? "-"}</p>
        </div>
      ),
    },
    { key: "units", header: "Unit", align: "right", cell: (s) => formatNumber(s.units) },
    { key: "revenue", header: "Penjualan", align: "right", cell: (s) => rupiah(s.revenue) },
    {
      key: "deductions",
      header: "Potongan + ongkir + voucher",
      align: "right",
      hideOnMobile: true,
      cell: (s) => rupiah(Number(s.fee) + Number(s.shipping) + Number(s.voucher) + Number(s.other)),
    },
    ...(canViewCost
      ? ([
          { key: "cost", header: "HPP", align: "right", hideOnMobile: true, cell: (s) => rupiah(s.cost) },
          {
            key: "profit",
            header: "Laba",
            align: "right",
            cell: (s) => (s.missing_cost_units === s.units ? <span className="text-stone-500">HPP kosong</span> : <ProfitValue value={s.profit} />),
          },
          { key: "margin", header: "Margin", align: "right", hideOnMobile: true, cell: (s) => (s.margin === null || s.margin === undefined ? "-" : `${s.margin}%`) },
          {
            key: "per_unit",
            header: "Laba/unit",
            align: "right",
            hideOnMobile: true,
            cell: (s) => (s.profit_per_unit === null || s.profit_per_unit === undefined ? "-" : <ProfitValue value={s.profit_per_unit} />),
          },
          {
            key: "loss",
            header: "Pesanan rugi",
            align: "right",
            hideOnMobile: true,
            cell: (s) => (s.loss_orders ? <span className="font-medium text-red-600">{formatNumber(s.loss_orders)}</span> : "0"),
          },
        ] satisfies Column<SkuSummary>[])
      : []),
  ];

  const ordersTab = (
    <Card className="overflow-hidden" data-profit-orders>
      {canViewCost ? (
        <div className="border-b border-line p-3 sm:px-4">
          <FilterChips label="Laba" chips={labaChips} value={get("laba")} onChange={(laba) => update({ laba })} />
        </div>
      ) : null}
      {data.orders.data.length === 0 ? (
        <EmptyState icon={Icons.chart} title="Belum ada pesanan" description="Tidak ada pesanan marketplace pada saringan ini." />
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
  );

  const skuTab = (
    <Card className="overflow-hidden" data-profit-by-sku>
      <div className="p-4 pb-2 sm:p-5 sm:pb-2">
        <CardTitle
          title="Laba per SKU"
          description={
            canViewCost
              ? "Potongan, ongkir, voucher, dan biaya lain tiap pesanan dibagi ke barangnya menurut porsi penjualan. Yang paling rugi di atas."
              : "Penjualan per barang, terbesar di atas."
          }
        />
        {data.skuCount > data.bySku.length ? (
          <p className="mt-1 text-xs text-stone-500">
            Menampilkan {formatNumber(data.bySku.length)} dari {formatNumber(data.skuCount)} SKU. Daftar lengkap ada di Unduh Excel.
          </p>
        ) : null}
      </div>
      {data.bySku.length === 0 ? (
        <EmptyState icon={Icons.package} title="Belum ada barang terjual" description="Tidak ada pesanan marketplace pada periode ini." />
      ) : (
        <DataTable rows={data.bySku} columns={skuColumns} rowKey={(s) => s.key} caption="Laba per SKU" dense />
      )}
    </Card>
  );

  const accountTab = (
    <Card className="overflow-hidden" data-profit-by-account>
      {data.byAccount.length === 0 ? (
        <EmptyState icon={Icons.store} title="Belum ada toko" description="Tidak ada pesanan marketplace pada periode ini." />
      ) : (
        <>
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
              { key: "fee", header: "Potongan", align: "right", hideOnMobile: true, cell: (sum) => rupiah(sum.fee) },
              { key: "shipping", header: "Ongkir", align: "right", hideOnMobile: true, cell: (sum) => rupiah(sum.shipping) },
              { key: "voucher", header: "Voucher", align: "right", hideOnMobile: true, cell: (sum) => rupiah(sum.voucher) },
              { key: "other", header: "Biaya lain", align: "right", hideOnMobile: true, cell: (sum) => rupiah(sum.other) },
              ...(canViewCost
                ? ([
                    { key: "cost", header: "HPP", align: "right", hideOnMobile: true, cell: (sum) => rupiah(sum.cost) },
                    { key: "profit", header: "Laba", align: "right", cell: (sum) => <ProfitValue value={sum.profit} /> },
                    { key: "loss", header: "Pesanan rugi", align: "right", hideOnMobile: true, cell: (sum) => formatNumber(sum.loss_orders ?? 0) },
                  ] satisfies Column<Totals & { id: number; name: string }>[])
                : []),
            ]}
          />
        </>
      )}
    </Card>
  );

  return (
    <div className="space-y-5">
      <PageHeader
        title="Laba per Pesanan Marketplace"
        summary="Harga jual dikurangi potongan marketplace, ongkir yang ditanggung penjual, voucher penjual, biaya lain dan HPP barang (paket dihitung dari isinya). Bila dana sudah cair, laba = dana cair − HPP."
        actions={
          <Button asChild variant="secondary">
            <a href={buildUrl("/admin/channels/profit/export", query)} download>
              <Icons.download /> Unduh Excel
            </a>
          </Button>
        }
      />

      <Card className="space-y-3 p-3 sm:p-4">
        <div className="flex flex-wrap items-end gap-2">
          <RangeField label="Periode pesanan" className="w-full sm:w-auto">
            <DateRangePicker
              label="Periode pesanan"
              from={from}
              to={to}
              presets={[
                ...standardPresets({ allowAll: false }),
                { key: "90", label: "90 hari terakhir", from: shiftDate(todayIso(), -89), to: todayIso() },
              ]}
              onChange={(next) => update({ from: next.from, to: next.to })}
            />
          </RangeField>
          <Field label="Toko" className="w-full sm:w-56">
            <AccountSelect accounts={data.accounts} value={get("account")} onChange={(account) => update({ account })} />
          </Field>
        </div>
      </Card>

      <StatGrid>
        <StatCard label="Pesanan" value={formatNumber(total.orders)} hint={total.paid_out ? `${formatNumber(total.paid_out)} sudah cair` : undefined} icon={<Icons.package />} />
        <StatCard label="Penjualan" value={rupiah(total.revenue)} icon={<Icons.chart />} />
        <StatCard
          label="Potongan + ongkir + voucher"
          value={rupiah(Number(total.fee) + Number(total.shipping) + Number(total.voucher))}
          hint={Number(total.other) ? `Biaya lain ${rupiah(total.other)}` : undefined}
          icon={<Icons.layers />}
        />
        {canViewCost ? (
          <StatCard
            label="Laba"
            value={<span data-profit-total>{rupiah(total.profit)}</span>}
            tone={Number(total.profit) < 0 ? "danger" : "brand"}
            hint={
              total.missing_cost
                ? `${formatNumber(total.missing_cost)} pesanan tanpa HPP tidak dihitung`
                : total.loss_orders
                  ? `${formatNumber(total.loss_orders)} pesanan rugi · ${formatNumber(data.lossSkuCount ?? 0)} SKU rugi`
                  : `HPP ${rupiah(total.cost)}`
            }
            icon={<Icons.trendingUp />}
          />
        ) : null}
      </StatGrid>

      {total.estimated ? (
        <p className="text-[13px] text-amber-700">
          {formatNumber(total.estimated)} pesanan belum punya data keuangan dari marketplace; potongannya perkiraan dari persen di Ringkasan Bisnis.
        </p>
      ) : null}

      <Tabs
        value={tab}
        onValueChange={(value) => update({ tab: value === "pesanan" ? null : value }, { resetPage: false })}
        tabs={[
          { value: "pesanan", label: "Per pesanan", content: ordersTab },
          { value: "sku", label: `Per SKU (${formatNumber(data.skuCount)})`, content: skuTab },
          { value: "toko", label: "Per toko", content: accountTab },
        ]}
      />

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

/** Angka laba; merah bila rugi. */
function ProfitValue({ value }: { value: number | null | undefined }) {
  return <span className={Number(value) < 0 ? "font-semibold text-red-600" : "font-semibold text-ink"}>{rupiah(value)}</span>;
}

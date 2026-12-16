"use client";

import Link from "next/link";
import { useEffect, useMemo, useState } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Bars } from "@/components/ui/charts";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Alert, EmptyState } from "@/components/ui/feedback";
import { Input } from "@/components/ui/input";
import { Pagination } from "@/components/ui/pagination";
import { StatCard } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { linkHref } from "@/lib/routes";
import { cn } from "@/lib/utils";
import { n, pct, rp, sortProps, TableCard, type OwnerProduct, type Paginated, type TabProps } from "./shared";

/* ------------------------------------------------------------ penjualan --- */

interface SalesPeriod {
  key: string;
  label: string;
  orders: number;
  units: number;
  revenue: number;
  cancelled: number;
  manual_orders: number;
  manual_units: number;
  manual_revenue: number;
}

export interface SalesData {
  periods: SalesPeriod[];
  stores: Array<{ marketplace: string; store: string; orders: number; units: number; revenue: number }>;
  totals: {
    orders: number;
    units: number;
    revenue: number;
    average: number;
    cancelled: number;
    cancel_rate: number | null;
    manual_orders: number;
    manual_units: number;
    manual_revenue: number;
    total_revenue: number;
    priced_lines: number;
    lines: number;
  };
}

export function SalesTab({ data, periodLabel, rangeLabel }: TabProps<SalesData> & { periodLabel: string; rangeLabel: string }) {
  const t = data.totals;
  const coverage = t.lines > 0 ? (t.priced_lines / t.lines) * 100 : 0;
  // Periode datang terbaru dulu; grafik membaca dari kiri (terlama) ke kanan, maksimal 31 batang.
  const chart = useMemo(() => [...data.periods].reverse().slice(-31).map((p) => ({ label: p.label, value: p.orders })), [data.periods]);

  const periodColumns: Column<SalesPeriod>[] = [
    { key: "label", header: "Periode", primary: true, cell: (r) => <span className="whitespace-nowrap text-ink">{r.label}</span> },
    { key: "orders", header: "Pesanan", align: "right", cell: (r) => <span className="font-semibold tabular">{n(r.orders)}</span> },
    { key: "units", header: "Unit", align: "right", cell: (r) => <span className="text-stone-600 tabular">{n(r.units)}</span> },
    { key: "revenue", header: "Omzet", align: "right", cell: (r) => <span className="whitespace-nowrap text-ink tabular">{rp(r.revenue)}</span> },
    { key: "cancelled", header: "Batal", align: "right", cell: (r) => <span className={cn("tabular", r.cancelled ? "text-red-600" : "text-stone-300")}>{r.cancelled ? n(r.cancelled) : "—"}</span> },
    {
      key: "manual",
      header: <span title="Dokumen Penjualan Manual yang disetujui: jumlah dokumen dan Total Harga Jual-nya.">Manual</span>,
      mobileLabel: "Manual",
      align: "right",
      cell: (r) =>
        r.manual_orders ? (
          <span className="whitespace-nowrap text-stone-600 tabular">
            {n(r.manual_orders)}
            {r.manual_revenue > 0 ? <span className="block text-xs text-stone-400">{rp(r.manual_revenue)}</span> : null}
          </span>
        ) : (
          <span className="text-stone-300">—</span>
        ),
    },
  ];

  return (
    <div className="space-y-5">
      <div className="grid grid-cols-2 gap-3 xl:grid-cols-5">
        <StatCard label="Omzet" tone="brand" value={rp(t.total_revenue)} hint={`Marketplace ${rp(t.revenue)} · manual ${rp(t.manual_revenue)}`} icon={<Icons.chart />} />
        <StatCard label="Pesanan Marketplace" value={n(t.orders)} hint="Tidak termasuk yang dibatalkan sebelum dikirim" icon={<Icons.cart />} />
        <StatCard label="Unit Terjual" value={n(t.units)} hint="Dari pesanan marketplace" icon={<Icons.package />} />
        <StatCard label="Dibatalkan" tone={t.cancelled ? "danger" : "neutral"} value={n(t.cancelled)} hint={`${pct(t.cancel_rate)} dari semua pesanan`} icon={<Icons.circleX />} />
        <StatCard label="Penjualan Manual" value={n(t.manual_orders)} hint={`${n(t.manual_units)} unit · ${rp(t.manual_revenue)}`} icon={<Icons.send />} />
      </div>
      <p className="text-xs text-stone-500">
        Omzet marketplace: harga jual setelah diskon dari import TikTok (pesanan yang tidak batal). Penjualan manual: Total Harga Jual di dokumen Penjualan Manual yang disetujui.
      </p>

      {t.lines > 0 && coverage < 100 ? (
        <Alert tone="warning">
          Baru {pct(coverage)} baris barang yang punya harga. Resi yang diimport sebelum harga dibaca belum masuk omzet. Unggah ulang berkas ekspor TikTok-nya di Import Resi untuk melengkapi
          harganya; data lain tidak berubah.
        </Alert>
      ) : null}

      <Card>
        <CardHeader title={`Pesanan ${periodLabel.toLowerCase()}`} action={<span className="text-xs text-stone-500">{rangeLabel}</span>} />
        <CardBody>
          {chart.length ? <Bars data={chart} height={170} valueLabel="Pesanan" color="#f59e0b" /> : <p className="py-8 text-center text-sm text-stone-400">Belum ada pesanan pada periode ini.</p>}
        </CardBody>
      </Card>

      <div className="grid gap-5 xl:grid-cols-5">
        <TableCard title={periodLabel} className="xl:col-span-3">
          <DataTable
            rows={data.periods}
            columns={periodColumns}
            rowKey={(r) => r.key}
            caption={`Penjualan ${periodLabel.toLowerCase()}`}
            dense
            empty={<EmptyState icon={Icons.chart} title="Belum ada penjualan" description="Coba lebarkan periodenya." />}
          />
        </TableCard>
        <TableCard title="Per Toko & Marketplace" className="xl:col-span-2">
          <DataTable
            rows={data.stores}
            rowKey={(r) => `${r.marketplace}|${r.store}`}
            caption="Penjualan per toko dan marketplace"
            dense
            columns={[
              {
                key: "store",
                header: "Toko",
                primary: true,
                cell: (r) => (
                  <div>
                    <p className="font-medium text-ink">{r.marketplace}</p>
                    {r.store !== "" ? <p className="text-xs text-stone-500">{r.store}</p> : null}
                  </div>
                ),
              },
              { key: "orders", header: "Pesanan", align: "right", cell: (r) => <span className="font-semibold tabular">{n(r.orders)}</span> },
              { key: "units", header: "Unit", align: "right", cell: (r) => <span className="text-stone-600 tabular">{n(r.units)}</span> },
              { key: "revenue", header: "Omzet", align: "right", cell: (r) => <span className="whitespace-nowrap tabular">{r.revenue > 0 ? rp(r.revenue) : "—"}</span> },
            ]}
            empty={<EmptyState icon={Icons.store} title="Belum ada penjualan" description="Coba lebarkan periodenya." />}
          />
        </TableCard>
      </div>
    </div>
  );
}

/* ----------------------------------------------------------------- laba --- */

interface ProfitRow {
  product: OwnerProduct;
  units: number;
  revenue: number;
  fee: number;
  unit_cost?: number | null;
  cost?: number | null;
  profit?: number | null;
  margin?: number | null;
}

export interface ProfitData {
  rows: Paginated<ProfitRow>;
  fees: Record<string, number> | never[];
  totals: {
    revenue: number;
    costed_revenue: number;
    fee: number;
    cost?: number;
    profit?: number;
    margin?: number | null;
    missing_cost: number;
    missing_cost_revenue: number;
    unpriced_units: number;
  };
}

function FeesForm({ fees, marketplaces, range }: { fees: Record<string, number>; marketplaces: string[]; range: { from: string | null; to: string | null } }) {
  const list = useMemo(() => Array.from(new Set([...marketplaces, ...Object.keys(fees), "TikTok Shop"])).sort((a, b) => (a < b ? -1 : a > b ? 1 : 0)), [marketplaces, fees]);
  const initial = useMemo(() => Object.fromEntries(list.map((mp) => [mp, fees[mp] !== undefined ? String(fees[mp]) : ""])), [list, fees]);
  const [values, setValues] = useState<Record<string, string>>(initial);
  const [errors, setErrors] = useState<string[]>([]);
  const action = useAdminAction();
  useEffect(() => setValues(initial), [initial]);

  return (
    <form
      className="h-fit"
      onSubmit={(event) => {
        event.preventDefault();
        setErrors([]);
        action.mutate(
          { method: "POST", path: "/admin/reports/ringkasan-bisnis/potongan", body: { fees: values, from: range.from, to: range.to } },
          { onError: (error) => setErrors(Object.entries(error.errors).filter(([key]) => key.startsWith("fees")).flatMap(([, messages]) => messages)) },
        );
      }}
    >
      <Card>
        <CardHeader title="Potongan Marketplace" description="Persen dari omzet yang dipotong marketplace (komisi, biaya layanan, dan sejenisnya)." />
        <CardBody className="space-y-2">
          {list.map((marketplace) => (
            <label key={marketplace} className="flex items-center justify-between gap-3 text-sm">
              <span className="text-stone-700">{marketplace}</span>
              <span className="relative w-28">
                <Input
                  type="number"
                  min={0}
                  max={100}
                  step="0.01"
                  inputMode="decimal"
                  placeholder="0"
                  value={values[marketplace] ?? ""}
                  aria-invalid={errors.length ? true : undefined}
                  onChange={(e) => setValues((current) => ({ ...current, [marketplace]: e.target.value }))}
                  className="pr-7 text-right"
                />
                <span className="pointer-events-none absolute inset-y-0 right-2.5 flex items-center text-xs text-stone-400">%</span>
              </span>
            </label>
          ))}
          {errors.length ? (
            <ul className="space-y-0.5 text-xs text-red-600" role="alert">
              {Array.from(new Set(errors)).map((message) => (
                <li key={message}>{message}</li>
              ))}
            </ul>
          ) : null}
          <Button type="submit" variant="secondary" className="mt-2 w-full" loading={action.isPending}>
            Simpan Potongan
          </Button>
        </CardBody>
      </Card>
    </form>
  );
}

export function ProfitTab({ data, range, get, update, marketplaces }: TabProps<ProfitData> & { marketplaces: string[] }) {
  const { can } = useSession();
  const t = data.totals;
  const fees = Array.isArray(data.fees) ? {} : data.fees;
  // Laba, HPP, dan margin hanya dikirim untuk yang boleh melihat HPP.
  const costHidden = t.profit === undefined;
  const editHref = (product: OwnerProduct) => linkHref(`/admin/products/${product.id}/edit`);

  const columns: Column<ProfitRow>[] = [
    {
      key: "product",
      header: "Barang",
      primary: true,
      cell: (r) => (
        <div className="min-w-0">
          <Link href={editHref(r.product)} className="font-medium text-ink underline-offset-4 hover:underline">
            {r.product.name}
          </Link>
          <p className="font-mono text-xs text-stone-500">
            {r.product.sku}
            {r.unit_cost !== null && r.unit_cost !== undefined ? ` · HPP ${rp(r.unit_cost)}` : ""}
          </p>
        </div>
      ),
    },
    { key: "units", header: "Unit", sortKey: "units", align: "right", cell: (r) => <span className="tabular">{n(r.units)}</span> },
    { key: "revenue", header: "Omzet", sortKey: "revenue", align: "right", cell: (r) => <span className="whitespace-nowrap tabular">{rp(r.revenue)}</span> },
    { key: "fee", header: "Potongan", align: "right", cell: (r) => <span className="whitespace-nowrap text-stone-600 tabular">{r.fee > 0 ? rp(r.fee) : "—"}</span> },
    {
      key: "cost",
      header: "HPP",
      align: "right",
      cell: (r) => <span className="whitespace-nowrap text-stone-600 tabular">{r.cost !== null && r.cost !== undefined ? rp(r.cost) : ""}</span>,
    },
    {
      key: "profit",
      header: "Laba Kotor",
      sortKey: costHidden ? undefined : "profit",
      align: "right",
      cell: (r) =>
        r.profit !== null && r.profit !== undefined ? (
          <span className={cn("whitespace-nowrap font-semibold tabular", r.profit < 0 ? "text-red-600" : "text-ink")}>{rp(r.profit)}</span>
        ) : costHidden ? (
          <span className="text-stone-300">—</span>
        ) : can("products.update") ? (
          <Link href={editHref(r.product)} className="text-xs font-medium text-amber-700 hover:underline">
            Isi HPP
          </Link>
        ) : (
          <span className="text-xs text-amber-700">Belum ada HPP</span>
        ),
    },
    {
      key: "margin",
      header: "Margin",
      sortKey: costHidden ? undefined : "margin",
      align: "right",
      cell: (r) => <span className={cn("tabular", (r.margin ?? 0) < 0 ? "text-red-600" : "text-stone-600")}>{pct(r.margin)}</span>,
    },
  ];

  return (
    <div className="space-y-5">
      <div className="grid grid-cols-2 gap-3 xl:grid-cols-5">
        <StatCard label="Laba Kotor" tone="brand" value={costHidden ? "—" : rp(t.profit)} hint={costHidden ? "Perlu izin melihat HPP" : `Margin ${pct(t.margin)}`} icon={<Icons.trendingUp />} />
        <StatCard label="Omzet Dihitung" value={rp(t.costed_revenue)} hint="Dari barang yang sudah ada HPP-nya" icon={<Icons.chart />} />
        <StatCard label="Total HPP" value={t.cost === undefined ? "—" : rp(t.cost)} icon={<Icons.package />} />
        <StatCard label="Potongan Marketplace" value={rp(t.fee)} hint="Dari persen di bawah" icon={<Icons.store />} />
        <StatCard
          label="Barang Tanpa HPP"
          tone={t.missing_cost ? "warning" : "neutral"}
          value={n(t.missing_cost)}
          hint={t.missing_cost ? `${rp(t.missing_cost_revenue)} omzet belum dihitung` : "Semua sudah ada HPP"}
          href={linkHref("/admin/products")}
          icon={<Icons.warning />}
        />
      </div>
      <p className="text-xs text-stone-500">Laba kotor = omzet dikurangi potongan marketplace dan HPP × unit terjual, dari barang yang sudah punya HPP dan harga jual.</p>

      {t.missing_cost || t.unpriced_units ? (
        <Alert tone="warning">
          {t.missing_cost ? (
            <span className="block">
              {n(t.missing_cost)} barang terjual belum punya HPP, jadi labanya belum dihitung. Isi HPP di menu Barang (form barang atau import Excel kolom &quot;HPP&quot;).
            </span>
          ) : null}
          {t.unpriced_units ? (
            <span className="block">{n(t.unpriced_units)} unit terjual belum punya harga jual karena resinya diimport sebelum harga dibaca. Unggah ulang berkas TikTok-nya untuk melengkapi.</span>
          ) : null}
        </Alert>
      ) : null}

      <div className="grid gap-5 xl:grid-cols-4">
        <FeesForm fees={fees} marketplaces={marketplaces} range={range} />
        <TableCard title="Laba per Barang" className="xl:col-span-3">
          <DataTable
            rows={data.rows.data}
            columns={columns}
            rowKey={(r) => r.product.id}
            caption="Laba per barang"
            dense
            {...sortProps(get, update, "page", { key: "profit", direction: "desc" })}
            empty={<EmptyState icon={Icons.trendingUp} title="Belum ada penjualan berharga" description="Belum ada barang terjual dengan harga jual pada periode ini." />}
          />
          <Pagination meta={data.rows.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="barang" />
        </TableCard>
      </div>
    </div>
  );
}

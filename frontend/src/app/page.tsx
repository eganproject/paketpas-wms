"use client";

import Link from "next/link";
import type { ReactNode } from "react";
import { Can, useSession } from "@/components/session";
import { Icons, NavIcon } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { ActivityTrend, StageBar } from "@/components/dashboard/charts";
import { DateRangeFilter } from "@/components/orders/date-range-filter";
import type { DateRangeValue } from "@/components/orders/types";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatDateTime, formatNumber } from "@/lib/format";
import { adminToApp, linkHref } from "@/lib/routes";
import { cn } from "@/lib/utils";

interface DashboardData {
  stats: {
    products: number;
    stock_units: number;
    low_stock: number;
    damaged_units: number;
    late_returns: number;
    late_return_days: number;
    outbound_pending: number;
    marketplace_pending: number;
    inbound_docs: number;
    outbound_docs: number;
    inbound_units: number;
    outbound_units: number;
  };
  range: DateRangeValue;
  periodLabel: string;
  waybills: Record<string, number>;
  backlog: number;
  lowStockProducts: Array<{ id: number; sku: string; name: string; stock: number; min_stock: number }>;
  movements: Array<{
    id: number;
    quantity: number;
    balance_after: number;
    description: string | null;
    is_incoming: boolean;
    product: { id: number; sku: string; name: string } | null;
  }>;
  couriers: Array<{ courier: string | null; total: number; shipped: number; cancelled: number }>;
  trend?: Array<{ date: string; inbound: number; outbound: number; orders: number }>;
  /** Otomatisasi Pengingat Batas Kirim; null bila mati. */
  sla?: {
    hours: number;
    count: number;
    overdue: number;
    orders: Array<{
      id: number;
      tracking_number: string | null;
      order_number: string | null;
      store: string;
      warehouse: string | null;
      ship_by: string;
      overdue: boolean;
    }>;
  } | null;
  /** Modul Batch & Kedaluwarsa: batch berisi yang sudah/segera kedaluwarsa; null bila mati. */
  expiry?: {
    days: number;
    expired: number;
    near: number;
    lots: Array<{
      id: number;
      lot_code: string;
      expiry_date: string | null;
      days_to_expiry: number | null;
      stock: number;
      product: { id: number; sku: string; name: string; unit: string } | null;
      warehouse: string | null;
    }>;
  } | null;
}

const STAGES: Array<{ key: string; label: string; hint: string; icon: ReactNode; tone: string; bar: string }> = [
  { key: "belum-qc", label: "Belum QC", hint: "Resi atau barangnya belum tuntas discan", icon: <Icons.clock />, tone: "bg-amber-50 text-amber-700", bar: "bg-amber-500" },
  { key: "serah-terima", label: "Sudah QC", hint: "QC selesai, menunggu discan di Serah Terima Paket", icon: <Icons.circleCheck />, tone: "bg-sky-50 text-sky-700", bar: "bg-sky-500" },
  { key: "dikirim", label: "Dikirim", hint: "Sudah discan di Serah Terima Paket, stok sudah berkurang", icon: <Icons.truck />, tone: "bg-emerald-50 text-emerald-700", bar: "bg-emerald-500" },
  { key: "batal", label: "Dibatalkan", hint: "Batal sebelum berangkat — jangan dikirim", icon: <Icons.circleX />, tone: "bg-red-50 text-red-700", bar: "bg-red-400" },
];

const SHORTCUTS = [
  { label: "QC Kemas", icon: Icons.packageCheck, href: "/admin/outbounds/marketplace", can: "outbounds.scan" },
  { label: "Serah Terima Paket", icon: Icons.truck, href: "/admin/outbounds/handover", can: "outbounds.view" },
  { label: "Stasiun Retur", icon: Icons.scan, href: "/admin/returns/marketplace", can: "returns.scan" },
  { label: "Barang", icon: Icons.package, href: "/admin/products", can: "products.view" },
  { label: "Laporan Stok", icon: Icons.chart, href: "/admin/reports/stock", can: "reports.view" },
];

/** Rentang tanggal untuk tautan ke halaman lain (sama dengan DateRange::toQuery). */
function rangeQuery(range: DateRangeValue | undefined): Record<string, string> {
  if (!range || (!range.from && !range.to)) return { range: "semua" };
  return { ...(range.from ? { from: range.from } : {}), ...(range.to ? { to: range.to } : {}) };
}

function navHref(href: string): string {
  const app = adminToApp(href);
  return app ? linkHref(app) : href;
}

function Banner({ href, tone, icon, title, children }: { href: string; tone: "orange" | "red"; icon: ReactNode; title: string; children: ReactNode }) {
  return (
    <Link
      href={href}
      className={cn(
        "flex items-center gap-3 rounded-[var(--radius-card)] px-4 py-3 transition-colors [&>svg]:size-4 [&>svg]:shrink-0",
        tone === "orange" ? "bg-orange-50 text-orange-900 ring-1 ring-orange-200 hover:bg-orange-100" : "bg-red-50 text-red-900 ring-1 ring-red-200 hover:bg-red-100",
      )}
    >
      {icon}
      <div className="min-w-0 flex-1">
        <p className="text-sm font-semibold">{title}</p>
        <p className={cn("mt-0.5 text-xs", tone === "orange" ? "text-orange-800" : "text-red-800")}>{children}</p>
      </div>
      <Icons.chevronRight aria-hidden="true" />
    </Link>
  );
}

/** Pesanan yang batas kirimnya tinggal beberapa jam atau sudah lewat. */
function ShipSlaCard({ sla }: { sla: NonNullable<DashboardData["sla"]> }) {
  return (
    <Card className={cn("overflow-hidden ring-1", sla.overdue > 0 ? "ring-red-200" : "ring-amber-200")}>
      <CardHeader
        title={`${formatNumber(sla.count)} pesanan harus dikirim dalam ${sla.hours} jam`}
        description={sla.overdue > 0 ? `${formatNumber(sla.overdue)} sudah lewat batas kirim marketplace` : "Kirim sebelum batasnya supaya toko tidak kena penalti"}
        action={
          <Button asChild size="sm" variant="secondary">
            <Link href={`${linkHref("/admin/orders")}?deadline=${sla.overdue > 0 ? "overdue" : "today"}`}>
              Buka Pesanan <Icons.chevronRight />
            </Link>
          </Button>
        }
      />
      <ul className="divide-y divide-line">
        {sla.orders.map((order) => (
          <li key={order.id} className="flex items-center gap-3 px-5 py-2.5 text-sm">
            <span className={cn("w-28 shrink-0 font-semibold tabular-nums", order.overdue ? "text-red-700" : "text-amber-700")}>
              {formatDateTime(order.ship_by)}
            </span>
            <div className="min-w-0 flex-1">
              <p className="truncate font-mono text-ink">{order.tracking_number ?? order.order_number ?? "-"}</p>
              <p className="truncate text-xs text-stone-500">
                {[order.store, order.warehouse].filter(Boolean).join(" · ") || "-"}
              </p>
            </div>
            {order.overdue ? <span className="rounded-full bg-red-50 px-2 py-0.5 text-xs font-medium text-red-700">Lewat</span> : null}
          </li>
        ))}
      </ul>
    </Card>
  );
}

function ExpiryCard({ expiry }: { expiry: NonNullable<DashboardData["expiry"]> }) {
  return (
    <Card className={cn("overflow-hidden ring-1", expiry.expired > 0 ? "ring-red-200" : "ring-amber-200")}>
      <CardHeader
        title={
          expiry.expired > 0
            ? `${formatNumber(expiry.expired)} batch sudah kedaluwarsa`
            : `${formatNumber(expiry.near)} batch kedaluwarsa dalam ${expiry.days} hari`
        }
        description={
          expiry.expired > 0
            ? `${expiry.near > 0 ? `${formatNumber(expiry.near)} batch lain segera menyusul. ` : ""}Pindahkan ke karantina supaya tidak terkirim ke pembeli.`
            : "Prioritaskan penjualannya atau atur promo sebelum tanggalnya lewat."
        }
        action={
          <Button asChild size="sm" variant="secondary">
            <Link href={`/lots?status=${expiry.expired > 0 ? "expired" : "near"}`}>
              Buka Batch <Icons.chevronRight />
            </Link>
          </Button>
        }
      />
      <ul className="divide-y divide-line">
        {expiry.lots.map((lot) => {
          const expired = (lot.days_to_expiry ?? 1) <= 0;
          return (
            <li key={lot.id} className="flex items-center gap-3 px-5 py-2.5 text-sm">
              <span className={cn("w-28 shrink-0 font-semibold tabular-nums", expired ? "text-red-700" : "text-amber-700")}>{formatDate(lot.expiry_date)}</span>
              <div className="min-w-0 flex-1">
                <Link href={`/lots/detail?id=${lot.id}`} className="block truncate text-ink underline-offset-4 hover:underline">
                  {lot.product?.name ?? "Barang"} <span className="font-mono text-xs text-stone-500">{lot.lot_code}</span>
                </Link>
                <p className="truncate text-xs text-stone-500">{[lot.product?.sku, lot.warehouse].filter(Boolean).join(" · ")}</p>
              </div>
              <span className="shrink-0 tabular text-xs text-stone-600">
                {formatNumber(lot.stock)} {lot.product?.unit}
              </span>
            </li>
          );
        })}
      </ul>
    </Card>
  );
}

export default function DashboardPage() {
  const { query } = useQueryState();
  const { can, session } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<DashboardData>("/admin", query);

  const firstName = (session?.user.name ?? "").split(" ")[0];
  const stats = data?.stats;
  const period = data?.periodLabel ?? "hari ini";
  const rq = rangeQuery(data?.range);
  const waybillTotal = Math.max(Object.values(data?.waybills ?? {}).reduce((s, n) => s + Number(n), 0), 1);
  const courierTotal = Math.max((data?.couriers ?? []).reduce((s, c) => s + Number(c.total), 0), 1);
  const shortcuts = SHORTCUTS.filter((s) => can(s.can));
  const sections = (session?.navigation ?? []).filter((section) => section.label !== null);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Beranda"
        summary={`Halo${firstName ? `, ${firstName}` : ""}. Ringkasan kondisi gudang dan aktivitas terakhir.`}
        actions={
          <>
            <Can ability="inbounds.create">
              <Button asChild variant="secondary">
                <Link href={linkHref("/admin/inbounds/create")}>
                  <Icons.packageCheck /> Penerimaan Barang
                </Link>
              </Button>
            </Can>
            <Can ability="outbounds.create">
              <Button asChild>
                <Link href={linkHref("/admin/outbounds/create")}>
                  <Icons.truck /> Penjualan Manual
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <DateRangeFilter label="Periode aktivitas" range={data?.range} className="sm:items-start" />

      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : null}

      {stats ? (
        <div className="space-y-3 empty:hidden">
          {stats.outbound_pending > 0 && can("outbounds.view") ? (
            <Banner href={`${linkHref("/admin/outbounds")}?status=draft`} tone="orange" icon={<Icons.clock />} title={`${stats.outbound_pending} penjualan manual masih draft`}>
              Buka Penjualan Manual untuk menindaklanjuti.
            </Banner>
          ) : null}
          {stats.marketplace_pending > 0 && can("outbounds.scan") ? (
            <Banner href={linkHref("/admin/outbounds/marketplace")} tone="orange" icon={<Icons.clock />} title={`${stats.marketplace_pending} pesanan marketplace belum selesai QC`}>
              Lanjutkan verifikasi scan di QC Kemas.
            </Banner>
          ) : null}
          {stats.late_returns > 0 && can("disposals.view") ? (
            <Banner href={`${linkHref("/admin/disposals")}?tab=pemasok&return_status=overdue`} tone="red" icon={<Icons.truck />} title={`${stats.late_returns} retur ke pemasok terlambat`}>
              Sudah lebih dari {stats.late_return_days} hari di pemasok, atau belum dikirim selama itu.
            </Banner>
          ) : null}
        </div>
      ) : null}

      {data?.sla && data.sla.count > 0 ? <ShipSlaCard sla={data.sla} /> : null}
      {data?.expiry && data.expiry.expired + data.expiry.near > 0 ? <ExpiryCard expiry={data.expiry} /> : null}

      {/* Pintasan di atas supaya pekerjaan harian bisa dibuka tanpa menggulir. */}
      {shortcuts.length ? (
        <section aria-labelledby="pintasan">
          <h2 id="pintasan" className="mb-2 text-[13px] font-semibold text-stone-500">
            Pintasan
          </h2>
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-6">
            {shortcuts.map((s) => (
              <Link
                key={s.label}
                href={linkHref(s.href)}
                className="group flex min-w-0 items-center gap-2.5 rounded-lg border border-line bg-white px-3 py-2.5 text-sm font-medium text-stone-800 transition-colors hover:border-stone-300 hover:bg-stone-50"
              >
                <s.icon className="size-4 shrink-0 text-stone-500 group-hover:text-ink" aria-hidden="true" />
                <span className="truncate">{s.label}</span>
              </Link>
            ))}
          </div>
        </section>
      ) : null}

      <div className={cn("grid grid-cols-2 gap-3", can("disposals.view") ? "xl:grid-cols-5 max-xl:[&>*:last-child]:col-span-2" : "lg:grid-cols-4")}>
        <StatCard
          label="Total Unit Stok"
          value={stats ? formatNumber(stats.stock_units) : "…"}
          hint={stats ? `${formatNumber(stats.products)} jenis barang` : undefined}
          icon={<Icons.boxes />}
          tone="brand"
          href={can("products.view") ? "/products" : undefined}
        />
        {can("disposals.view") ? (
          <StatCard label="Stok Karantina" value={stats ? formatNumber(stats.damaged_units) : "…"} hint="Unit menunggu ditangani" icon={<Icons.packageX />} href={linkHref("/admin/disposals")} />
        ) : null}
        <StatCard
          label="Stok Menipis"
          tone={stats?.low_stock ? "warning" : "neutral"}
          value={stats ? formatNumber(stats.low_stock) : "…"}
          hint="Perlu segera direstok"
          icon={<Icons.warning />}
          href={can("reports.view") ? linkHref("/admin/reports/restock") : undefined}
        />
        <StatCard
          label="Unit Masuk"
          value={stats ? formatNumber(stats.inbound_units) : "…"}
          hint={stats ? `${formatNumber(stats.inbound_docs)} dokumen · ${period}` : undefined}
          icon={<Icons.packageCheck />}
          href={can("inbounds.view") ? linkHref(buildUrl("/admin/inbounds", rq)) : undefined}
        />
        <StatCard
          label="Unit Terkirim"
          value={stats ? formatNumber(stats.outbound_units) : "…"}
          hint={stats ? `${formatNumber(stats.outbound_docs)} dokumen · ${period}` : undefined}
          icon={<Icons.truck />}
          href={can("movements.view") ? linkHref(buildUrl("/admin/movements", { source: "outbound", ...rq })) : undefined}
        />
      </div>

      {data?.trend?.length ? (
        <Card>
          <CardHeader title="Aktivitas 14 hari terakhir" description="Unit masuk, unit terkirim, dan pesanan masuk per hari." />
          <CardBody>
            <ActivityTrend data={data.trend} />
          </CardBody>
        </Card>
      ) : null}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader
            title="Pergerakan Stok Terakhir"
            description="Aktivitas masuk dan keluar terbaru"
            action={
              can("products.view") ? (
                <Button asChild variant="ghost" size="sm">
                  <Link href="/products">
                    Lihat stok <Icons.chevronRight />
                  </Link>
                </Button>
              ) : null
            }
          />
          {isLoading ? (
            <div className="space-y-2 p-4">
              {Array.from({ length: 4 }).map((_, i) => (
                <Skeleton key={i} className="h-12" />
              ))}
            </div>
          ) : data && data.movements.length ? (
            <ul className="divide-y divide-line">
              {data.movements.map((m) => (
                <li key={m.id} className="flex items-center gap-3 px-4 py-3">
                  <span className={cn("inline-flex size-9 shrink-0 items-center justify-center rounded-lg [&_svg]:size-4", m.is_incoming ? "bg-emerald-50 text-emerald-700" : "bg-red-50 text-red-600")} aria-hidden="true">
                    {m.is_incoming ? <Icons.arrowDown /> : <Icons.arrowUp />}
                  </span>
                  <div className="min-w-0 flex-1">
                    <div className="flex min-w-0 items-center gap-2">
                      {m.product ? <Sku value={m.product.sku} /> : null}
                      <p className="truncate text-sm font-medium text-ink">{m.product?.name ?? "Barang terhapus"}</p>
                    </div>
                    <p className="truncate text-xs text-stone-400">{m.description}</p>
                  </div>
                  <div className="shrink-0 text-right">
                    <p className={cn("text-sm font-semibold tabular", m.is_incoming ? "text-emerald-600" : "text-red-600")}>
                      <span className="sr-only">{m.is_incoming ? "Masuk" : "Keluar"} </span>
                      {m.is_incoming ? "+" : "−"}
                      {formatNumber(m.quantity)}
                    </p>
                    <p className="text-[11px] text-stone-400">saldo {formatNumber(m.balance_after)}</p>
                  </div>
                </li>
              ))}
            </ul>
          ) : data ? (
            <EmptyState icon={Icons.refresh} title="Belum ada pergerakan stok" description="Buat dokumen Penerimaan Barang untuk mulai mengisi stok gudang." />
          ) : null}
        </Card>

        <Card>
          <CardHeader title="Pesanan" description={`Pesanan masuk ${period}, posisinya di alur gudang`} />
          <CardBody className="space-y-4">
            {STAGES.map((stage) => (
              <StageBar key={stage.key} label={stage.label} icon={stage.icon} value={data?.waybills[stage.key] ?? 0} max={waybillTotal} tone={stage.tone} bar={stage.bar} hint={stage.hint} />
            ))}
            <Can ability="imports.view">
              {data && data.backlog > 0 ? (
                <Link href="/orders?stage=belum-qc&range=semua" className="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 transition-colors hover:bg-amber-100">
                  <Icons.warning className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                  <span>{formatNumber(data.backlog)} resi dari sebelum periode ini masih belum QC.</span>
                </Link>
              ) : null}
              <Link href={linkHref(buildUrl("/admin/orders", rq))} className="flex items-center justify-between rounded-lg bg-stone-100 px-3 py-2 text-sm font-medium text-stone-800 transition-colors hover:bg-stone-200">
                Lihat pesanan <Icons.chevronRight className="size-4" aria-hidden="true" />
              </Link>
            </Can>
          </CardBody>
        </Card>
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader title="Pesanan per Ekspedisi" description={`Pesanan masuk ${period}`} />
          <CardBody className="space-y-4">
            {data && data.couriers.length === 0 ? (
              <EmptyState icon={Icons.clipboard} title="Belum ada data resi" description="Import berkas TikTok Shop atau Shopee untuk melihat sebaran ekspedisi." />
            ) : (
              (data?.couriers ?? []).map((c) => {
                const waiting = Number(c.total) - Number(c.shipped) - Number(c.cancelled);
                return (
                  <StageBar
                    key={c.courier ?? "-"}
                    label={c.courier || "Tanpa ekspedisi"}
                    icon={<Icons.truck />}
                    value={Number(c.total)}
                    max={courierTotal}
                    bar="bg-sky-500"
                    hint={
                      <>
                        {formatNumber(c.shipped)} sudah dikirim · <span className="font-medium text-stone-600">{formatNumber(waiting)} menunggu</span>
                        {Number(c.cancelled) > 0 ? ` · ${formatNumber(c.cancelled)} batal` : null}
                      </>
                    }
                  />
                );
              })
            )}
            <Can ability="imports.view">
              <Link href="/orders" className="flex items-center justify-between rounded-lg bg-stone-100 px-3 py-2 text-sm font-medium text-stone-800 transition-colors hover:bg-stone-200">
                Lihat pesanan <Icons.chevronRight className="size-4" aria-hidden="true" />
              </Link>
            </Can>
          </CardBody>
        </Card>

        <Card>
          <CardHeader title="Perlu Direstok" description="Stok pada atau di bawah batas minimum" />
          <CardBody className="space-y-4">
            {data && data.lowStockProducts.length === 0 ? (
              <EmptyState icon={Icons.circleCheck} title="Semua stok aman" description="Tidak ada barang di bawah batas minimum." />
            ) : (
              (data?.lowStockProducts ?? []).map((p) => {
                const out = p.stock <= 0;
                const pct = p.min_stock > 0 ? Math.min(100, Math.round((p.stock / p.min_stock) * 100)) : 100;
                return (
                  <Link key={p.id} href={`/products/detail?id=${p.id}`} className="block rounded-md">
                    <div className="mb-1.5 flex items-center justify-between gap-2">
                      <span className="flex min-w-0 items-center gap-1.5">
                        <Sku value={p.sku} />
                        <span className="truncate text-sm font-medium text-stone-800">{p.name}</span>
                      </span>
                      <span className={cn("shrink-0 text-xs font-semibold tabular", out ? "text-red-600" : "text-amber-600")}>
                        {formatNumber(p.stock)}/{formatNumber(p.min_stock)}
                      </span>
                    </div>
                    <div className="h-1.5 w-full overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
                      <div className={cn("h-full rounded-full", out ? "bg-red-500" : "bg-amber-500")} style={{ width: `${pct}%` }} />
                    </div>
                  </Link>
                );
              })
            )}
          </CardBody>
        </Card>
      </div>

      {sections.length ? (
        <section aria-labelledby="menu-laporan">
          <h2 id="menu-laporan" className="mb-2 text-[13px] font-semibold text-stone-500">
            Menu &amp; Laporan
          </h2>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {sections.map((section) => (
              <Card key={section.key} className="p-4">
                <h3 className="mb-2 text-sm font-semibold text-ink">{section.label}</h3>
                <ul className="space-y-0.5">
                  {section.items.map((item) => (
                    <li key={item.href}>
                      <Link href={navHref(item.href)} className="-mx-2 flex items-center gap-2 rounded-md px-2 py-1 text-sm text-stone-700 transition-colors hover:bg-stone-50 hover:text-ink">
                        <NavIcon name={item.icon} className="size-3.5 shrink-0 text-stone-400" />
                        <span className="truncate">{item.label}</span>
                        {item.badge ? <span className="ml-auto rounded-full bg-red-100 px-1.5 text-[11px] font-medium text-red-700">{item.badge}</span> : null}
                      </Link>
                    </li>
                  ))}
                </ul>
              </Card>
            ))}
          </div>
        </section>
      ) : null}
    </div>
  );
}

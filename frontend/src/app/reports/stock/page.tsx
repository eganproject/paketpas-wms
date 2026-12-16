"use client";

import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { badgeTone, DateRangeInputs, formatDecimal, InfoPill, ProductSheet, type BadgeData } from "@/components/reports/report-kit";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatNumber, formatRelative } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface StockRow {
  id: number;
  sku: string;
  name: string;
  category: string | null;
  unit: string;
  min_stock: number;
  damaged: number;
  opening: number;
  incoming: number;
  outgoing: number;
  closing: number;
  last_out_at: string | null;
  sold: number;
  frequency: number;
  per_day: number;
  share: number;
  share_label: string;
  cover_label: string;
  urgency_badge: BadgeData;
  movement_badge: BadgeData;
}

type ClassKey = "fast" | "medium" | "slow" | "non_moving";

interface StockReport {
  filters: { from: string; to: string; search: string | null; category: string | null; view: string; sort: string };
  rows: Paginated<unknown>;
  computed: StockRow[];
  summary: { days: number; products: number; opening: number; incoming: number; outgoing: number; closing: number; damaged: number; low: number; per_day: number; turnover: number | null; cover: number | null };
  classes: Record<ClassKey, { products: number; outgoing: number; closing: number; share: number }>;
  categories: string[];
  options: { views: Record<string, string>; sorts: Record<string, string>; class_labels: Record<ClassKey, string>; rule_label: string; period_label: string; from: string; to: string };
}

const CLASS_CARDS: Array<{ key: ClassKey; view: string; band: string; bar: string; tint: string; ring: string }> = [
  { key: "fast", view: "fast", band: "Kontribusi kumulatif 0–70%", bar: "bg-emerald-500", tint: "bg-emerald-50 text-emerald-700", ring: "ring-emerald-500" },
  { key: "medium", view: "medium", band: "Kontribusi kumulatif 70–90%", bar: "bg-amber-500", tint: "bg-amber-50 text-amber-700", ring: "ring-amber-500" },
  { key: "slow", view: "slow", band: "Kontribusi kumulatif > 90%", bar: "bg-stone-400", tint: "bg-stone-100 text-stone-700", ring: "ring-stone-400" },
  { key: "non_moving", view: "mati", band: "Tanpa barang keluar operasional", bar: "bg-stone-200", tint: "bg-stone-50 text-stone-500", ring: "ring-stone-300" },
];

/** Arah urut tetap per kolom, sama dengan Listing::presetSort di controller. */
const SORT_DIRECTIONS: Record<string, "asc" | "desc"> = { nama: "asc", keluar: "desc", frekuensi: "desc", sisa: "asc", masuk: "desc", stok: "desc" };

const FILTER_KEYS = ["search", "view", "sort", "category", "from", "to"] as const;

export default function StockReportPage() {
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<StockReport>("/admin/reports/stock", query);

  const rows = data?.computed ?? [];
  const meta = data?.rows.meta;
  const summary = data?.summary;
  const view = data?.filters.view ?? (get("view") || "semua");
  const sort = data?.filters.sort ?? (get("sort") || "keluar");
  const filtered = FILTER_KEYS.some((key) => get(key));
  const firstItem = meta?.from ?? 1;

  const openProduct = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });
  const openRow = rows.find((row) => String(row.id) === open);

  const columns: Column<StockRow>[] = [
    { key: "no", header: "No", hideOnMobile: true, align: "center", className: "w-12 text-xs text-stone-400 tabular", cell: (_row, index) => firstItem + index },
    {
      key: "item",
      header: "SKU / Item",
      sortKey: "nama",
      primary: true,
      cell: (row) => (
        <div className="min-w-0 max-w-xs">
          <Sku value={row.sku} />
          <p className="mt-0.5 truncate font-medium text-ink" title={row.name}>
            {row.name}
          </p>
          {row.category || row.damaged > 0 ? (
            <p className="mt-0.5 text-[11px] text-stone-400">
              {row.category}
              {row.damaged > 0 ? <span className="font-semibold text-red-600"> · {formatNumber(row.damaged)} karantina</span> : null}
            </p>
          ) : null}
        </div>
      ),
    },
    {
      key: "class",
      header: <span title="Fast Moving = penyumbang awal hingga 70% barang keluar, Medium = 70–90%, Slow = sisanya.">Klasifikasi</span>,
      mobileLabel: "Klasifikasi",
      cell: (row) => <Badge tone={badgeTone(row.movement_badge.variant)}>{row.movement_badge.label}</Badge>,
    },
    {
      key: "sold",
      header: <span title="Total unit keluar selama periode.">Qty Keluar</span>,
      mobileLabel: "Qty Keluar",
      sortKey: "keluar",
      align: "right",
      cell: (row) =>
        row.sold > 0 ? (
          <span className="tabular">
            <span className="font-semibold text-ink">{formatNumber(row.sold)}</span> <span className="text-[11px] text-stone-400">{row.unit}</span>
          </span>
        ) : (
          <span className="text-stone-300">—</span>
        ),
    },
    {
      key: "per_day",
      header: <span title="Qty keluar dibagi jumlah hari periode.">Rata-rata/Hari</span>,
      mobileLabel: "Rata²/Hari",
      align: "right",
      cell: (row) => <span className={cn("tabular", row.sold > 0 ? "text-stone-700" : "text-stone-300")}>{row.sold > 0 ? formatDecimal(row.per_day, 2) : "—"}</span>,
    },
    {
      key: "share",
      header: <span title="Persentase barang ini terhadap seluruh qty keluar periode.">Kontribusi</span>,
      mobileLabel: "Kontribusi",
      align: "right",
      cell: (row) => (
        <div className="inline-block text-right">
          <p className={cn("tabular", row.sold > 0 ? "font-medium text-ink" : "text-stone-300")}>{row.share_label}</p>
          {row.sold > 0 ? (
            <div className="mt-1.5 ml-auto h-1 w-20 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
              <div className="h-full rounded-full bg-sky-500" style={{ width: `${Math.min(100, Math.max(2, row.share))}%` }} />
            </div>
          ) : null}
        </div>
      ),
    },
    {
      key: "frequency",
      header: <span title="Jumlah dokumen barang keluar yang memuat barang ini selama periode.">Frequency</span>,
      mobileLabel: "Frequency",
      sortKey: "frekuensi",
      align: "right",
      cell: (row) => <span className={cn("tabular", row.frequency > 0 ? "text-stone-700" : "text-stone-300")}>{row.frequency > 0 ? `${formatNumber(row.frequency)}×` : "—"}</span>,
    },
    {
      key: "cover",
      header: <span title="Perkiraan berapa hari stok akhir cukup: stok akhir dibagi rata-rata keluar per hari.">Days Cover</span>,
      mobileLabel: "Days Cover",
      sortKey: "sisa",
      align: "right",
      cell: (row) => (
        <div className="inline-flex flex-col items-end">
          <Badge tone={badgeTone(row.urgency_badge.variant)}>{row.urgency_badge.label}</Badge>
          <p className="mt-1 text-[11px] text-stone-400 tabular">
            Stok {formatNumber(row.closing)} {row.unit}
          </p>
        </div>
      ),
    },
    {
      key: "last_out",
      header: "Terakhir Keluar",
      align: "right",
      cell: (row) =>
        row.last_out_at ? (
          <div>
            <p className="text-stone-700 tabular">{formatDate(row.last_out_at)}</p>
            <p className="text-[11px] text-stone-400">{formatRelative(row.last_out_at)}</p>
          </div>
        ) : (
          <span className="text-stone-300">Belum pernah</span>
        ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Laporan Stok"
        summary="Saldo awal dan akhir, pergerakan, serta kecepatan perputaran tiap barang."
        actions={
          <Can ability="reports.export">
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/reports/stock/export", query)} download>
                <Icons.download /> Unduh Excel
              </a>
            </Button>
          </Can>
        }
      />

      <StatGrid>
        <StatCard
          label="Stok Akhir"
          value={summary ? formatNumber(summary.closing) : "…"}
          hint={summary ? `${formatNumber(summary.products)} barang · awal ${formatNumber(summary.opening)}` : undefined}
          icon={<Icons.package />}
        />
        <StatCard
          label="Qty Keluar"
          value={summary ? formatNumber(summary.outgoing) : "…"}
          hint={summary ? `Operasional · rata-rata ${formatDecimal(summary.per_day, 1)} unit/hari` : undefined}
          icon={<Icons.arrowUp />}
        />
        <StatCard
          label="Perputaran"
          tone="brand"
          value={summary ? (summary.turnover === null ? "—" : `${formatDecimal(summary.turnover, 2)}×`) : "…"}
          hint={summary ? (summary.cover === null ? "Belum ada barang keluar pada periode ini" : `Stok cukup untuk ± ${formatNumber(Math.round(summary.cover))} hari lagi`) : undefined}
          icon={<Icons.trendingUp />}
        />
        <StatCard
          label="Stok Menipis"
          tone={summary?.low ? "warning" : "neutral"}
          value={summary ? formatNumber(summary.low) : "…"}
          hint="Barang dengan saldo di bawah atau sama dengan batas minimum"
          icon={<Icons.warning />}
        />
      </StatGrid>

      {/* Rekap klasifikasi: tiap kartu sekaligus saringan (klik lagi untuk kembali ke semua barang). */}
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4" role="group" aria-label="Klasifikasi pergerakan">
        {CLASS_CARDS.map((card) => {
          const stats = data?.classes[card.key];
          const active = view === card.view;
          return (
            <button
              key={card.key}
              type="button"
              aria-pressed={active}
              onClick={() => update({ view: active ? null : card.view })}
              className={cn(
                "relative overflow-hidden rounded-[var(--radius-card)] border bg-white p-4 text-left transition hover:border-stone-300",
                active ? `border-transparent ring-2 ${card.ring}` : "border-line",
              )}
            >
              <span className={cn("absolute inset-x-0 top-0 h-1", card.bar)} aria-hidden="true" />
              <span className="flex items-start justify-between gap-2">
                <span className="text-xs text-stone-500">{data?.options.class_labels[card.key] ?? card.key}</span>
                {card.key !== "non_moving" && stats ? (
                  <span className={cn("rounded-full px-2 py-0.5 text-[11px] font-semibold tabular", card.tint)}>{formatDecimal(stats.share, 1)}%</span>
                ) : null}
              </span>
              <span className="mt-2 block text-2xl font-semibold text-ink tabular">
                {stats ? formatNumber(stats.products) : "…"} <span className="text-sm font-medium text-stone-400">SKU</span>
              </span>
              <span className="mt-1 block text-xs text-stone-500">
                {card.key === "non_moving" ? `Tidak keluar selama ${summary?.days ?? "…"} hari` : `${formatNumber(stats?.outgoing)} unit keluar`}
              </span>
              <span className="mt-0.5 block text-[11px] text-stone-400">{card.band}</span>
            </button>
          );
        })}
      </div>

      {data ? (
        <div className="flex flex-wrap items-center gap-2">
          <InfoPill>
            Periode <span className="font-semibold text-ink">{data.options.period_label}</span> ({summary?.days} hari)
          </InfoPill>
          <InfoPill tone="success">Masuk +{formatNumber(summary?.incoming)}</InfoPill>
          {summary && summary.damaged > 0 ? (
            <a href={linkHref("/admin/disposals")} className="rounded-lg bg-red-50 px-2.5 py-1.5 text-xs font-medium text-red-700 hover:bg-red-100">
              {formatNumber(summary.damaged)} unit stok karantina
            </a>
          ) : null}
        </div>
      ) : null}

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari barang, SKU, atau kategori..." className="min-w-0 flex-1" />
            <div className="grid grid-cols-2 gap-2 sm:flex">
              <Select
                aria-label="Sudut pandang"
                value={view}
                onChange={(e) => update({ view: e.target.value })}
                options={Object.entries(data?.options.views ?? { semua: "Semua barang" }).map(([value, label]) => ({ value, label }))}
                className="sm:w-44"
              />
              <Select
                aria-label="Urutan"
                value={sort}
                onChange={(e) => update({ sort: e.target.value, dir: null })}
                options={Object.entries(data?.options.sorts ?? { keluar: "Kontribusi terbesar" }).map(([value, label]) => ({ value, label: `Urut: ${label}` }))}
                className="sm:w-52"
              />
            </div>
          </Toolbar>
          <Toolbar>
            <Select
              aria-label="Kategori"
              value={get("category")}
              onChange={(e) => update({ category: e.target.value })}
              placeholder="Semua kategori"
              options={(data?.categories ?? []).map((c) => ({ value: c, label: c }))}
              className="sm:w-48"
            />
            <DateRangeInputs from={get("from") || data?.options.from || ""} to={get("to") || data?.options.to || ""} onChange={(changes) => update(changes)} />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, view: null, sort: null, dir: null, category: null, from: null, to: null })}>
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
            rowKey={(row) => row.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(row) => openProduct(row.id)}
            activeKey={open ? Number(open) : null}
            sort={{ key: sort, direction: SORT_DIRECTIONS[sort] ?? "desc" }}
            onSortChange={(s) => update({ sort: s.key, dir: null })}
            caption="Laporan stok per barang"
            empty={<EmptyState icon={Icons.trendingUp} title="Tidak ada barang pada laporan ini" description="Coba ubah periode atau saringannya. Laporan hanya menghitung dokumen yang sudah disetujui." />}
          />
        )}
        <Pagination meta={meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="barang" />
      </Card>

      <p className="text-xs leading-relaxed text-stone-400">
        Stok berkurang saat dokumen barang keluar disetujui, bukan saat barang selesai discan di QC Kemas. Paket yang sudah discan tetapi belum diproses karena itu belum muncul sebagai barang
        keluar di laporan ini. Qty keluar, frequency, dan klasifikasi hanya menghitung barang keluar operasional (dokumen barang keluar); penyesuaian dan selisih opname tidak dihitung sebagai
        penjualan. Klasifikasi: {data?.options.rule_label ?? "…"}. Kontribusi dihitung terhadap seluruh barang pada periode ini, tidak terpengaruh pencarian atau kategori. Days cover adalah stok
        akhir dibagi rata-rata keluar per hari.
      </p>

      <ProductSheet
        id={open}
        onClose={() => openProduct(null)}
        title={openRow?.name ?? "Kartu stok"}
        breadcrumb={
          <>
            Laporan Stok <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.sku ?? `#${open}`}</span>
          </>
        }
      />
    </div>
  );
}

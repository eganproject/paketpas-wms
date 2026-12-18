"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { badgeTone, DateRangeInputs, formatDecimal, InfoPill, ProductSheet, type BadgeData } from "@/components/reports/report-kit";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { linkHref } from "@/lib/routes";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface RestockRow {
  id: number;
  sku: string;
  name: string;
  category: string | null;
  location: string | null;
  unit: string;
  stock: number;
  damaged: number;
  committed: number;
  min_stock: number;
  outgoing: number;
  available: number;
  per_day: number;
  velocity_30: number;
  suggested: number;
  needs_restock: boolean;
  is_out_of_stock: boolean;
  reason: string;
  cover_label: string;
  urgency_badge: BadgeData;
  movement_badge: BadgeData;
}

interface RestockReport {
  filters: { from: string; to: string; coverDays: number; search: string | null; category: string | null; view: string; sort: string };
  rows: Paginated<unknown>;
  computed: RestockRow[];
  summary: { products: number; needing: number; units: number; empty: number; thin: number; committed: number };
  categories: string[];
  options: { views: Record<string, string>; sorts: Record<string, string>; threshold_label: string; period_label: string; days: number; from: string; to: string };
}

const SORT_DIRECTIONS: Record<string, "asc" | "desc"> = { nama: "asc", laku: "desc", jumlah: "desc", mendesak: "desc" };
const FILTER_KEYS = ["search", "view", "sort", "category", "cover", "from", "to"] as const;

/** Kotak "Siapkan untuk N hari": dikirim saat fokus lepas atau Enter, bukan setiap ketukan. */
function CoverInput({ value, onCommit }: { value: number; onCommit: (value: string) => void }) {
  const [text, setText] = useState(String(value));
  useEffect(() => setText(String(value)), [value]);
  const commit = () => {
    if (text !== String(value)) onCommit(text);
  };
  return (
    <label className="flex h-10 items-center gap-2 rounded-lg border border-line bg-white px-3">
      <span className="text-xs whitespace-nowrap text-stone-500">Siapkan untuk</span>
      <Input
        type="number"
        min={1}
        max={365}
        inputMode="numeric"
        value={text}
        aria-label="Jumlah hari yang disiapkan"
        onChange={(e) => setText(e.target.value)}
        onBlur={commit}
        onKeyDown={(e) => {
          if (e.key === "Enter") commit();
        }}
        className="h-8 w-16 border-0 px-1 text-center font-semibold shadow-none focus-visible:ring-0"
      />
      <span className="text-xs text-stone-500">hari</span>
    </label>
  );
}

export default function RestockReportPage() {
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<RestockReport>("/admin/reports/restock", query);

  const rows = data?.computed ?? [];
  const meta = data?.rows.meta;
  const summary = data?.summary;
  const view = data?.filters.view ?? (get("view") || "perlu");
  const sort = data?.filters.sort ?? (get("sort") || "mendesak");
  const coverDays = data?.filters.coverDays ?? 30;
  const filtered = FILTER_KEYS.some((key) => get(key));

  const openProduct = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });
  const openRow = rows.find((row) => String(row.id) === open);

  const columns: Column<RestockRow>[] = [
    {
      key: "item",
      header: "Barang",
      sortKey: "nama",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <p className="truncate font-medium text-ink">{row.name}</p>
          <div className="mt-1 flex flex-wrap items-center gap-1.5">
            <Sku value={row.sku} />
            {row.location ? <span className="font-mono text-[11px] text-stone-400">{row.location}</span> : null}
            {row.damaged > 0 ? <span className="rounded-md bg-red-50 px-1.5 py-0.5 text-[11px] text-red-700">{formatNumber(row.damaged)} rusak</span> : null}
          </div>
        </div>
      ),
    },
    { key: "stock", header: <span title="Saldo di rak saat ini.">Stok</span>, mobileLabel: "Stok", align: "right", cell: (row) => <span className="text-stone-500 tabular">{formatNumber(row.stock)}</span> },
    {
      key: "committed",
      header: <span title="Unit yang sudah dijanjikan ke pesanan tapi belum dikirim.">Terikat</span>,
      mobileLabel: "Terikat",
      align: "right",
      cell: (row) => <span className={cn("tabular", row.committed > 0 ? "font-medium text-amber-700" : "text-stone-300")}>{row.committed > 0 ? `−${formatNumber(row.committed)}` : "—"}</span>,
    },
    {
      key: "available",
      header: <span title="Stok dikurangi terikat: yang benar-benar bebas untuk pesanan baru.">Tersedia</span>,
      mobileLabel: "Tersedia",
      align: "right",
      cell: (row) => (
        <span className="tabular">
          <span className={cn("font-semibold", row.is_out_of_stock ? "text-red-700" : "text-ink")}>{formatNumber(row.available)}</span>{" "}
          <span className="text-[11px] text-stone-400">{row.unit}</span>
        </span>
      ),
    },
    {
      key: "min",
      header: <span title="Batas stok menipis yang diatur di master barang.">Batas</span>,
      mobileLabel: "Batas",
      align: "right",
      hideOnMobile: true,
      cell: (row) => <span className="text-stone-500 tabular">{formatNumber(row.min_stock)}</span>,
    },
    {
      key: "rate",
      header: <span title="Rata-rata unit keluar per hari selama periode yang diamati.">Laju</span>,
      mobileLabel: "Laju",
      sortKey: "laku",
      align: "right",
      cell: (row) => (
        <span className="tabular text-stone-700">
          {formatDecimal(row.per_day, 1)} <span className="text-[11px] text-stone-400">/hari</span>
        </span>
      ),
    },
    {
      key: "class",
      header: <span title="Fast, Medium, atau Slow Moving menurut laju keluar barang.">Klasifikasi</span>,
      mobileLabel: "Klasifikasi",
      cell: (row) => (
        <div>
          <Badge tone={badgeTone(row.movement_badge.variant)}>{row.movement_badge.label}</Badge>
          <p className="mt-1 text-[11px] text-stone-400 tabular">{formatDecimal(row.velocity_30, 1)}/30 hari</p>
        </div>
      ),
    },
    {
      key: "condition",
      header: <span title="Habis, menipis (di bawah batas), atau aman.">Kondisi</span>,
      mobileLabel: "Kondisi",
      cell: (row) => <Badge tone={badgeTone(row.urgency_badge.variant)}>{row.urgency_badge.label}</Badge>,
    },
    {
      key: "suggested",
      header: (
        <span title="Jumlah yang disarankan dipesan: yang lebih besar antara mengembalikan stok ke batas menipis dan menutup kebutuhan beberapa hari ke depan.">Saran Pesan</span>
      ),
      mobileLabel: "Saran Pesan",
      sortKey: "jumlah",
      align: "right",
      cell: (row) =>
        row.needs_restock ? (
          <div>
            <p className="text-base font-semibold text-ink tabular">
              {formatNumber(row.suggested)} <span className="text-xs font-normal text-stone-400">{row.unit}</span>
            </p>
            <p className="text-[11px] text-stone-400">{row.reason}</p>
          </div>
        ) : (
          <span className="text-stone-300">—</span>
        ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Kebutuhan Restock"
        summary="Barang yang perlu dipesan beserta jumlahnya, dihitung dari saldo bebas dan laju keluar."
        actions={
          <>
            <Can ability="stock-forecast.view">
              <Button asChild variant="secondary">
                <Link href={linkHref("/admin/reports/forecast")}>
                  <Icons.trendingUp /> Prediksi Stok
                </Link>
              </Button>
            </Can>
            <Can ability="reports.export">
              <Button asChild variant="secondary">
                <a href={buildUrl("/admin/reports/restock/export", query)} download>
                  <Icons.download /> Unduh Excel
                </a>
              </Button>
            </Can>
          </>
        }
      />

      <StatGrid>
        <StatCard label="Perlu Dipesan" tone={summary?.needing ? "warning" : "neutral"} value={summary ? formatNumber(summary.needing) : "…"} hint={summary ? `dari ${formatNumber(summary.products)} barang aktif` : undefined} icon={<Icons.warning />} />
        <StatCard label="Total Saran Pesan" value={summary ? formatNumber(summary.units) : "…"} hint="Unit, untuk seluruh barang di atas" icon={<Icons.cart />} />
        <StatCard label="Rak Kosong" tone={summary?.empty ? "danger" : "neutral"} value={summary ? formatNumber(summary.empty) : "…"} hint={summary ? `${formatNumber(summary.thin)} barang di bawah batas menipis` : undefined} icon={<Icons.circleX />} />
        <StatCard label="Terikat Pesanan" value={summary ? formatNumber(summary.committed) : "…"} hint="Unit sudah dijanjikan, belum dikirim" icon={<Icons.clock />} />
      </StatGrid>

      {data ? (
        <div className="flex flex-wrap items-center gap-2">
          <InfoPill>
            Laju keluar diamati <span className="font-semibold text-ink">{data.options.period_label}</span> ({data.options.days} hari)
          </InfoPill>
          <InfoPill tone="info">Disiapkan untuk {coverDays} hari ke depan</InfoPill>
          <InfoPill>Barang nonaktif tidak dihitung</InfoPill>
        </div>
      ) : null}

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Tampilkan"
            value={view}
            onChange={(value) => update({ view: value === "perlu" ? null : value })}
            chips={Object.entries(data?.options.views ?? { perlu: "Perlu dipesan", menipis: "Menipis & habis", semua: "Semua barang" }).map(([value, label]) => ({
              value,
              label,
              count: value === "perlu" ? summary?.needing : undefined,
            }))}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari barang, SKU, atau kategori..." className="min-w-0 flex-1" />
            <div className="grid grid-cols-2 gap-2 sm:flex">
              <Select
                aria-label="Urutan"
                value={sort}
                onChange={(e) => update({ sort: e.target.value, dir: null })}
                options={Object.entries(data?.options.sorts ?? { mendesak: "Paling mendesak" }).map(([value, label]) => ({ value, label: `Urut: ${label}` }))}
                className="sm:w-56"
              />
              <Select
                aria-label="Kategori"
                value={get("category")}
                onChange={(e) => update({ category: e.target.value })}
                placeholder="Semua kategori"
                options={(data?.categories ?? []).map((c) => ({ value: c, label: c }))}
                className="sm:w-44"
              />
            </div>
          </Toolbar>
          <Toolbar>
            <div className="min-w-0">
              <p className="mb-1 text-xs text-stone-500">Periode pengamatan laju keluar</p>
              <DateRangeInputs label="Periode pengamatan laju keluar" from={get("from") || data?.options.from || ""} to={get("to") || data?.options.to || ""} onChange={(changes) => update(changes)} />
            </div>
            <div className="sm:self-end">
              <CoverInput value={coverDays} onCommit={(cover) => update({ cover: cover || null })} />
            </div>
            {filtered ? (
              <Button variant="ghost" className="sm:self-end" onClick={() => update({ search: null, view: null, sort: null, dir: null, category: null, cover: null, from: null, to: null })}>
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
            caption="Kebutuhan restock per barang"
            empty={<EmptyState icon={Icons.circleCheck} title="Tidak ada yang perlu dipesan" description="Seluruh barang yang cocok dengan saringan ini masih cukup untuk periode yang disiapkan." />}
          />
        )}
        <Pagination meta={meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="barang" />
      </Card>

      <p className="text-xs leading-relaxed text-stone-400">
        <span className="font-medium text-stone-500">Tersedia</span> adalah stok dikurangi unit yang sudah masuk dokumen barang keluar tetapi belum diproses — barangnya masih di rak, tetapi
        sudah dijanjikan ke pembeli. <span className="font-medium text-stone-500">Saran pesan</span> mengambil yang terbesar antara mengembalikan saldo ke batas menipis dan menutup kebutuhan{" "}
        {coverDays} hari ke depan pada laju keluar sekarang. Klasifikasi pergerakan memakai {data?.options.threshold_label ?? "…"}.
      </p>

      <ProductSheet
        id={open}
        onClose={() => openProduct(null)}
        title={openRow?.name ?? "Kartu stok"}
        breadcrumb={
          <>
            Kebutuhan Restock <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.sku ?? `#${open}`}</span>
          </>
        }
      />
    </div>
  );
}

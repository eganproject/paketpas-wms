"use client";

import { useEffect, useState } from "react";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import {
    formatDecimal,
    InfoPill,
    ProductSheet,
} from "@/components/reports/report-kit";
import { Badge, type BadgeTone } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterBar, mapOptions, toOptions } from "@/components/ui/filter-bar";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { Tabs } from "@/components/ui/tabs";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { linkHref } from "@/lib/routes";
import { formatDate, formatNumber, formatRupiah } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

export interface ForecastRow {
    id: number;
    sku: string;
    name: string;
    category: string | null;
    unit: string;
    is_active: boolean;
    stock: number;
    min_stock: number;
    committed: number;
    available: number;
    on_order: number;
    in_production: number;
    sold: number;
    sold_recent: number;
    average_per_day: number;
    recent_per_day: number;
    per_day: number;
    trend: "naik" | "turun" | "stabil" | "datar";
    days_left: number | null;
    days_left_label: string;
    stockout_date: string | null;
    order_by_date: string | null;
    order_late_days: number;
    status: "habis" | "pesan" | "dipesan" | "segera" | "aman" | "diam";
    status_label: string;
    suggested: number;
    last_sold_at: string | null;
    idle_days: number | null;
    is_dead: boolean;
    cost?: number | null;
    stock_value?: number | null;
}

export interface ForecastPage {
    filters: {
        tab: "habis" | "mati";
        view: string;
        sort: string;
        search: string | null;
        category: string | null;
        warehouse: number | null;
    };
    rows: Paginated<ForecastRow>;
    summary: {
        products: number;
        habis: number;
        pesan: number;
        segera: number;
        dipesan: number;
        aman: number;
        diam: number;
        needing_units: number;
        dead: number;
        dead_units: number;
        dead_never_sold: number;
        stock_value?: number;
        missing_cost: number;
    };
    settings: {
        lookback_days: number;
        lead_time_days: number;
        safety_days: number;
        cover_days: number;
        dead_days: number;
        reorder_days: number;
        soon_days: number;
    };
    options: {
        tabs: Record<string, string>;
        views: Record<string, string>;
        sorts: Record<string, string>;
        statuses: Record<string, string>;
        categories: string[];
        warehouses: Array<{
            id: number;
            code: string;
            name: string;
            is_default: boolean;
        }>;
    };
    canDraftPo: boolean;
}

const STATUS_TONES: Record<ForecastRow["status"], BadgeTone> = {
    habis: "danger",
    pesan: "danger",
    segera: "warning",
    dipesan: "info",
    aman: "success",
    diam: "neutral",
};

const TREND: Record<
    ForecastRow["trend"],
    { label: string; className: string } | null
> = {
    naik: { label: "▲ naik", className: "text-emerald-700" },
    turun: { label: "▼ turun", className: "text-red-600" },
    stabil: null,
    datar: null,
};

function Units({
    value,
    unit,
    strong,
}: {
    value: number;
    unit?: string;
    strong?: boolean;
}) {
    return (
        <span className="tabular">
            <span
                className={cn(
                    strong ? "font-semibold text-ink" : "text-stone-600",
                )}
            >
                {formatNumber(value)}
            </span>
            {unit ? (
                <span className="text-[11px] text-stone-400"> {unit}</span>
            ) : null}
        </span>
    );
}

function ItemCell({ row }: { row: ForecastRow }) {
    return (
        <div className="min-w-0">
            <p className="truncate font-medium text-ink">{row.name}</p>
            <div className="mt-1 flex flex-wrap items-center gap-1.5">
                <Sku value={row.sku} />
                {row.category ? (
                    <span className="text-[11px] text-stone-400">
                        {row.category}
                    </span>
                ) : null}
                {!row.is_active ? <Badge tone="neutral">Nonaktif</Badge> : null}
                {row.is_dead && row.status !== "diam" ? (
                    <Badge tone="warning">Stok mati</Badge>
                ) : null}
            </div>
        </div>
    );
}

export default function StockForecastPage() {
    const { query, get, update, open } = useQueryState();
    const { data, isLoading, isFetching, error, refetch } =
        useAdminPage<ForecastPage>("/admin/reports/forecast", query);
    const confirm = useConfirm();
    const action = useAdminAction({ followRedirect: false });
    const [selected, setSelected] = useState<Array<string | number>>([]);

    const tab =
        data?.filters.tab ?? ((get("tab") as "habis" | "mati") || "habis");
    const rows = data?.rows.data ?? [];
    const summary = data?.summary;
    const settings = data?.settings;
    const warehouses = data?.options.warehouses ?? [];
    const canSeeValue = summary ? summary.stock_value !== undefined : false;
    const selectable = tab === "habis" && Boolean(data?.canDraftPo);

    // Pilihan hanya berlaku untuk baris yang sedang tampil.
    useEffect(() => setSelected([]), [query]);

    const openProduct = (id: number | string | null) =>
        update({ buka: id }, { resetPage: false, replace: false });
    const openRow = rows.find((row) => String(row.id) === open);

    const draftPo = async () => {
        const ids = selected.map(Number);
        const ok = await confirm({
            title: `Buat draf PO untuk ${ids.length} barang?`,
            description:
                "Jumlah = saran pesan. Draf dipecah per pemasok langganan (pemasok PO atau Barang Masuk terakhir) dan disambung ke draf otomatis yang belum diperiksa. Draf belum dikirim ke pemasok.",
            confirmLabel: "Buat draf PO",
        });
        if (!ok) return;
        action.mutate(
            {
                path: "/admin/reports/forecast/draft-po",
                body: { product_ids: ids, gudang: get("gudang") || null },
            },
            { onSuccess: () => setSelected([]) },
        );
    };

    const habisColumns: Column<ForecastRow>[] = [
        {
            key: "item",
            header: "Barang",
            primary: true,
            sortKey: "nama",
            cell: (row) => <ItemCell row={row} />,
        },
        {
            key: "available",
            header: (
                <span title="Stok dikurangi unit yang sudah dijanjikan ke pesanan tetapi belum dikirim.">
                    Tersedia
                </span>
            ),
            mobileLabel: "Tersedia",
            align: "right",
            cell: (row) => (
                <div>
                    <Units value={row.available} unit={row.unit} strong />
                    {row.committed > 0 ? (
                        <p className="text-[11px] text-amber-700 tabular">
                            stok {formatNumber(row.stock)}, terikat{" "}
                            {formatNumber(row.committed)}
                        </p>
                    ) : null}
                </div>
            ),
        },
        {
            key: "rate",
            header: (
                <span
                    title={`Rata-rata terjual per hari. Bila 7 hari terakhir lebih cepat, dipakai nilai tengah keduanya.`}
                >
                    Laku/hari
                </span>
            ),
            mobileLabel: "Laku/hari",
            sortKey: "laku",
            align: "right",
            cell: (row) => {
                const trend = TREND[row.trend];
                return (
                    <div>
                        <span className="tabular text-stone-700">
                            {formatDecimal(row.per_day, 1)}
                        </span>
                        <p className="text-[11px] text-stone-400 tabular">
                            7 hr: {formatDecimal(row.recent_per_day, 1)}
                            {trend ? (
                                <span className={cn("ml-1", trend.className)}>
                                    {trend.label}
                                </span>
                            ) : null}
                        </p>
                    </div>
                );
            },
        },
        {
            key: "left",
            header: (
                <span title="Perkiraan stok tersedia habis pada laju sekarang.">
                    Perkiraan Habis
                </span>
            ),
            mobileLabel: "Perkiraan habis",
            cell: (row) => (
                <div>
                    <p
                        className={cn(
                            "text-sm",
                            row.status === "habis" || row.status === "pesan"
                                ? "font-semibold text-red-700"
                                : "text-ink",
                        )}
                    >
                        {row.days_left_label}
                    </p>
                    {row.stockout_date && row.available > 0 ? (
                        <p className="text-[11px] text-stone-400">
                            {formatDate(row.stockout_date)}
                        </p>
                    ) : null}
                </div>
            ),
        },
        {
            key: "order_by",
            header: (
                <span title="Tanggal terakhir memesan supaya barang tiba sebelum habis (waktu tunggu + stok pengaman).">
                    Pesan Paling Lambat
                </span>
            ),
            mobileLabel: "Pesan paling lambat",
            cell: (row) =>
                row.order_by_date ? (
                    row.order_late_days > 0 ? (
                        <span className="text-sm font-medium text-red-700">
                            Terlambat {formatNumber(row.order_late_days)} hari
                        </span>
                    ) : (
                        <span className="text-sm text-stone-700">
                            {formatDate(row.order_by_date)}
                        </span>
                    )
                ) : (
                    <span className="text-stone-300">—</span>
                ),
        },
        {
            key: "incoming",
            header: (
                <span title="Sisa PO terbuka (termasuk draf) dan rencana produksi yang belum masuk stok.">
                    Masuk
                </span>
            ),
            mobileLabel: "Sedang dipesan",
            align: "right",
            hideOnMobile: true,
            cell: (row) =>
                row.on_order + row.in_production > 0 ? (
                    <Units value={row.on_order + row.in_production} />
                ) : (
                    <span className="text-stone-300">—</span>
                ),
        },
        {
            key: "status",
            header: "Status",
            mobileLabel: "Status",
            cell: (row) => (
                <Badge tone={STATUS_TONES[row.status]}>
                    {row.status_label}
                </Badge>
            ),
        },
        {
            key: "suggested",
            header: (
                <span title="Penjualan selama waktu tunggu + stok pengaman + masa cakupan, dikurangi tersedia dan yang sedang masuk.">
                    Saran Pesan
                </span>
            ),
            mobileLabel: "Saran pesan",
            sortKey: "jumlah",
            align: "right",
            cell: (row) =>
                row.suggested > 0 ? (
                    <Units value={row.suggested} unit={row.unit} strong />
                ) : (
                    <span className="text-stone-300">—</span>
                ),
        },
    ];

    const deadColumnsAll: Column<ForecastRow>[] = [
        {
            key: "item",
            header: "Barang",
            primary: true,
            sortKey: "nama",
            cell: (row) => <ItemCell row={row} />,
        },
        {
            key: "stock",
            header: "Stok",
            mobileLabel: "Stok",
            sortKey: "stok",
            align: "right",
            cell: (row) => <Units value={row.stock} unit={row.unit} strong />,
        },
        {
            key: "last",
            header: "Terakhir Laku",
            mobileLabel: "Terakhir laku",
            sortKey: "lama",
            cell: (row) =>
                row.last_sold_at ? (
                    <div>
                        <p className="text-sm text-ink">
                            {formatNumber(row.idle_days)} hari lalu
                        </p>
                        <p className="text-[11px] text-stone-400">
                            {formatDate(row.last_sold_at)}
                        </p>
                    </div>
                ) : (
                    <span className="text-sm text-red-700">
                        Belum pernah laku
                    </span>
                ),
        },
        {
            key: "value",
            header: (
                <span title="Stok × HPP: uang yang tertahan di rak.">
                    Nilai Tertahan
                </span>
            ),
            mobileLabel: "Nilai tertahan",
            sortKey: "nilai",
            align: "right",
            cell: (row) =>
                row.stock_value != null ? (
                    <span className="tabular font-medium text-ink">
                        {formatRupiah(row.stock_value)}
                    </span>
                ) : (
                    <span className="text-[11px] text-stone-400">
                        HPP kosong
                    </span>
                ),
        },
    ];

    const deadColumns = canSeeValue
        ? deadColumnsAll
        : deadColumnsAll.filter((c) => c.key !== "value");

    const viewChips = Object.entries(data?.options.views ?? {}).map(
        ([value, label]) => ({
            value: value === "perlu" ? "" : value,
            label,
            count: summary
                ? value === "perlu"
                    ? summary.habis + summary.pesan
                    : value === "segera"
                      ? summary.segera
                      : value === "dipesan"
                        ? summary.dipesan
                        : undefined
                : undefined,
        }),
    );

    const sort = data?.filters.sort ?? "";
    const table = (
        <Card className="overflow-hidden">
            <div className="border-b border-line p-3 sm:p-4">
                <FilterBar
                    search="Cari SKU, nama, atau barcode..."
                    chips={
                        tab === "habis"
                            ? {
                                  key: "view",
                                  label: "Tampilkan",
                                  all: false,
                                  chips: viewChips,
                              }
                            : undefined
                    }
                    filters={[
                        {
                            kind: "select",
                            key: "gudang",
                            label: "Gudang",
                            options: toOptions(warehouses),
                            primary: true,
                            hidden: warehouses.length === 0,
                        },
                        {
                            kind: "select",
                            key: "category",
                            label: "Kategori",
                            options: (data?.options.categories ?? []).map(
                                (c) => ({ value: c, label: c }),
                            ),
                        },
                    ]}
                    actions={
                        <Select
                            aria-label="Urutan"
                            value={sort}
                            onChange={(e) => update({ sort: e.target.value })}
                            options={mapOptions(data?.options.sorts).map(
                                (o) => ({ ...o, label: `Urut: ${o.label}` }),
                            )}
                            className="sm:w-60"
                        />
                    }
                />
            </div>
            {selectable && selected.length > 0 ? (
                <div className="flex flex-wrap items-center gap-2 border-b border-line bg-brand-50/60 px-4 py-2.5 text-sm">
                    <span className="font-medium text-ink">
                        {formatNumber(selected.length)} barang dipilih
                    </span>
                    <Button
                        size="sm"
                        onClick={draftPo}
                        disabled={action.isPending}
                    >
                        <Icons.cart /> Buat draf PO
                    </Button>
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={() => setSelected([])}
                    >
                        Batal pilih
                    </Button>
                </div>
            ) : null}
            {error ? (
                <ErrorState error={error} onRetry={() => refetch()} />
            ) : (
                <DataTable
                    rows={rows}
                    columns={tab === "mati" ? deadColumns : habisColumns}
                    rowKey={(row) => row.id}
                    loading={isLoading || (isFetching && !data)}
                    onRowClick={(row) => openProduct(row.id)}
                    activeKey={open ? Number(open) : null}
                    selectable={selectable}
                    selected={selected}
                    onSelectedChange={setSelected}
                    sort={{
                        key: sort,
                        direction: sort === "nama" ? "asc" : "desc",
                    }}
                    onSortChange={(s) => update({ sort: s.key, dir: null })}
                    caption={
                        tab === "mati"
                            ? "Stok mati per barang"
                            : "Prediksi stok habis per barang"
                    }
                    empty={
                        tab === "mati" ? (
                            <EmptyState
                                icon={Icons.circleCheck}
                                title="Tidak ada stok mati"
                                description={`Semua barang yang masih punya stok terjual dalam ${settings?.dead_days ?? 60} hari terakhir.`}
                            />
                        ) : (
                            <EmptyState
                                icon={Icons.circleCheck}
                                title="Tidak ada yang perlu dipesan"
                                description="Semua barang pada saringan ini cukup sampai kiriman pemasok berikutnya tiba."
                            />
                        )
                    }
                />
            )}
            <Pagination
                meta={data?.rows.meta}
                onPageChange={(page) => update({ page }, { resetPage: false })}
                label="barang"
            />
        </Card>
    );

    return (
        <div className="space-y-5">
            <PageHeader
                title="Prediksi Stok"
                summary="Kapan stok habis, kapan paling lambat memesan, berapa yang dipesan, dan barang yang tidak laku."
                actions={
                    <Can ability="stock-forecast.export">
                        <Button asChild variant="secondary">
                            <a
                                href={buildUrl(
                                    "/admin/reports/forecast/export",
                                    query,
                                )}
                                download
                            >
                                <Icons.download /> Unduh Excel
                            </a>
                        </Button>
                    </Can>
                }
            />

            <StatGrid>
                <StatCard
                    label="Pesan Sekarang"
                    tone={
                        summary && summary.habis + summary.pesan > 0
                            ? "danger"
                            : "neutral"
                    }
                    value={
                        summary
                            ? formatNumber(summary.habis + summary.pesan)
                            : "…"
                    }
                    hint={
                        summary
                            ? `${formatNumber(summary.habis)} sudah habis · saran ${formatNumber(summary.needing_units)} unit`
                            : undefined
                    }
                    icon={<Icons.warning />}
                    href={linkHref("/admin/reports/forecast")}
                />
                <StatCard
                    label="Pesan Minggu Ini"
                    tone={summary?.segera ? "warning" : "neutral"}
                    value={summary ? formatNumber(summary.segera) : "…"}
                    hint="Habis sebelum batas pesan + 7 hari"
                    icon={<Icons.clock />}
                    href={linkHref("/admin/reports/forecast?view=segera")}
                />
                <StatCard
                    label="Sudah Dipesan"
                    value={summary ? formatNumber(summary.dipesan) : "…"}
                    hint="Kekurangan tertutup PO/produksi berjalan"
                    icon={<Icons.truck />}
                    href={linkHref("/admin/reports/forecast?view=dipesan")}
                />
                <StatCard
                    label="Stok Mati"
                    tone={summary?.dead ? "warning" : "neutral"}
                    value={
                        summary
                            ? canSeeValue
                                ? formatRupiah(summary.stock_value)
                                : formatNumber(summary.dead)
                            : "…"
                    }
                    hint={
                        summary
                            ? `${formatNumber(summary.dead)} barang · ${formatNumber(summary.dead_units)} unit tidak laku ${settings?.dead_days ?? 60} hari`
                            : undefined
                    }
                    icon={<Icons.archive />}
                    href={linkHref("/admin/reports/forecast?tab=mati")}
                />
            </StatGrid>

            {settings ? (
                <div className="flex flex-wrap items-center gap-2">
                    <InfoPill>
                        Laju jual {settings.lookback_days} hari terakhir
                    </InfoPill>
                    <InfoPill tone="info">
                        Waktu tunggu {settings.lead_time_days} hari + pengaman{" "}
                        {settings.safety_days} hari
                    </InfoPill>
                    <InfoPill>
                        Sekali pesan untuk {settings.cover_days} hari
                    </InfoPill>
                    <Can ability="settings.update">
                        <a
                            href="/app/settings#stock_forecast"
                            className="text-xs font-medium text-brand-700 underline-offset-4 hover:underline"
                        >
                            Ubah perhitungan
                        </a>
                    </Can>
                </div>
            ) : null}

            <Tabs
                value={tab}
                onValueChange={(value) =>
                    update({
                        tab: value === "habis" ? null : value,
                        view: null,
                        sort: null,
                    })
                }
                tabs={[
                    {
                        value: "habis",
                        label: `Akan Habis${summary ? ` (${formatNumber(summary.habis + summary.pesan)})` : ""}`,
                        content: tab === "habis" ? table : null,
                    },
                    {
                        value: "mati",
                        label: `Stok Mati${summary ? ` (${formatNumber(summary.dead)})` : ""}`,
                        content: tab === "mati" ? table : null,
                    },
                ]}
            />

            <p className="text-xs leading-relaxed text-stone-400">
                Laku = barang keluar lewat Barang Keluar (pesanan), bukan opname
                atau penyesuaian. Paket bundling dihitung sebagai barang isinya.{" "}
                {tab === "mati"
                    ? "Stok mati = barang yang masih punya stok tetapi tidak terjual selama batas hari; barang yang belum pernah laku dihitung dari tanggal dibuat. Pertimbangkan diskon, bundling, atau retur ke pemasok."
                    : "Saran pesan sudah dikurangi PO terbuka (termasuk draf) dan rencana produksi, jadi aman diklik berulang tanpa memesan dua kali."}
            </p>

            <ProductSheet
                id={open}
                onClose={() => openProduct(null)}
                title={openRow?.name ?? "Kartu stok"}
                breadcrumb={
                    <>
                        Prediksi Stok <span className="text-stone-300">/</span>{" "}
                        <span className="text-ink">
                            {openRow?.sku ?? `#${open}`}
                        </span>
                    </>
                }
            />
        </div>
    );
}

"use client";

import { hasManyWarehouses, WarehouseFilter, type WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { DailyFlow, type DailyFlowPoint } from "@/components/movements/daily-flow";
import { ProductDetail } from "@/components/products/product-detail";
import { DateRangeInputs } from "@/components/reports/report-kit";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatDateTime, formatNumber, formatTime, todayIso } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface MovementRow {
  id: number;
  product_id: number;
  type: "in" | "out";
  quantity: number;
  balance_after: number;
  warehouse_balance_after?: number | null;
  warehouse?: { id: number; name: string } | null;
  description: string | null;
  created_at: string;
  bucket: string;
  is_incoming: boolean;
  is_damaged: boolean;
  bucket_label: string;
  source_key: string | null;
  source_label: string;
  source_url: string | null;
  product: { id: number; sku: string; name: string; unit: string } | null;
  user: { id: number; name: string } | null;
}

interface MovementsIndex {
  movements: Paginated<MovementRow>;
  summary: { entries: number; incoming: number; outgoing: number; net: number; products: number };
  sources: Record<string, { label: string }>;
  products: Array<{ id: number; sku: string; name: string }>;
  range: { from: string | null; to: string | null; all: boolean; label: string };
  daily: DailyFlowPoint[];
  warehouses?: WarehouseOption[];
}

const FILTER_KEYS = ["search", "product_id", "type", "bucket", "source", "from", "to", "range", "warehouse"] as const;

function shiftIso(iso: string, days: number): string {
  const date = new Date(`${iso}T00:00:00Z`);
  date.setUTCDate(date.getUTCDate() + days);
  return date.toISOString().slice(0, 10);
}

/** Pilihan cepat periode; nilai kosong = hari ini (bawaan Laravel). */
function rangePreset(get: (key: string) => string): string {
  if (get("range") === "semua") return "semua";
  const from = get("from");
  const to = get("to");
  if (!from && !to) return "hari-ini";
  const today = todayIso();
  if (to === today && from === shiftIso(today, -6)) return "7";
  if (to === today && from === shiftIso(today, -29)) return "30";
  return "";
}

function Quantity({ movement }: { movement: MovementRow }) {
  return (
    <span
      className={cn(
        "inline-flex items-center gap-1 rounded-lg px-2.5 py-1 text-sm font-semibold tabular",
        movement.is_incoming ? "bg-emerald-50 text-emerald-700" : "bg-red-50 text-red-700",
      )}
    >
      {movement.is_incoming ? <Icons.arrowDown className="size-3.5" aria-hidden="true" /> : <Icons.arrowUp className="size-3.5" aria-hidden="true" />}
      <span className="sr-only">{movement.is_incoming ? "Masuk" : "Keluar"}</span>
      {movement.is_incoming ? "+" : "−"}
      {formatNumber(movement.quantity)}
    </span>
  );
}

function SourceBadge({ movement }: { movement: MovementRow }) {
  const badge = <Badge tone="neutral">{movement.source_label}</Badge>;
  return (
    <span className="inline-flex flex-wrap items-center gap-1">
      {movement.source_url ? (
        <Link href={linkHref(movement.source_url)} onClick={(e) => e.stopPropagation()} className="inline-flex rounded-md hover:opacity-80">
          {badge}
        </Link>
      ) : (
        badge
      )}
      {movement.is_damaged ? <span className="rounded-md bg-red-50 px-1.5 py-0.5 text-[11px] text-red-700">karantina</span> : null}
    </span>
  );
}

export default function MovementsPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<MovementsIndex>("/admin/movements", query);

  const movements = data?.movements.data ?? [];
  const meta = data?.movements.meta;
  const summary = data?.summary;
  const filtered = FILTER_KEYS.some((key) => get(key));
  const preset = rangePreset(get);
  const openRow = movements.find((m) => String(m.id) === open);

  const openMovement = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });

  const setPreset = (value: string) => {
    const today = todayIso();
    if (value === "semua") update({ range: "semua", from: null, to: null });
    else if (value === "7") update({ range: null, from: shiftIso(today, -6), to: today });
    else if (value === "30") update({ range: null, from: shiftIso(today, -29), to: today });
    else update({ range: null, from: null, to: null });
  };

  const columns: Column<MovementRow>[] = [
    {
      key: "time",
      header: "Waktu",
      sortKey: "time",
      cell: (m) => (
        <div>
          <p className="text-stone-800">{formatDate(m.created_at)}</p>
          <p className="font-mono text-[11px] text-stone-400">{formatTime(m.created_at)}</p>
        </div>
      ),
    },
    {
      key: "product",
      header: "Barang",
      sortKey: "product",
      primary: true,
      cell: (m) =>
        m.product ? (
          <div className="min-w-0">
            <p className="truncate font-medium text-ink">{m.product.name}</p>
            <div className="mt-1">
              <Sku value={m.product.sku} />
            </div>
          </div>
        ) : (
          <span className="text-stone-400">Barang sudah dihapus</span>
        ),
    },
    {
      key: "source",
      header: <span title="Dokumen yang menggerakkan stok: barang masuk, keluar, retur, opname, penyesuaian, atau impor.">Sumber</span>,
      mobileLabel: "Sumber",
      sortKey: "type",
      cell: (m) => (
        <div className="min-w-0">
          <SourceBadge movement={m} />
          <p className="mt-1 max-w-xs truncate text-xs text-stone-400" title={m.description ?? undefined}>
            {m.description || "—"}
          </p>
        </div>
      ),
    },
    {
      key: "quantity",
      header: <span title="Perubahan stok: plus (+) berarti stok bertambah, minus (−) berarti berkurang.">Mutasi</span>,
      mobileLabel: "Mutasi",
      sortKey: "quantity",
      align: "right",
      cell: (m) => <Quantity movement={m} />,
    },
    {
      key: "balance",
      header: <span title="Sisa stok barang tersebut tepat setelah mutasi ini.">Saldo</span>,
      mobileLabel: "Saldo",
      sortKey: "balance",
      align: "right",
      cell: (m) => (
        <span className="tabular">
          <span className="font-semibold text-ink">{formatNumber(m.balance_after)}</span> <span className="text-[11px] text-stone-400">{m.product?.unit}</span>
          {hasManyWarehouses(data?.warehouses) && m.warehouse ? (
            <span className="block text-[11px] text-stone-500" title="Saldo gudang ini sesudah mutasi">
              {m.warehouse.name}: {formatNumber(m.warehouse_balance_after ?? 0)}
            </span>
          ) : null}
        </span>
      ),
    },
    {
      key: "user",
      header: <span title="Pengguna yang membuat atau menyetujui dokumennya.">Oleh</span>,
      mobileLabel: "Oleh",
      hideOnMobile: true,
      cell: (m) => <span className="text-stone-500">{m.user?.name ?? "—"}</span>,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Mutasi Stok"
        summary="Riwayat keluar-masuk barang dari seluruh dokumen, lengkap dengan saldo setiap saat."
        actions={
          <Can ability="movements.export">
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/movements/export", query)} download>
                <Icons.download /> Unduh Excel
              </a>
            </Button>
          </Can>
        }
      />

      <StatGrid>
        <StatCard label="Barang Masuk" tone="success" value={summary ? `+${formatNumber(summary.incoming)}` : "…"} hint="Unit bertambah pada periode ini" icon={<Icons.arrowDown />} />
        <StatCard label="Barang Keluar" tone="danger" value={summary ? `-${formatNumber(summary.outgoing)}` : "…"} hint="Unit berkurang pada periode ini" icon={<Icons.arrowUp />} />
        <StatCard
          label="Selisih Bersih"
          tone="brand"
          value={summary ? `${summary.net >= 0 ? "+" : "-"}${formatNumber(Math.abs(summary.net))}` : "…"}
          hint="Masuk dikurangi keluar"
          icon={<Icons.arrowLeftRight />}
        />
        <StatCard label="Jumlah Mutasi" value={summary ? formatNumber(summary.entries) : "…"} hint={summary ? `${formatNumber(summary.products)} barang terlibat` : undefined} icon={<Icons.list />} />
      </StatGrid>

      {data && data.daily.length > 1 ? (
        <Card>
          <CardHeader title="Masuk dan keluar per hari" description={data.range.label} />
          <CardBody>
            <DailyFlow data={data.daily} />
          </CardBody>
        </Card>
      ) : null}

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Periode"
            value={preset}
            onChange={setPreset}
            chips={[
              { value: "hari-ini", label: "Hari ini" },
              { value: "7", label: "7 hari" },
              { value: "30", label: "30 hari" },
              { value: "semua", label: "Semua" },
            ]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari barang, SKU, atau keterangan..." className="min-w-0 flex-1" />
            <Select
              aria-label="Barang"
              value={get("product_id")}
              onChange={(e) => update({ product_id: e.target.value })}
              placeholder="Semua barang"
              options={(data?.products ?? []).map((p) => ({ value: String(p.id), label: `${p.sku} — ${p.name}` }))}
              className="sm:w-56"
            />
          </Toolbar>
          <Toolbar>
            <div className="grid grid-cols-2 gap-2 sm:flex">
              <Select
                aria-label="Saldo"
                value={get("bucket")}
                onChange={(e) => update({ bucket: e.target.value })}
                placeholder="Semua saldo"
                options={[
                  { value: "good", label: "Layak jual" },
                  { value: "damaged", label: "Stok karantina" },
                ]}
                className="sm:w-40"
              />
              <Select
                aria-label="Arah mutasi"
                value={get("type")}
                onChange={(e) => update({ type: e.target.value })}
                placeholder="Masuk & keluar"
                options={[
                  { value: "in", label: "Masuk saja" },
                  { value: "out", label: "Keluar saja" },
                ]}
                className="sm:w-36"
              />
              <Select
                aria-label="Sumber"
                value={get("source")}
                onChange={(e) => update({ source: e.target.value })}
                placeholder="Semua sumber"
                options={Object.entries(data?.sources ?? {}).map(([value, source]) => ({ value, label: source.label }))}
                className="col-span-2 sm:w-48"
              />
              <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} className="col-span-2 sm:w-48" />
            </div>
            <DateRangeInputs
              from={get("from") || data?.range.from || ""}
              to={get("to") || data?.range.to || ""}
              onChange={(changes) => update({ ...changes, range: null })}
            />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, product_id: null, type: null, bucket: null, source: null, from: null, to: null, range: null, warehouse: null })}>
                <Icons.refresh /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={movements}
            columns={columns}
            rowKey={(m) => m.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(m) => openMovement(m.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : { key: "time", direction: "desc" }}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Mutasi stok"
            empty={
              <EmptyState
                icon={Icons.chart}
                title="Belum ada mutasi stok"
                description={
                  data && !data.range.all && !filtered
                    ? "Belum ada pergerakan hari ini. Setiap barang masuk, barang keluar, retur, dan penyesuaian yang disetujui akan tercatat di sini."
                    : "Setiap barang masuk, barang keluar, retur, dan penyesuaian yang disetujui akan tercatat di sini."
                }
                action={
                  preset !== "semua" ? (
                    <Button variant="secondary" onClick={() => setPreset("semua")}>
                      Lihat semua tanggal
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="mutasi" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? openMovement(null) : undefined)}
        title={openRow ? `${openRow.is_incoming ? "Masuk" : "Keluar"} ${formatNumber(openRow.quantity)} ${openRow.product?.unit ?? ""}` : "Detail mutasi"}
        breadcrumb={
          <>
            Mutasi Stok <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.product?.sku ?? `#${open}`}</span>
          </>
        }
        onExpand={openRow?.product ? () => router.push(linkHref(`/admin/products/${openRow.product_id}`)) : undefined}
      >
        {openRow ? (
          <div className="space-y-5">
            <DescriptionList
              items={[
                { label: "Waktu", value: formatDateTime(openRow.created_at) },
                { label: "Mutasi", value: <Quantity movement={openRow} /> },
                { label: "Saldo sesudahnya", value: `${formatNumber(openRow.balance_after)} ${openRow.product?.unit ?? ""}` },
                { label: "Saldo", value: openRow.bucket_label },
                { label: "Sumber", value: <SourceBadge movement={openRow} /> },
                { label: "Keterangan", value: openRow.description || "—" },
                { label: "Oleh", value: openRow.user?.name ?? "—" },
              ]}
            />
            {openRow.product ? (
              <section aria-label="Kartu stok barang" className="border-t border-line pt-4">
                <ProductDetail id={openRow.product_id} />
              </section>
            ) : (
              <p className="text-sm text-stone-400">Barang sudah dihapus.</p>
            )}
          </div>
        ) : open ? (
          <p className="text-sm text-stone-500">Mutasi ini tidak ada di halaman yang sedang tampil.</p>
        ) : null}
      </Sheet>
    </div>
  );
}

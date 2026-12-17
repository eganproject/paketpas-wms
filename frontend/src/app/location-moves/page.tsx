"use client";

import Link from "next/link";
import { useState } from "react";
import { hasManyWarehouses, warehouseFilterDef } from "@/components/domain/warehouse";
import { Sku } from "@/components/domain/product";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { LocationPicker } from "@/components/locations/location-picker";
import { locationOptions, type LocationMoveRow, type LocationMovesIndex, type PutawayRow } from "@/components/locations/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterBar } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

/**
 * Putaway & pindah rak (LocationMoveController::index). Tab Antrean: barang
 * yang belum ditempatkan di rak, bisa langsung di-putaway per baris. Tab
 * Riwayat: dokumen putaway / pindah lokasi.
 */
export default function LocationMovesPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<LocationMovesIndex>("/admin/location-moves", query);
  const tab = get("tab") === "riwayat" ? "riwayat" : "antrean";
  const [selected, setSelected] = useState<Array<string | number>>([]);
  const multi = hasManyWarehouses(data?.warehouses);
  const warehouseName = (id: number) => data?.warehouses.find((w) => w.id === id)?.name;

  const queueRows = data?.queue?.data ?? [];
  const selectedRows = queueRows.filter((row) => selected.includes(row.key));
  const selectedWarehouse = selectedRows[0]?.warehouse_id;
  const sameWarehouse = selectedRows.every((row) => row.warehouse_id === selectedWarehouse);

  const queueColumns: Column<PutawayRow>[] = [
    {
      key: "product",
      header: "Barang",
      sortKey: "product",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <Link href={`/products/detail?id=${row.product_id}`} className="block truncate font-medium text-ink underline-offset-4 hover:underline">
            {row.name}
          </Link>
          <div className="mt-0.5 flex flex-wrap items-center gap-1.5">
            <Sku value={row.sku} />
            {multi ? <span className="text-[11px] text-stone-500">{warehouseName(row.warehouse_id)}</span> : null}
          </div>
        </div>
      ),
    },
    {
      key: "unplaced",
      header: "Belum di rak",
      sortKey: "unplaced",
      align: "right",
      mobileLabel: "Belum di rak",
      cell: (row) => (
        <span className="tabular">
          <span className="font-semibold text-ink">{formatNumber(row.unplaced)}</span> <span className="text-[11px] text-stone-400">{row.unit}</span>
          {row.unplaced_damaged > 0 ? <span className="block text-[11px] text-red-600">+{formatNumber(row.unplaced_damaged)} karantina</span> : null}
        </span>
      ),
    },
    {
      key: "putaway",
      header: "Simpan ke rak",
      mobileLabel: "Simpan ke rak",
      cell: (row) => (can("location-moves.create") && row.unplaced > 0 ? <QuickPutaway row={row} data={data} /> : null),
    },
  ];

  const moveColumns: Column<LocationMoveRow>[] = [
    {
      key: "code",
      header: "Dokumen",
      sortKey: "date",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <Link href={`/location-moves/detail?id=${row.id}`} className="font-mono text-sm font-semibold text-ink underline-offset-4 hover:underline">
            {row.code}
          </Link>
          <p className="mt-0.5 text-xs text-stone-500">
            {formatDate(row.date)}
            {multi && row.warehouse ? ` · ${row.warehouse.name}` : ""}
            {row.user ? ` · ${row.user.name}` : ""}
          </p>
        </div>
      ),
    },
    { key: "kind", header: "Jenis", cell: (row) => <Badge tone={row.kind === "putaway" ? "info" : "neutral"}>{row.kind_label}</Badge> },
    { key: "items", header: "Baris", align: "right", hideOnMobile: true, cell: (row) => <span className="tabular text-stone-600">{formatNumber(row.items_count ?? 0)}</span> },
    { key: "quantity", header: "Unit", align: "right", mobileLabel: "Unit", cell: (row) => <span className="tabular font-semibold text-ink">{formatNumber(Number(row.items_sum_quantity ?? 0))}</span> },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Putaway & Pindah Rak"
        summary="Tempatkan barang yang baru masuk ke rak, atau pindahkan barang antar rak. Saldo gudang tidak berubah, hanya letaknya."
        actions={
          <Can ability="location-moves.create">
            <Button asChild variant="primary">
              <Link href="/location-moves/create">
                <Icons.plus /> Pindah Lokasi
              </Link>
            </Button>
          </Can>
        }
      />

      <div className="flex gap-1 border-b border-line" role="tablist" aria-label="Tampilan">
        {[
          { value: "antrean", label: "Antrean Putaway", count: data?.queue_count },
          { value: "riwayat", label: "Riwayat" },
        ].map((t) => (
          <button
            key={t.value}
            type="button"
            role="tab"
            aria-selected={tab === t.value}
            onClick={() => {
              setSelected([]);
              update({ tab: t.value === "antrean" ? null : t.value, sort: null, dir: null, page: null });
            }}
            className={cn(
              "relative px-3 py-2.5 text-sm font-medium transition-colors",
              tab === t.value ? "text-ink after:absolute after:inset-x-1 after:-bottom-px after:h-0.5 after:rounded-full after:bg-ink" : "text-stone-500 hover:text-ink",
            )}
          >
            {t.label}
            {t.count ? <Badge tone="warning" className="ml-1.5">{formatNumber(t.count)}</Badge> : null}
          </button>
        ))}
      </div>

      <Card className="overflow-hidden">
        <FilterBar
          search={tab === "antrean" ? "Cari SKU, nama, atau barcode…" : "Cari nomor dokumen, SKU, atau nama barang…"}
          filters={[
            warehouseFilterDef(data?.warehouses),
            ...(tab === "riwayat"
              ? [
                  { kind: "date" as const, label: "Tanggal" },
                  {
                    kind: "select" as const,
                    key: "kind",
                    label: "Jenis",
                    options: [
                      { value: "putaway", label: "Putaway" },
                      { value: "move", label: "Pindah lokasi" },
                    ],
                  },
                ]
              : []),
          ]}
          actions={
            tab === "antrean" && selectedRows.length ? (
              <Button asChild variant="secondary" size="sm" disabled={!sameWarehouse}>
                <Link href={`/location-moves/create?warehouse=${selectedWarehouse}&${selectedRows.map((r) => `products[]=${r.product_id}`).join("&")}`}>
                  <Icons.packageOpen /> Putaway {selectedRows.length} terpilih
                </Link>
              </Button>
            ) : null
          }
        />

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : tab === "antrean" ? (
          <DataTable
            rows={queueRows}
            columns={queueColumns}
            rowKey={(row) => row.key}
            loading={isLoading || (isFetching && !data)}
            selectable={can("location-moves.create")}
            selected={selected}
            onSelectedChange={setSelected}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Barang yang belum ditempatkan di rak"
            empty={<EmptyState icon={Icons.circleCheck} title="Semua barang sudah di rak" description="Barang masuk tanpa lokasi, retur, hasil produksi, dan kiriman antar gudang akan muncul di sini untuk di-putaway." />}
          />
        ) : (
          <DataTable
            rows={data?.moves?.data ?? []}
            columns={moveColumns}
            rowKey={(row) => row.id}
            loading={isLoading || (isFetching && !data)}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Riwayat putaway dan pindah lokasi"
            empty={<EmptyState icon={Icons.move} title="Belum ada riwayat" description="Putaway dan pindah lokasi tercatat di sini." />}
          />
        )}
        <Pagination meta={tab === "antrean" ? data?.queue?.meta : data?.moves?.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label={tab === "antrean" ? "barang" : "dokumen"} />
      </Card>
    </div>
  );
}

/** Putaway satu baris langsung dari antrean: pilih/scan rak, jumlah, simpan. */
function QuickPutaway({ row, data }: { row: PutawayRow; data: LocationMovesIndex | undefined }) {
  const action = useAdminAction({ followRedirect: false });
  const [location, setLocation] = useState(row.suggested_location_id ? String(row.suggested_location_id) : "");
  const [quantity, setQuantity] = useState<number | "">(row.unplaced);
  const options = locationOptions(data?.locations, row.warehouse_id);

  const save = () =>
    action.mutate({
      method: "POST",
      path: "/admin/location-moves",
      body: {
        warehouse_id: row.warehouse_id,
        stay: 1,
        items: [{ product_id: row.product_id, to_location_id: location, quantity, bucket: "good" }],
      },
    });

  return (
    <div className="flex flex-wrap items-center gap-2" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
      <LocationPicker options={options} value={location} onChange={setLocation} size="sm" label={`Rak untuk ${row.sku}`} className="w-36" placeholder="Rak…" />
      <Input
        type="number"
        inputMode="numeric"
        min={1}
        max={row.unplaced}
        value={quantity}
        onChange={(e) => setQuantity(e.target.value === "" ? "" : Number(e.target.value))}
        aria-label={`Jumlah ${row.sku}`}
        className="h-8 w-20 text-xs"
      />
      <Button size="sm" onClick={save} loading={action.isPending} disabled={!location || !quantity}>
        <Icons.check /> Simpan
      </Button>
      {row.suggested_location_code && String(row.suggested_location_id) === location ? <span className="text-[11px] text-stone-400">saran</span> : null}
    </div>
  );
}

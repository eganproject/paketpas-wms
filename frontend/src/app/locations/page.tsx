"use client";

import { CapacityMeter } from "@/components/locations/capacity";
import Link from "next/link";
import { useState } from "react";
import { hasManyWarehouses, warehouseFilterDef } from "@/components/domain/warehouse";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { LocationBulkModal, LocationModal } from "@/components/locations/location-forms";
import { LocationLabelMenu } from "@/components/locations/label-menu";
import type { LocationRow, LocationsIndex } from "@/components/locations/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterBar } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatNumber } from "@/lib/format";

/** Master lokasi rak per gudang (LocationController::index). */
export default function LocationsPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<LocationsIndex>("/admin/locations", query);
  const [editing, setEditing] = useState<LocationRow | "new" | null>(null);
  const [bulk, setBulk] = useState(false);
  const [selected, setSelected] = useState<Array<string | number>>([]);
  const rows = data?.locations.data ?? [];
  const multi = hasManyWarehouses(data?.warehouses);
  const canManage = can("locations.manage");
  const stats = data?.stats;

  const columns: Column<LocationRow>[] = [
    {
      key: "code",
      header: "Lokasi",
      sortKey: "code",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <Link href={`/locations/detail?id=${row.id}`} className="font-mono text-sm font-semibold text-ink underline-offset-4 hover:underline">
              {row.code}
            </Link>
            {!row.is_active ? <Badge tone="danger">Nonaktif</Badge> : null}
            {row.type !== "storage" ? <Badge tone="info">{row.type_label}</Badge> : null}
          </div>
          <p className="truncate text-[11px] text-stone-500">
            {[row.zone ? `Zona ${row.zone}` : null, row.name, multi ? row.warehouse?.name : null].filter(Boolean).join(" · ") || "—"}
          </p>
        </div>
      ),
    },
    { key: "sequence", header: "Urutan", sortKey: "sequence", align: "right", hideOnMobile: true, cell: (row) => <span className="tabular text-stone-500">{formatNumber(row.pick_sequence)}</span> },
    { key: "capacity", header: "Terisi", mobileLabel: "Terisi", hideOnMobile: false, cell: (row) => <CapacityMeter capacity={row.capacity} compact /> },
    { key: "skus", header: "SKU", sortKey: "skus", align: "right", mobileLabel: "SKU", cell: (row) => <span className="tabular text-stone-700">{formatNumber(row.sku_count)}</span> },
    {
      key: "units",
      header: "Isi",
      sortKey: "units",
      align: "right",
      mobileLabel: "Isi",
      cell: (row) =>
        row.units || row.damaged_units ? (
          <span className="tabular">
            <span className="font-semibold text-ink">{formatNumber(row.units)}</span>
            {row.damaged_units ? <span className="ml-1 text-xs text-red-600">+{formatNumber(row.damaged_units)} karantina</span> : null}
          </span>
        ) : (
          <Badge tone="neutral">Kosong</Badge>
        ),
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (row) =>
        canManage ? (
          <div onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
            <Button variant="ghost" size="icon-sm" aria-label={`Ubah lokasi ${row.code}`} title="Ubah" onClick={() => setEditing(row)}>
              <Icons.pencil />
            </Button>
          </div>
        ) : null,
    },
  ];

  const labelQuery = selected.length ? { ids: selected.map(Number) } : { ...query, scope: "filtered" };

  return (
    <div className="space-y-5">
      <PageHeader
        title="Lokasi Rak"
        summary="Kode lokasi rak/bin di dalam gudang. Stok tiap barang tercatat per lokasi; yang belum ditempatkan menunggu putaway."
        actions={
          <>
            <LocationLabelMenu query={labelQuery} layouts={data?.layouts} label={selected.length ? `Cetak Label (${selected.length})` : "Cetak Label"} disabled={!rows.length} />
            <Can ability="locations.manage">
              <Button variant="secondary" onClick={() => setBulk(true)}>
                <Icons.layers /> Buat Massal
              </Button>
              <Button onClick={() => setEditing("new")}>
                <Icons.plus /> Tambah Lokasi
              </Button>
            </Can>
          </>
        }
      />

      <StatGrid>
        <StatCard label="Lokasi aktif" value={stats ? formatNumber(stats.active) : "…"} hint={stats ? `${formatNumber(stats.locations)} lokasi tercatat` : undefined} icon={<Icons.mapPin />} />
        <StatCard label="Lokasi terisi" value={stats ? formatNumber(stats.filled) : "…"} hint={stats ? `${formatNumber(Math.max(0, stats.locations - stats.filled))} kosong${stats.nearly_full ? ` · ${formatNumber(stats.nearly_full)} hampir penuh` : ""}` : undefined} icon={<Icons.package />} />
        <StatCard
          label="Belum ditempatkan"
          tone={stats && stats.unplaced_units > 0 ? "warning" : "neutral"}
          value={stats ? formatNumber(stats.unplaced_units) : "…"}
          hint={stats ? `${formatNumber(stats.unplaced_skus)} SKU menunggu putaway` : undefined}
          href={can("location-moves.view") ? "/location-moves" : undefined}
          icon={<Icons.packageOpen />}
        />
      </StatGrid>

      <Card className="overflow-hidden">
        <FilterBar
          search="Cari kode lokasi, zona, atau keterangan…"
          chips={{
            key: "fill",
            label: "Isi lokasi",
            chips: [
              { value: "filled", label: "Terisi" },
              { value: "empty", label: "Kosong" },
            ],
          }}
          filters={[
            warehouseFilterDef(data?.warehouses),
            { kind: "select", key: "zone", label: "Zona", options: (data?.zones ?? []).map((z) => ({ value: z, label: z })) },
            { kind: "select", key: "type", label: "Jenis", options: Object.entries(data?.types ?? {}).map(([value, label]) => ({ value, label })) },
            {
              kind: "select",
              key: "status",
              label: "Status",
              options: [
                { value: "active", label: "Aktif" },
                { value: "inactive", label: "Nonaktif" },
              ],
            },
          ]}
          actions={
            <Button asChild variant="ghost" size="sm">
              <a href={buildUrl("/admin/locations/export", query)} download>
                <Icons.download /> Excel
              </a>
            </Button>
          }
        >
          <Input
            key={get("product")}
            aria-label="Cari lokasi yang berisi barang"
            placeholder="Berisi barang (SKU/nama)…"
            defaultValue={get("product")}
            onKeyDown={(e) => {
              if (e.key === "Enter") update({ product: (e.target as HTMLInputElement).value || null });
            }}
            className="h-9 sm:w-56"
          />
        </FilterBar>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(row) => row.id}
            loading={isLoading || (isFetching && !data)}
            selectable
            selected={selected}
            onSelectedChange={setSelected}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar lokasi rak"
            empty={
              <EmptyState
                icon={Icons.mapPin}
                title="Belum ada lokasi rak"
                description="Buat lokasi satu per satu, atau sekaligus dengan pola zona-rak-tingkat (mis. A-01-01 s/d A-10-04)."
                action={
                  canManage ? (
                    <Button variant="primary" onClick={() => setBulk(true)}>
                      <Icons.layers /> Buat Massal
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={data?.locations.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="lokasi" />
      </Card>

      {editing ? <LocationModal location={editing === "new" ? null : editing} data={data} onClose={() => setEditing(null)} /> : null}
      {bulk ? <LocationBulkModal data={data} onClose={() => setBulk(false)} /> : null}
    </div>
  );
}

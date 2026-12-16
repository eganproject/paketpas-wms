"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Icons } from "@/components/icons";
import { CartonLabelMenu } from "@/components/cartons/carton-label-menu";
import { cartonProductName, type CartonRow, type CartonsIndex } from "@/components/cartons/types";
import { Sku } from "@/components/domain/product";
import { asRecord } from "@/components/inbounds/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Select } from "@/components/ui/input";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";

const FILTER_KEYS = ["search", "status", "inbound", "product", "warehouse"] as const;

/**
 * Daftar koli. Kolom cari juga menerima hasil scan QR koli (kode atau
 * alamatnya): bila cocok persis, Laravel langsung mengarahkan ke kolinya.
 */
export default function CartonsPage() {
  const router = useRouter();
  const { query, get, update } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<CartonsIndex>("/admin/cartons", query);

  const rows = data?.cartons.data ?? [];
  const meta = data?.cartons.meta;
  const counts = asRecord(data?.status_counts);
  const filtered = FILTER_KEYS.some((key) => get(key));
  const total = (counts.sealed ?? 0) + (counts.opened ?? 0);

  const columns: Column<CartonRow>[] = [
    {
      key: "code",
      header: "Kode Koli",
      sortKey: "code",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <p className="font-mono text-sm font-semibold text-ink">{row.code}</p>
          <p className="mt-0.5 text-xs text-stone-500">
            Koli {row.sequence} dari {row.sequence_total}
          </p>
        </div>
      ),
    },
    {
      key: "product",
      header: "Barang",
      mobileLabel: "Barang",
      cell: (row) => (
        <div className="min-w-0">
          <p className="truncate text-sm text-stone-800">{cartonProductName(row)}</p>
          {row.product ? <Sku value={row.product.sku} /> : null}
        </div>
      ),
    },
    {
      key: "quantity",
      header: "Isi",
      sortKey: "quantity",
      align: "right",
      mobileLabel: "Isi",
      cell: (row) => (
        <span className="tabular font-semibold text-ink">
          {formatNumber(row.quantity)} <span className="text-xs font-normal text-stone-400">{row.product?.unit}</span>
        </span>
      ),
    },
    {
      key: "inbound",
      header: "Penerimaan",
      mobileLabel: "Penerimaan",
      cell: (row) =>
        row.inbound ? (
          <div className="min-w-0">
            <p className="font-mono text-xs text-stone-700">{row.inbound.code}</p>
            <p className="text-xs text-stone-500">
              {formatDate(row.inbound.date)} · {row.inbound.supplier?.name || "Tanpa pemasok"}
            </p>
          </div>
        ) : (
          <span className="text-stone-400">—</span>
        ),
    },
    ...(data?.warehouses?.length
      ? [
          {
            key: "warehouse",
            header: "Gudang",
            mobileLabel: "Gudang",
            cell: (row: CartonRow) => <span className="text-sm text-stone-700">{row.warehouse?.name ?? "—"}</span>,
          },
        ]
      : []),
    {
      key: "status",
      header: "Status",
      sortKey: "status",
      cell: (row) => (
        <Badge tone={row.is_sealed ? "success" : "neutral"} dot>
          {row.status_label}
        </Badge>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Koli"
        summary="Setiap koli dari penerimaan barang punya kode QR sendiri. Scan QR koli di kolom cari (atau dari kamera HP) untuk melihat asal dan riwayatnya."
        actions={rows.length ? <CartonLabelMenu query={{ ...query, scope: "filtered", page: null }} label="Cetak Label (hasil saringan)" /> : null}
      />

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status koli"
            value={get("status")}
            onChange={(status) => update({ status })}
            chips={[
              { value: "", label: "Semua", count: data ? total : undefined },
              { value: "sealed", label: "Utuh", count: data ? (counts.sealed ?? 0) : undefined },
              { value: "opened", label: "Sudah dibuka", count: data ? (counts.opened ?? 0) : undefined },
            ]}
          />
          <Toolbar className="items-end">
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Scan QR koli, atau cari kode koli, SKU, nama barang, nomor penerimaan..." className="min-w-0 flex-1" autoFocus />
            {data?.warehouses?.length ? (
              <Select
                aria-label="Gudang"
                value={get("warehouse")}
                onChange={(e) => update({ warehouse: e.target.value || null })}
                options={[{ value: "", label: "Semua gudang" }, ...data.warehouses.map((w) => ({ value: String(w.id), label: w.name }))]}
                className="w-full sm:w-48"
              />
            ) : null}
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null, inbound: null, product: null, warehouse: null })}>
                <Icons.close /> Reset
              </Button>
            ) : null}
          </Toolbar>
          {get("inbound") ? (
            <p className="text-xs text-stone-500">
              Menampilkan koli dari satu penerimaan.{" "}
              <Link href={linkHref(`/admin/inbounds/${get("inbound")}`)} className="font-medium text-ink underline underline-offset-4">
                Buka dokumennya
              </Link>
            </p>
          ) : null}
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(row) => row.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(row) => router.push(linkHref(`/admin/cartons/${row.id}`))}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar koli"
            empty={
              <EmptyState
                icon={Icons.packageOpen}
                title={filtered ? "Koli tidak ditemukan" : "Belum ada koli"}
                description={
                  filtered
                    ? "Coba kata kunci atau status lain."
                    : "Isi 'Isi per Koli' di master barang, lalu terima barangnya per koli di Barang Masuk. Kode QR tiap koli dibuat saat penerimaan disetujui."
                }
              />
            }
          />
        )}
        <Pagination meta={meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="koli" />
      </Card>
    </div>
  );
}

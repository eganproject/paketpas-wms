"use client";

import { hasManyWarehouses, WarehouseFilter, type WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { DateRangeFilter, StatusBadge, toneFromVariant } from "@/components/adjustments/shared";
import { ReturnSheetBody } from "@/components/returns/return-detail";
import { FOREIGN_STATUSES, type ReturnReceipt } from "@/components/returns/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface ReturnsIndex {
  returns: Paginated<ReturnReceipt>;
  warehouses?: WarehouseOption[];
  marketplaces: string[];
}

const TYPES = [
  { value: "regular", label: "Non-marketplace" },
  { value: "marketplace", label: "Marketplace" },
];

const STATUSES = [
  { value: "draft", label: "Draft" },
  { value: "posted", label: "Diterima" },
];

const FOREIGN = [{ value: "any", label: "Ada barang bukan milik kita" }, ...FOREIGN_STATUSES.map((s) => ({ value: s.value, label: `Barang asing: ${s.label}` }))];

const needsScan = (r: ReturnReceipt) => r.is_editable && r.requires_resi_scan && !r.is_resi_verified;

function Hint({ label, text }: { label: string; text: string }) {
  return (
    <span className="inline-flex items-center gap-1" title={text}>
      {label}
      <Icons.info className="size-3 text-stone-300" aria-hidden="true" />
      <span className="sr-only">{text}</span>
    </span>
  );
}

export default function ReturnsPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<ReturnsIndex>("/admin/returns", query);
  const remove = useAdminAction({ followRedirect: false });

  const rows = data?.returns.data ?? [];
  const meta = data?.returns.meta;
  const filtered = ["search", "status", "type", "marketplace", "foreign", "from", "to", "range", "warehouse"].some((k) => get(k));
  const openRow = rows.find((r) => String(r.id) === open);
  const openDoc = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });

  const onDelete = async (r: ReturnReceipt) => {
    const ok = await confirm({ title: "Hapus dokumen retur ini?", description: `Draft ${r.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/returns/${r.id}` }, { onSuccess: () => openDoc(null) });
  };

  const createButton = (
    <Button asChild>
      <Link href="/returns/create">
        <Icons.plus /> Buat Dokumen
      </Link>
    </Button>
  );

  const columns: Column<ReturnReceipt>[] = [
    {
      key: "date",
      header: "Dokumen",
      sortKey: "date",
      primary: true,
      cell: (r) => (
        <div>
          <p className="font-mono text-sm font-medium text-ink">{r.code}</p>
          <p className="text-xs text-stone-400">{formatDate(r.date)}</p>
          {hasManyWarehouses(data?.warehouses) && r.warehouse ? <p className="truncate text-xs text-stone-500">{r.warehouse.name}</p> : null}
        </div>
      ),
    },
    {
      key: "sender",
      header: "Pengirim",
      sortKey: "sender",
      cell: (r) => (
        <div className="min-w-0">
          <p className="text-sm text-stone-800">{r.sender}</p>
          {r.tracking_number ? <p className="break-all font-mono text-[11px] text-stone-400">{r.tracking_number}</p> : null}
        </div>
      ),
    },
    {
      key: "type",
      header: <Hint label="Jenis" text="Marketplace = paket retur dari pembeli online yang discan. Manual = retur lain yang diinput langsung." />,
      mobileLabel: "Jenis",
      sortKey: "type",
      cell: (r) => (r.is_marketplace ? <Badge tone="dark">{r.marketplace}</Badge> : <Badge tone="neutral">Non-marketplace</Badge>),
    },
    {
      key: "reason",
      header: <Hint label="Alasan" text="Alasan barang dikembalikan, mis. salah kirim, rusak, atau batal." />,
      mobileLabel: "Alasan",
      sortKey: "reason",
      hideOnMobile: true,
      cell: (r) => <span className="text-sm text-stone-600">{r.reason || "-"}</span>,
    },
    {
      key: "quantity",
      header: <Hint label="Total Unit" text="Jumlah unit yang dikembalikan." />,
      mobileLabel: "Total unit",
      sortKey: "quantity",
      align: "right",
      cell: (r) => <span className="text-sm font-semibold text-ink tabular">{formatNumber(r.items_sum_quantity)}</span>,
    },
    {
      key: "status",
      header: <Hint label="Status" text="Draft masih bisa diubah. Menunggu = perlu persetujuan. Disetujui = stok sudah diperbarui." />,
      mobileLabel: "Status",
      sortKey: "status",
      cell: (r) => (
        <div className="flex flex-col items-start gap-1">
          {needsScan(r) ? (
            <Badge tone="neutral">
              <Icons.key className="size-3" aria-hidden="true" /> Perlu scan resi
            </Badge>
          ) : r.is_editable && r.condition_pending ? (
            <Badge tone="warning" title="Isi kondisi tiap barang (layak jual, karantina, hilang) sebelum diproses">
              <Icons.warning className="size-3" aria-hidden="true" /> Periksa kondisi
            </Badge>
          ) : (
            <StatusBadge doc={r} />
          )}
          {r.foreign_status ? (
            <Badge tone={toneFromVariant(r.foreign_status_variant)} title="Barang bukan milik kita">
              Barang asing · {r.foreign_status_label}
            </Badge>
          ) : null}
        </div>
      ),
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (r) => (
        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          {needsScan(r) && can("returns.scan") ? (
            <Button asChild size="sm" title="Scan resi retur">
              <Link href={`/returns/detail/scan?id=${r.id}`}>
                <Icons.search /> Scan
              </Link>
            </Button>
          ) : null}
          <Button asChild variant="ghost" size="icon-sm" aria-label={`Detail ${r.code}`} className="hidden sm:inline-flex">
            <Link href={`/returns/detail?id=${r.id}`}>
              <Icons.eye />
            </Link>
          </Button>
          {can("returns.update") && r.is_editable ? (
            <Button asChild variant="ghost" size="icon-sm" aria-label={`Ubah ${r.code}`} className="hidden sm:inline-flex">
              <Link href={`/returns/detail/edit?id=${r.id}`}>
                <Icons.pencil />
              </Link>
            </Button>
          ) : null}
          {can("returns.delete") && r.is_editable ? (
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${r.code}`} className="hidden hover:text-red-600 sm:inline-flex" onClick={() => onDelete(r)}>
              <Icons.trash />
            </Button>
          ) : null}
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Penerimaan Retur"
        summary="Barang yang dikembalikan pembeli, dari marketplace maupun pengiriman biasa."
        actions={
          <>
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/returns/export", query)} download title="Unduh dokumen retur dan detail barang sesuai saringan yang aktif">
                <Icons.download /> Unduh Excel
              </a>
            </Button>
            <Can ability="returns.create">
              <Button asChild variant="secondary">
                <Link href="/returns/marketplace">
                  <Icons.scanBarcode /> Buka Stasiun Retur
                </Link>
              </Button>
              {createButton}
            </Can>
          </>
        }
      />

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nomor dokumen, pengirim, resi, atau pesanan..." className="min-w-0 flex-1" />
            <WarehouseFilter warehouses={data?.warehouses} value={get("warehouse")} onChange={(warehouse) => update({ warehouse })} />
            <div className="grid grid-cols-2 gap-2 sm:flex sm:flex-wrap">
              <Select aria-label="Jenis" value={get("type")} onChange={(e) => update({ type: e.target.value })} placeholder="Semua jenis" options={TYPES} className="sm:w-40" />
              <Select
                aria-label="Toko"
                value={get("marketplace")}
                onChange={(e) => update({ marketplace: e.target.value })}
                placeholder="Semua toko"
                options={(data?.marketplaces ?? []).map((m) => ({ value: m, label: m }))}
                className="sm:w-36"
              />
              <Select aria-label="Status" value={get("status")} onChange={(e) => update({ status: e.target.value })} placeholder="Semua status" options={STATUSES} className="sm:w-36" />
              <Select aria-label="Isi paket" value={get("foreign")} onChange={(e) => update({ foreign: e.target.value })} placeholder="Semua isi paket" options={FOREIGN} className="sm:w-56" />
            </div>
          </Toolbar>
          <div className="flex flex-wrap items-end justify-between gap-3">
            <DateRangeFilter label="Tanggal retur" get={get} update={update} />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null, type: null, marketplace: null, foreign: null, from: null, to: null, range: null, warehouse: null })}>
                <Icons.close /> Reset
              </Button>
            ) : null}
          </div>
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(r) => r.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(r) => openDoc(r.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : { key: "date", direction: "desc" }}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar penerimaan retur"
            empty={
              <EmptyState
                icon={Icons.returnArrow}
                title="Belum ada dokumen retur"
                description="Catat barang yang dikembalikan pembeli agar stok kembali akurat."
                action={can("returns.create") ? createButton : null}
              />
            }
          />
        )}
        <Pagination meta={meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="dokumen" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? openDoc(null) : undefined)}
        title={openRow?.code ?? "Detail retur"}
        description={openRow ? `${formatDate(openRow.date)} · ${openRow.sender}` : undefined}
        breadcrumb={
          <>
            Penerimaan Retur <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.code ?? `#${open}`}</span>
          </>
        }
        wide
        onExpand={open ? () => router.push(`/returns/detail?id=${open}`) : undefined}
      >
        {open ? <ReturnSheetBody id={open} /> : null}
      </Sheet>
    </div>
  );
}

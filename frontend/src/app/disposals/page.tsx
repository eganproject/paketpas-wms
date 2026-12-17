"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Sku } from "@/components/domain/product";
import { DateRangeFilter, StatusBadge, toneFromVariant } from "@/components/adjustments/shared";
import { DisposalSheetBody } from "@/components/disposals/disposal-detail";
import { DISPOSAL_ACTIONS, RETURN_STATUSES, type Disposal } from "@/components/disposals/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { Tabs } from "@/components/ui/tabs";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatDate, formatDateTime, formatNumber } from "@/lib/format";
import { adminToApp, linkHref } from "@/lib/routes";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

type Tab = "saldo" | "masuk" | "riwayat" | "pemasok";

interface DamagedProduct {
  id: number;
  sku: string;
  name: string;
  unit: string;
  category: string | null;
  stock: number;
  damaged_stock: number;
  /** Sejak kapan barang ini ada di karantina tanpa putus. */
  quarantined_since?: string | null;
  quarantine_days?: number | null;
}

interface IncomingMovement {
  id: number;
  product_id: number;
  quantity: number;
  balance_after: number;
  created_at: string;
  source_label: string;
  source_url: string | null;
  product?: { id: number; sku: string; name: string; unit: string; damaged_stock: number } | null;
  user?: { id: number; name: string } | null;
  reference?: { code?: string | null } | null;
}

interface DisposalsIndex {
  tab: Tab;
  damaged: Paginated<DamagedProduct> | null;
  incoming: Paginated<IncomingMovement> | null;
  returns: Paginated<Disposal> | null;
  disposals: Paginated<Disposal> | null;
  suppliers: Array<{ id: number; name: string }>;
  alertDays: number;
  quarantineAlertDays?: number;
  overdueIds?: number[];
  summary: { open_returns: number; overdue_returns: number; units: number; skus: number; aged?: number; pending: number; documents: number };
}

const TABS: Tab[] = ["saldo", "masuk", "riwayat", "pemasok"];

/** Paginator per tab punya awalan sendiri (Listing::param): stok_sort, masuk, retur_dir, dst. */
const PREFIX: Record<Tab, string> = { saldo: "stok", masuk: "masuk", pemasok: "retur", riwayat: "dokumen" };
const DEFAULT_SORT: Record<Tab, string | null> = { saldo: "damaged", masuk: null, pemasok: "date", riwayat: "date" };

const SOURCES = [
  { value: "inbound", label: "Penerimaan Barang" },
  { value: "return", label: "Penerimaan Retur" },
  { value: "adjustment", label: "Penyesuaian Stok" },
  { value: "disposal", label: "Stok Karantina" },
];

const BUCKETS = [
  { value: "damaged", label: "Stok karantina" },
  { value: "good", label: "Stok layak jual" },
];

function appHref(path: string | null | undefined): string | null {
  if (!path) return null;
  const app = adminToApp(path);
  return app ? linkHref(app) : null;
}

function ReturnSettings({ alertDays }: { alertDays: number }) {
  const [days, setDays] = useState(String(alertDays));
  const [error, setError] = useState<string | null>(null);
  const action = useAdminAction({ followRedirect: false, onError: (e) => setError(e.errors?.alert_days?.[0] ?? e.message) });
  return (
    <form
      className="flex flex-wrap items-center gap-2 text-sm text-stone-600"
      onSubmit={(e) => {
        e.preventDefault();
        setError(null);
        action.mutate({ method: "POST", path: "/admin/disposals/return-settings", body: { alert_days: days } });
      }}
    >
      <label htmlFor="alert_days">Batas terlambat</label>
      <Input id="alert_days" type="number" inputMode="numeric" min={1} max={365} required value={days} onChange={(e) => setDays(e.target.value)} className="w-20 text-right tabular" aria-invalid={error ? true : undefined} />
      <span>hari</span>
      <Button type="submit" variant="secondary" size="sm" loading={action.isPending}>
        Simpan
      </Button>
      {error ? <p className="w-full text-xs font-medium text-red-600">{error}</p> : null}
    </form>
  );
}

export default function DisposalsPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<DisposalsIndex>("/admin/disposals", query);

  const requested = get("tab") as Tab;
  const tab: Tab = TABS.includes(requested) ? requested : (data?.tab ?? (["from", "to", "bucket", "action"].some((k) => get(k)) ? "riwayat" : "saldo"));
  const prefix = PREFIX[tab];
  const loading = isLoading || (isFetching && !data);

  const switchTab = (value: string) => router.push(`/disposals?tab=${value}`);
  const openDoc = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });
  const sortState = () => {
    const key = get(`${prefix}_sort`) || DEFAULT_SORT[tab];
    return key ? { key, direction: (get(`${prefix}_dir`) || (get(`${prefix}_sort`) ? "asc" : "desc")) === "asc" ? ("asc" as const) : ("desc" as const) } : undefined;
  };
  const onSort = (s: { key: string; direction: "asc" | "desc" }) => update({ [`${prefix}_sort`]: s.key, [`${prefix}_dir`]: s.direction, [prefix]: null }, { resetPage: false });
  const filter = (changes: Record<string, string | null>) => update({ ...changes, [prefix]: null }, { resetPage: false });
  const paginate = (page: number) => update({ [prefix]: page }, { resetPage: false });

  const summary = data?.summary;
  const overdue = new Set(data?.overdueIds ?? []);
  const allDocs = [...(data?.returns?.data ?? []), ...(data?.disposals?.data ?? [])];
  const openRow = allDocs.find((d) => String(d.id) === open);

  const tangani = (productId: number) => (
    <Button asChild variant="secondary" size="sm">
      <Link href={`/disposals/create?product=${productId}`}>Tangani</Link>
    </Button>
  );
  const agedDays = data?.quarantineAlertDays ?? 30;

  /** Tombol cepat: form langsung terbuka dengan barang dan tindakannya terisi. */
  const quickActions = (productId: number) => (
    <div className="flex flex-wrap justify-end gap-1">
      <Button asChild variant="secondary" size="sm">
        <Link href={`/disposals/create?product=${productId}&action=dibuang`}>Buang</Link>
      </Button>
      <Button asChild variant="secondary" size="sm">
        <Link href={`/disposals/create?product=${productId}&action=dirakit_ulang`}>Rakit ulang</Link>
      </Button>
      <Button asChild variant="secondary" size="sm">
        <Link href={`/disposals/create?product=${productId}&action=dikembalikan`}>Retur pemasok</Link>
      </Button>
    </div>
  );

  /* ------------------------------------------------------------ saldo -- */
  const saldoColumns: Column<DamagedProduct>[] = [
    {
      key: "name",
      header: "Barang",
      sortKey: "name",
      primary: true,
      cell: (p) => (
        <div className="min-w-0">
          <Link href={`/products/detail?id=${p.id}`} className="text-sm font-medium text-ink underline-offset-4 hover:underline" onClick={(e) => e.stopPropagation()}>
            {p.name}
          </Link>
          <div className="mt-1">
            <Sku value={p.sku} />
          </div>
        </div>
      ),
    },
    { key: "category", header: "Kategori", sortKey: "category", cell: (p) => <span className="text-sm text-stone-500">{p.category || "-"}</span> },
    {
      key: "damaged",
      header: "Stok Karantina",
      sortKey: "damaged",
      align: "right",
      cell: (p) => (
        <span>
          <span className="text-sm font-semibold text-red-600 tabular">{formatNumber(p.damaged_stock)}</span> <span className="text-xs text-stone-400">{p.unit}</span>
        </span>
      ),
    },
    { key: "stock", header: "Stok Layak Jual", sortKey: "stock", align: "right", cell: (p) => <span className="text-sm text-stone-600 tabular">{formatNumber(p.stock)}</span> },
    {
      key: "since",
      header: "Lama Ditahan",
      sortKey: "since",
      cell: (p) => {
        if (p.quarantine_days === null || p.quarantine_days === undefined) return <span className="text-sm text-stone-400">-</span>;
        const aged = p.quarantine_days >= agedDays;
        return (
          <div className="text-sm">
            <span className={cn("tabular", aged ? "font-semibold text-red-600" : "text-stone-700")}>{p.quarantine_days === 0 ? "Hari ini" : `${formatNumber(p.quarantine_days)} hari`}</span>
            {aged ? <p className="text-xs font-medium text-red-600">Perlu diputuskan</p> : p.quarantined_since ? <p className="text-xs text-stone-400">sejak {formatDate(p.quarantined_since)}</p> : null}
          </div>
        );
      },
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (p) => (
        <div className="flex items-center justify-end gap-1">
          {can("disposals.create") ? quickActions(p.id) : null}
          <Button asChild variant="ghost" size="icon-sm" aria-label={`Kartu stok karantina ${p.sku}`} title="Kartu stok karantina">
            <Link href={`/movements?bucket=damaged&search=${encodeURIComponent(p.sku)}&range=semua`}>
              <Icons.eye />
            </Link>
          </Button>
        </div>
      ),
    },
  ];

  /* ------------------------------------------------------------ masuk -- */
  const masukColumns: Column<IncomingMovement>[] = [
    { key: "time", header: "Waktu", cell: (m) => <span className="whitespace-nowrap text-sm text-stone-600">{formatDateTime(m.created_at)}</span> },
    {
      key: "product",
      header: "Barang",
      primary: true,
      cell: (m) =>
        m.product ? (
          <div className="min-w-0">
            <Link href={`/products/detail?id=${m.product.id}`} className="text-sm font-medium text-ink underline-offset-4 hover:underline">
              {m.product.name}
            </Link>
            <div className="mt-1">
              <Sku value={m.product.sku} />
            </div>
          </div>
        ) : (
          <span className="text-sm text-stone-400">-</span>
        ),
    },
    {
      key: "source",
      header: "Asal",
      cell: (m) => {
        const href = appHref(m.source_url);
        return (
          <div className="text-sm text-stone-700">
            {m.source_label}
            {href ? (
              <Link href={href} className="block font-mono text-xs text-stone-500 underline-offset-4 hover:underline">
                {m.reference?.code ?? "Lihat dokumen"}
              </Link>
            ) : null}
          </div>
        );
      },
    },
    {
      key: "quantity",
      header: "Masuk",
      align: "right",
      cell: (m) => (
        <span className="text-sm font-semibold text-red-600 tabular">
          +{formatNumber(m.quantity)} <span className="text-xs font-normal text-stone-400">{m.product?.unit}</span>
        </span>
      ),
    },
    { key: "balance", header: "Saldo Karantina", align: "right", cell: (m) => <span className="text-sm text-stone-600 tabular">{formatNumber(m.balance_after)}</span> },
    { key: "user", header: "Oleh", hideOnMobile: true, cell: (m) => <span className="text-sm text-stone-600">{m.user?.name ?? "-"}</span> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (m) => (m.product && m.product.damaged_stock > 0 && can("disposals.create") ? <div className="flex justify-end">{tangani(m.product_id)}</div> : null),
    },
  ];

  /* ---------------------------------------------------------- pemasok -- */
  const returnColumns: Column<Disposal>[] = [
    {
      key: "date",
      header: "Dokumen",
      sortKey: "date",
      primary: true,
      cell: (d) => (
        <div>
          <p className="font-mono text-sm font-medium text-ink">{d.code}</p>
          <p className="text-xs text-stone-400">
            {formatDate(d.date)} · {d.bucket_label}
          </p>
        </div>
      ),
    },
    { key: "supplier", header: "Pemasok", cell: (d) => <span className="text-sm text-stone-700">{d.supplier?.name ?? "-"}</span> },
    {
      key: "shipped",
      header: "Dikirim",
      sortKey: "shipped",
      cell: (d) => {
        const late = overdue.has(d.id);
        return (
          <div className="text-sm text-stone-600">
            {d.shipped_at ? formatDate(d.shipped_at) : "-"}
            {d.tracking_number ? (
              <p className="font-mono text-xs text-stone-400">
                {d.courier ? `${d.courier} · ` : ""}
                {d.tracking_number}
              </p>
            ) : null}
            {d.days_with_supplier !== null && d.days_with_supplier !== undefined ? (
              <p className={cn("text-xs", late ? "font-medium text-red-600" : "text-stone-400")}>{d.days_with_supplier} hari di pemasok</p>
            ) : null}
          </div>
        );
      },
    },
    { key: "quantity", header: "Dikirim (unit)", mobileLabel: "Dikirim", sortKey: "quantity", align: "right", cell: (d) => <span className="text-sm tabular">{formatNumber(d.total_quantity)}</span> },
    { key: "replaced", header: "Diganti", align: "right", cell: (d) => <span className="text-sm text-emerald-700 tabular">{formatNumber(d.replaced_quantity)}</span> },
    { key: "rejected", header: "Ditolak", align: "right", cell: (d) => <span className="text-sm text-red-600 tabular">{formatNumber(d.rejected_quantity)}</span> },
    { key: "outstanding", header: "Sisa Ditunggu", align: "right", cell: (d) => <span className="text-sm font-semibold text-ink tabular">{formatNumber(d.outstanding_quantity)}</span> },
    {
      key: "status",
      header: "Status",
      sortKey: "status",
      cell: (d) => (
        <div>
          {d.return_status_label ? <Badge tone={toneFromVariant(d.return_status_variant)}>{d.return_status_label}</Badge> : null}
          {overdue.has(d.id) ? <p className="mt-1 text-xs font-medium text-red-600">Terlambat</p> : null}
        </div>
      ),
    },
  ];

  /* ---------------------------------------------------------- riwayat -- */
  const historyColumns: Column<Disposal>[] = [
    {
      key: "date",
      header: "Dokumen",
      sortKey: "date",
      primary: true,
      cell: (d) => (
        <div>
          <p className="font-mono text-sm font-medium text-ink">{d.code}</p>
          <p className="text-xs text-stone-400">{formatDate(d.date)}</p>
        </div>
      ),
    },
    { key: "bucket", header: "Saldo Asal", sortKey: "bucket", cell: (d) => <Badge tone={d.is_from_damaged ? "danger" : "neutral"}>{d.bucket_label}</Badge> },
    {
      key: "action",
      header: "Tindakan",
      sortKey: "action",
      cell: (d) => (
        <div className="text-sm text-stone-700">
          {d.action_label}
          {d.supplier ? <p className="text-xs text-stone-400">{d.supplier.name}</p> : null}
        </div>
      ),
    },
    { key: "items", header: "Barang", sortKey: "items", align: "right", cell: (d) => <span className="text-sm text-stone-600 tabular">{formatNumber(d.items_count)}</span> },
    { key: "quantity", header: "Total Unit", sortKey: "quantity", align: "right", cell: (d) => <span className="text-sm font-semibold text-ink tabular">{formatNumber(d.items_sum_quantity)}</span> },
    { key: "user", header: "Dibuat Oleh", hideOnMobile: true, cell: (d) => <span className="text-sm text-stone-600">{d.user?.name ?? "-"}</span> },
    {
      key: "status",
      header: "Status",
      sortKey: "status",
      cell: (d) => (
        <div>
          <StatusBadge doc={d} />
          {d.tracks_supplier_return ? <p className="mt-1 text-xs text-stone-400">{d.return_status_label}</p> : null}
        </div>
      ),
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (d) => (
        <Button asChild variant="ghost" size="icon-sm" aria-label={`Detail ${d.code}`} onClick={(e) => e.stopPropagation()}>
          <Link href={`/disposals/detail?id=${d.id}`}>
            <Icons.eye />
          </Link>
        </Button>
      ),
    },
  ];

  const resetButton = (keys: string[]) =>
    keys.some((k) => get(k)) ? (
      <Button variant="ghost" onClick={() => filter(Object.fromEntries(keys.map((k) => [k, null])))}>
        <Icons.close /> Reset
      </Button>
    ) : null;

  const tableCard = (filters: React.ReactNode, table: React.ReactNode, meta: Paginated<unknown>["meta"] | undefined, label: string) => (
    <Card className="overflow-hidden">
      {filters ? <div className="space-y-3 border-b border-line p-3 sm:p-4">{filters}</div> : null}
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : table}
      <Pagination meta={meta} onPageChange={paginate} label={label} />
    </Card>
  );

  const content: Record<Tab, React.ReactNode> = {
    saldo:
      tab === "saldo"
        ? tableCard(
            <>
              <FilterChips
                label="Lama ditahan"
                value={get("umur") === "lama" ? "lama" : ""}
                onChange={(umur) => filter({ umur: umur || null })}
                chips={[
                  { value: "", label: "Semua", count: summary?.skus ?? null },
                  { value: "lama", label: `Lebih dari ${agedDays} hari`, count: summary?.aged ?? null },
                ]}
              />
              <Toolbar>
                <SearchInput value={get("search")} onChange={(search) => filter({ search })} placeholder="Cari SKU atau nama barang…" className="min-w-0 flex-1 sm:max-w-sm" />
                {resetButton(["search", "umur"])}
              </Toolbar>
            </>,
            <DataTable
              rows={data?.damaged?.data ?? []}
              columns={saldoColumns}
              rowKey={(p) => p.id}
              loading={loading}
              sort={sortState()}
              onSortChange={onSort}
              caption="Stok karantina"
              empty={
                <EmptyState
                  icon={Icons.circleCheck}
                  title={get("umur") === "lama" ? `Tidak ada barang yang ditahan lebih dari ${agedDays} hari` : "Karantina kosong"}
                  description="Barang rusak masuk ke karantina otomatis dari penerimaan barang, penerimaan retur, stok opname, dan temuan saat QC."
                />
              }
            />,
            data?.damaged?.meta,
            "barang",
          )
        : null,
    masuk:
      tab === "masuk"
        ? tableCard(
            <>
              <Toolbar>
                <SearchInput value={get("search")} onChange={(search) => filter({ search })} placeholder="Cari SKU, nama barang, atau nomor dokumen…" className="min-w-0 flex-1 sm:max-w-sm" />
                <Select aria-label="Asal" value={get("source")} onChange={(e) => filter({ source: e.target.value })} placeholder="Semua asal" options={SOURCES} className="sm:w-56" />
              </Toolbar>
              <div className="flex flex-wrap items-end justify-between gap-3">
                <DateRangeFilter label="Tanggal masuk" get={get} update={(changes) => filter(changes as Record<string, string | null>)} />
                {resetButton(["search", "source", "from", "to", "range"])}
              </div>
            </>,
            <DataTable
              rows={data?.incoming?.data ?? []}
              columns={masukColumns}
              rowKey={(m) => m.id}
              loading={loading}
              caption="Masuk karantina"
              empty={
                <EmptyState
                  icon={Icons.clipboard}
                  title="Tidak ada barang masuk karantina"
                  description="Barang rusak dari penerimaan barang, penerimaan retur, stok opname, dan temuan saat QC tercatat di sini. Coba ubah rentang tanggalnya."
                />
              }
            />,
            data?.incoming?.meta,
            "catatan",
          )
        : null,
    pemasok:
      tab === "pemasok" ? (
        <div className="space-y-4">
          <div
            className={cn(
              "flex flex-wrap items-center justify-between gap-3 rounded-2xl border px-4 py-3",
              (summary?.overdue_returns ?? 0) > 0 ? "border-red-200 bg-red-50" : "border-line bg-white",
            )}
          >
            <p className={cn("text-sm", (summary?.overdue_returns ?? 0) > 0 ? "text-red-800" : "text-stone-600")}>
              {(summary?.overdue_returns ?? 0) > 0 ? (
                <>
                  <Icons.warning className="mr-1 inline size-4 align-[-3px]" aria-hidden="true" />
                  <span className="font-semibold">{summary?.overdue_returns} retur terlambat</span>: sudah lebih dari {data?.alertDays} hari di pemasok, atau belum dikirim selama itu.{" "}
                  <Link href="/disposals?tab=pemasok&return_status=overdue" className="font-medium underline underline-offset-4">
                    Lihat
                  </Link>
                </>
              ) : (
                <>Tidak ada retur yang terlambat. Retur ditandai terlambat setelah {data?.alertDays ?? "-"} hari.</>
              )}
            </p>
            {data ? (
              <Can ability="disposals.approve">
                <ReturnSettings key={data.alertDays} alertDays={data.alertDays} />
              </Can>
            ) : null}
          </div>
          {tableCard(
            <Toolbar>
              <SearchInput value={get("search")} onChange={(search) => filter({ search })} placeholder="Cari nomor dokumen, catatan, atau pemasok…" className="min-w-0 flex-1 sm:max-w-xs" />
              <div className="grid grid-cols-2 gap-2 sm:flex">
                <Select
                  aria-label="Status retur"
                  value={get("return_status") || "open"}
                  onChange={(e) => filter({ return_status: e.target.value })}
                  options={[
                    { value: "open", label: "Belum selesai" },
                    { value: "overdue", label: `Terlambat (lebih dari ${data?.alertDays ?? 14} hari)` },
                    ...Object.entries(RETURN_STATUSES).map(([value, label]) => ({ value, label })),
                    { value: "all", label: "Semua status" },
                  ]}
                  className="sm:w-56"
                />
                <Select
                  aria-label="Pemasok"
                  value={get("supplier_id")}
                  onChange={(e) => filter({ supplier_id: e.target.value })}
                  placeholder="Semua pemasok"
                  options={(data?.suppliers ?? []).map((s) => ({ value: String(s.id), label: s.name }))}
                  className="sm:w-56"
                />
              </div>
              {resetButton(["search", "return_status", "supplier_id"])}
            </Toolbar>,
            <DataTable
              rows={data?.returns?.data ?? []}
              columns={returnColumns}
              rowKey={(d) => d.id}
              loading={loading}
              onRowClick={(d) => openDoc(d.id)}
              activeKey={open ? Number(open) : null}
              sort={sortState()}
              onSortChange={onSort}
              caption="Retur ke pemasok"
              empty={<EmptyState icon={Icons.truck} title="Tidak ada retur ke pemasok" description='Retur muncul di sini setelah dokumen "Dikembalikan ke pemasok" diproses.' />}
            />,
            data?.returns?.meta,
            "retur",
          )}
        </div>
      ) : null,
    riwayat:
      tab === "riwayat"
        ? tableCard(
            <>
              <Toolbar>
                <SearchInput value={get("search")} onChange={(search) => filter({ search })} placeholder="Cari nomor dokumen, catatan, atau pemasok…" className="min-w-0 flex-1 sm:max-w-sm" />
                <div className="grid grid-cols-2 gap-2 sm:flex">
                  <Select aria-label="Saldo asal" value={get("bucket")} onChange={(e) => filter({ bucket: e.target.value })} placeholder="Semua saldo asal" options={BUCKETS} className="sm:w-48" />
                  <Select
                    aria-label="Tindakan"
                    value={get("action")}
                    onChange={(e) => filter({ action: e.target.value })}
                    placeholder="Semua tindakan"
                    options={Object.entries(DISPOSAL_ACTIONS).map(([value, label]) => ({ value, label }))}
                    className="sm:w-56"
                  />
                </div>
              </Toolbar>
              <div className="flex flex-wrap items-end justify-between gap-3">
                <DateRangeFilter label="Tanggal pengeluaran" get={get} update={(changes) => filter(changes as Record<string, string | null>)} />
                {resetButton(["search", "bucket", "action", "from", "to", "range"])}
              </div>
            </>,
            <DataTable
              rows={data?.disposals?.data ?? []}
              columns={historyColumns}
              rowKey={(d) => d.id}
              loading={loading}
              onRowClick={(d) => openDoc(d.id)}
              activeKey={open ? Number(open) : null}
              sort={sortState()}
              onSortChange={onSort}
              caption="Riwayat pengeluaran"
              empty={<EmptyState icon={Icons.clipboard} title="Belum ada pengeluaran" description="Buat dokumen untuk mengeluarkan barang dari gudang di luar penjualan." />}
            />,
            data?.disposals?.meta,
            "dokumen",
          )
        : null,
  };

  const count = (value: number | undefined) => (value === undefined ? null : <span className="ml-1 text-xs font-normal text-stone-400 tabular">{formatNumber(value)}</span>);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Stok Karantina"
        summary="Barang rusak ditahan di sini sampai diputuskan: dibuang, dirakit ulang, diperbaiki, atau diretur ke pemasok."
        actions={
          <>
            <Button asChild variant="secondary">
              <a href={buildUrl("/admin/disposals/export", { ...query, buka: null, tab })} download title="Unduh isi tab yang sedang terbuka sesuai saringan">
                <Icons.download /> Unduh Excel
              </a>
            </Button>
            <Can ability="disposals.create">
              <Button asChild variant="secondary">
                <Link href="/disposals/create?bucket=good">
                  <Icons.logout /> Keluarkan Barang Layak Jual
                </Link>
              </Button>
              <Button asChild>
                <Link href="/disposals/create">
                  <Icons.plus /> Tangani Barang Karantina
                </Link>
              </Button>
            </Can>
          </>
        }
      />

      <StatGrid className="lg:grid-cols-4">
        <StatCard label="Unit di Karantina" value={summary ? formatNumber(summary.units) : "-"} hint="Masih tersimpan di gudang" tone={summary && summary.units > 0 ? "danger" : "neutral"} icon={<Icons.warning />} />
        <StatCard label="Jenis Barang" value={summary ? formatNumber(summary.skus) : "-"} hint="SKU yang punya stok karantina" icon={<Icons.package />} />
        <StatCard
          label="Perlu Diputuskan"
          value={summary ? formatNumber(summary.aged ?? 0) : "-"}
          hint={`Ditahan lebih dari ${agedDays} hari`}
          tone={summary && (summary.aged ?? 0) > 0 ? "warning" : "neutral"}
          icon={<Icons.clock />}
        />
        <StatCard label="Menunggu Persetujuan" value={summary ? formatNumber(summary.pending) : "-"} hint="Dokumen pengeluaran" tone={summary && summary.pending > 0 ? "warning" : "neutral"} icon={<Icons.clock />} />
      </StatGrid>

      <Tabs
        value={tab}
        onValueChange={switchTab}
        tabs={[
          { value: "saldo", label: <>Stok Karantina{count(summary?.skus)}</>, content: content.saldo },
          { value: "masuk", label: "Masuk Karantina", content: content.masuk },
          { value: "riwayat", label: <>Riwayat Pengeluaran{count(summary?.documents)}</>, content: content.riwayat },
          { value: "pemasok", label: <>Retur ke Pemasok{count(summary?.open_returns)}</>, content: content.pemasok },
        ]}
      />

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? openDoc(null) : undefined)}
        title={openRow?.code ?? "Detail dokumen"}
        description={openRow ? `${openRow.action_label} · ${formatDate(openRow.date)}` : undefined}
        breadcrumb={
          <>
            Stok Karantina <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.code ?? `#${open}`}</span>
          </>
        }
        wide
        onExpand={open ? () => router.push(`/disposals/detail?id=${open}`) : undefined}
      >
        {open ? <DisposalSheetBody id={open} /> : null}
      </Sheet>
    </div>
  );
}

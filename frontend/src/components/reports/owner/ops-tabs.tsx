"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Bars } from "@/components/ui/charts";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState } from "@/components/ui/feedback";
import { Pagination } from "@/components/ui/pagination";
import { StatCard } from "@/components/ui/stat";
import { formatDate, formatDateTime, formatRelative } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import { cn } from "@/lib/utils";
import { formatDecimal } from "@/components/reports/report-kit";
import { hours, MiniBar, n, pct, ProductCell, rp, sortProps, TableCard, type OwnerProduct, type Paginated, type TabProps } from "./shared";

/* ---------------------------------------------------------------- kirim --- */

interface ShipDay {
  day: string;
  label: string;
  total: number;
  on_time: number;
  late: number;
  overdue: number;
  pending: number;
}

interface LateRow {
  tracking_number: string;
  order_number: string | null;
  courier: string | null;
  ship_by: string;
  shipped_at: string | null;
  late_hours: number;
  status: "telat" | "lewat";
}

export interface ShippingData {
  days: ShipDay[];
  late: Paginated<LateRow>;
  totals: { total: number; on_time: number; late: number; overdue: number; pending: number; rate: number | null; avg_late_hours: number | null };
}

const LATE_STATUS = {
  telat: { label: "Telat dikirim", className: "bg-amber-50 text-amber-700" },
  lewat: { label: "Belum dikirim", className: "bg-red-50 text-red-700" },
} as const;

/** Batang bertumpuk per hari: tepat, telat, lewat, menunggu. */
function ShipStack({ day }: { day: ShipDay }) {
  const total = Math.max(1, day.total);
  const parts = [
    { value: day.on_time, className: "bg-emerald-500" },
    { value: day.late, className: "bg-amber-400" },
    { value: day.overdue, className: "bg-red-500" },
    { value: day.pending, className: "bg-stone-200" },
  ];
  return (
    <div className="flex h-1.5 w-24 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
      {parts.map((part, index) => (part.value ? <div key={index} className={part.className} style={{ width: `${(part.value / total) * 100}%` }} /> : null))}
    </div>
  );
}

export function ShippingTab({ data, update, rangeLabel }: TabProps<ShippingData> & { rangeLabel: string }) {
  const t = data.totals;
  const dash = (value: number, className: string) => <span className={cn("tabular", value ? className : "text-stone-300")}>{value ? n(value) : "—"}</span>;

  const dayColumns: Column<ShipDay>[] = [
    { key: "label", header: "Tanggal", primary: true, cell: (r) => <span className="whitespace-nowrap text-ink">{r.label}</span> },
    { key: "total", header: "Resi", align: "right", cell: (r) => <span className="font-semibold tabular">{n(r.total)}</span> },
    { key: "on_time", header: "Tepat", align: "right", cell: (r) => dash(r.on_time, "text-emerald-700") },
    { key: "late", header: "Telat", align: "right", cell: (r) => dash(r.late, "text-amber-700") },
    { key: "overdue", header: "Lewat", align: "right", cell: (r) => dash(r.overdue, "font-semibold text-red-600") },
    { key: "pending", header: "Menunggu", align: "right", cell: (r) => dash(r.pending, "text-stone-500") },
    { key: "bar", header: <span className="sr-only">Komposisi</span>, hideOnMobile: true, cell: (r) => <ShipStack day={r} /> },
  ];

  const lateColumns: Column<LateRow>[] = [
    {
      key: "tracking",
      header: "Resi",
      primary: true,
      cell: (r) => (
        <div>
          <Link href={`/orders?search=${encodeURIComponent(r.tracking_number)}&range=semua`} className="font-mono text-ink underline-offset-4 hover:underline">
            {r.tracking_number}
          </Link>
          <p className="text-xs text-stone-500">
            {r.courier || "—"}
          </p>
        </div>
      ),
    },
    {
      key: "status",
      header: "Status",
      cell: (r) => {
        const meta = LATE_STATUS[r.status] ?? { label: r.status, className: "bg-stone-100 text-stone-700" };
        return <span className={cn("inline-flex rounded-md px-2 py-0.5 text-xs font-medium whitespace-nowrap", meta.className)}>{meta.label}</span>;
      },
    },
    { key: "ship_by", header: "Batas Kirim", cell: (r) => <span className="whitespace-nowrap text-stone-600">{formatDateTime(r.ship_by)}</span> },
    { key: "shipped_at", header: "Dikirim", cell: (r) => <span className="whitespace-nowrap text-stone-600">{r.shipped_at ? formatDateTime(r.shipped_at) : "—"}</span> },
    { key: "late", header: "Telat", align: "right", cell: (r) => <span className="font-semibold whitespace-nowrap text-red-600 tabular">{hours(r.late_hours)}</span> },
  ];

  return (
    <div className="space-y-5">
      <div className="grid grid-cols-2 gap-3 xl:grid-cols-5">
        <StatCard label="Tepat Waktu" tone="brand" value={pct(t.rate)} hint={`${n(t.on_time)} resi tepat waktu`} icon={<Icons.circleCheck />} />
        <StatCard label="Telat Dikirim" tone={t.late ? "warning" : "neutral"} value={n(t.late)} hint="Berangkat setelah batas kirim" icon={<Icons.clock />} />
        <StatCard label="Lewat Batas" tone={t.overdue ? "danger" : "neutral"} value={n(t.overdue)} hint="Belum berangkat, sudah lewat batas" href={linkHref("/admin/orders?deadline=overdue")} icon={<Icons.warning />} />
        <StatCard label="Belum Jatuh Tempo" value={n(t.pending)} hint="Belum dikirim, masih ada waktu" icon={<Icons.calendar />} />
        <StatCard label="Rata-rata Telat" value={t.avg_late_hours ? hours(Math.round(t.avg_late_hours)) : "—"} hint="Dari resi yang telat atau lewat batas" icon={<Icons.history />} />
      </div>
      <p className="text-xs text-stone-500">
        Dihitung dari resi yang batas kirimnya jatuh pada {rangeLabel} dan tidak dibatalkan. Saat berangkat = saat dokumen keluarnya disetujui di Serah Terima Paket. Tepat waktu dihitung dari
        resi yang sudah bisa dinilai (sudah dikirim, atau sudah lewat batas).
      </p>

      <TableCard title="Per Tanggal Batas Kirim">
        <DataTable
          rows={data.days}
          columns={dayColumns}
          rowKey={(r) => r.day}
          caption="Ketepatan kirim per tanggal batas kirim"
          dense
          empty={<EmptyState icon={Icons.clock} title="Tidak ada resi bertenggat" description="Belum ada resi yang batas kirimnya jatuh di periode ini." />}
        />
        {data.days.length ? (
          <div className="flex flex-wrap gap-3 border-t border-line px-4 py-2 text-[11px] text-stone-500" aria-hidden="true">
            <span className="inline-flex items-center gap-1"><span className="size-2 rounded-sm bg-emerald-500" /> Tepat</span>
            <span className="inline-flex items-center gap-1"><span className="size-2 rounded-sm bg-amber-400" /> Telat</span>
            <span className="inline-flex items-center gap-1"><span className="size-2 rounded-sm bg-red-500" /> Lewat</span>
            <span className="inline-flex items-center gap-1"><span className="size-2 rounded-sm bg-stone-200" /> Menunggu</span>
          </div>
        ) : null}
      </TableCard>

      <TableCard title="Resi Telat & Lewat Batas">
        <DataTable
          rows={data.late.data}
          columns={lateColumns}
          rowKey={(r) => r.tracking_number}
          caption="Resi telat dan lewat batas"
          dense
          empty={<EmptyState icon={Icons.circleCheck} title="Tidak ada yang telat" description="Semua resi pada periode ini berangkat sebelum batas kirimnya." />}
        />
        <Pagination meta={data.late.meta} onPageChange={(page) => update({ telat: page }, { resetPage: false })} label="resi" />
      </TableCard>
    </div>
  );
}

/* --------------------------------------------------------------- barang --- */

export interface ProductsData {
  best: Paginated<{ product: OwnerProduct; units: number; orders: number; revenue: number }>;
  idle: Paginated<{ product: OwnerProduct; stock: number; last_out: string | null }>;
}

export function ProductsTab({ data, get, update, openProduct, rangeLabel }: TabProps<ProductsData> & { rangeLabel: string }) {
  return (
    <div className="grid gap-5 xl:grid-cols-2">
      <TableCard title="Barang Terlaris" description={`Unit terjual di marketplace pada ${rangeLabel}. Kandidat produksi ulang.`}>
        <DataTable
          rows={data.best.data}
          rowKey={(r) => r.product.id}
          caption="Barang terlaris"
          dense
          onRowClick={(r) => openProduct(r.product.id)}
          {...sortProps(get, update, "laris", { key: "units", direction: "desc" })}
          columns={[
            { key: "product", header: "Barang", primary: true, cell: (r) => <ProductCell product={r.product} onOpen={openProduct} /> },
            { key: "units", header: "Terjual", sortKey: "units", align: "right", cell: (r) => <span className="font-semibold tabular">{n(r.units)}</span> },
            { key: "revenue", header: "Omzet", sortKey: "revenue", align: "right", cell: (r) => <span className="whitespace-nowrap tabular">{r.revenue > 0 ? rp(r.revenue) : "—"}</span> },
            { key: "stock", header: "Stok", align: "right", cell: (r) => <span className="text-stone-600 tabular">{r.product.is_bundle ? "Paket" : n(r.product.stock)}</span> },
          ]}
          empty={<EmptyState icon={Icons.package} title="Belum ada barang terjual" description="Coba lebarkan periodenya." />}
        />
        <Pagination meta={data.best.meta} onPageChange={(page) => update({ laris: page }, { resetPage: false })} label="barang" />
      </TableCard>

      <TableCard title="Tidak Laku" description="Masih ada stok, tetapi tidak terjual sama sekali pada periode ini. Kandidat diobral.">
        <DataTable
          rows={data.idle.data}
          rowKey={(r) => r.product.id}
          caption="Barang tidak laku"
          dense
          onRowClick={(r) => openProduct(r.product.id)}
          {...sortProps(get, update, "diam", { key: "stock", direction: "desc" }, ["last_out"])}
          columns={[
            { key: "product", header: "Barang", primary: true, cell: (r) => <ProductCell product={r.product} onOpen={openProduct} /> },
            { key: "stock", header: "Stok", sortKey: "stock", align: "right", cell: (r) => <span className="font-semibold tabular">{n(r.stock)}</span> },
            {
              key: "last_out",
              header: "Terakhir Terjual",
              sortKey: "last_out",
              cell: (r) => <span className="whitespace-nowrap text-stone-600">{r.last_out ? `${formatDate(r.last_out)} (${formatRelative(r.last_out)})` : "Belum pernah"}</span>,
            },
          ]}
          empty={<EmptyState icon={Icons.circleCheck} title="Semua barang bergerak" description="Setiap barang yang punya stok terjual paling tidak sekali." />}
        />
        <Pagination meta={data.idle.meta} onPageChange={(page) => update({ diam: page }, { resetPage: false })} label="barang" />
      </TableCard>
    </div>
  );
}

/* ---------------------------------------------------------------- retur --- */

export interface ReturnsData {
  products: Paginated<{ product: OwnerProduct; units: number; good: number; damaged: number; sold: number; rate: number | null }>;
  reasons: Array<{ reason: string; receipts: number }>;
  totals: { receipts: number; marketplace: number; units: number; good: number; damaged: number; sold: number; rate: number | null; foreign_receipts: number; foreign_units: number };
}

export function ReturnsTab({ data, get, update, openProduct }: TabProps<ReturnsData>) {
  const t = data.totals;
  const maxReason = Math.max(1, ...data.reasons.map((r) => r.receipts));
  return (
    <div className="space-y-5">
      <div className="grid grid-cols-2 gap-3 xl:grid-cols-5">
        <StatCard label="Persentase Retur" tone="brand" value={pct(t.rate)} hint={`${n(t.units)} dari ${n(t.sold)} unit terjual`} icon={<Icons.returnArrow />} />
        <StatCard label="Dokumen Retur" value={n(t.receipts)} hint={`${n(t.marketplace)} dari marketplace`} icon={<Icons.receipt />} />
        <StatCard label="Kembali Baik" tone={t.good ? "success" : "neutral"} value={n(t.good)} hint="Unit masuk lagi ke stok jual" icon={<Icons.circleCheck />} />
        <StatCard label="Rusak" tone={t.damaged ? "danger" : "neutral"} value={n(t.damaged)} hint="Unit masuk stok rusak" icon={<Icons.packageX />} />
        <StatCard label="Barang Asing" tone={t.foreign_units ? "warning" : "neutral"} value={n(t.foreign_units)} hint={`${n(t.foreign_receipts)} paket berisi barang bukan milik kita`} icon={<Icons.warning />} />
      </div>
      <p className="text-xs text-stone-500">Persentase retur = unit yang diretur dibagi unit terjual di marketplace pada periode yang sama. Dokumen retur dihitung menurut tanggal dokumennya.</p>

      <div className="grid gap-5 xl:grid-cols-3">
        <Card className="h-fit">
          <CardHeader title="Alasan Retur" />
          <CardBody>
            {data.reasons.length ? (
              <ul className="space-y-2.5">
                {data.reasons.map((row) => (
                  <li key={row.reason}>
                    <div className="flex justify-between gap-3 text-sm">
                      <span className="text-stone-700">{row.reason}</span>
                      <span className="font-semibold tabular">{n(row.receipts)}</span>
                    </div>
                    <div className="mt-1">
                      <MiniBar value={row.receipts} max={maxReason} />
                    </div>
                  </li>
                ))}
              </ul>
            ) : (
              <p className="py-6 text-center text-sm text-stone-400">Belum ada retur pada periode ini.</p>
            )}
          </CardBody>
        </Card>

        <TableCard title="Retur per Barang" className="xl:col-span-2">
          <DataTable
            rows={data.products.data}
            rowKey={(r) => r.product.id}
            caption="Retur per barang"
            dense
            onRowClick={(r) => openProduct(r.product.id)}
            {...sortProps(get, update, "page", { key: "units", direction: "desc" })}
            columns={[
              { key: "product", header: "Barang", primary: true, cell: (r) => <ProductCell product={r.product} onOpen={openProduct} /> },
              { key: "units", header: "Retur", sortKey: "units", align: "right", cell: (r) => <span className="font-semibold tabular">{n(r.units)}</span> },
              { key: "good", header: "Baik", align: "right", cell: (r) => <span className={cn("tabular", r.good ? "text-emerald-700" : "text-stone-300")}>{r.good ? n(r.good) : "—"}</span> },
              { key: "damaged", header: "Rusak", sortKey: "damaged", align: "right", cell: (r) => <span className={cn("tabular", r.damaged ? "text-red-600" : "text-stone-300")}>{r.damaged ? n(r.damaged) : "—"}</span> },
              { key: "sold", header: "Terjual", align: "right", cell: (r) => <span className="text-stone-600 tabular">{n(r.sold)}</span> },
              {
                key: "rate",
                header: <span title="Unit retur dibagi unit terjual pada periode yang sama. Kosong bila tidak ada penjualan.">% Retur</span>,
                mobileLabel: "% Retur",
                sortKey: "rate",
                align: "right",
                cell: (r) => <span className={cn("font-semibold tabular", (r.rate ?? 0) >= 10 ? "text-red-600" : "text-ink")}>{pct(r.rate)}</span>,
              },
            ]}
            empty={<EmptyState icon={Icons.returnArrow} title="Belum ada retur" description="Tidak ada retur yang disetujui pada periode ini." />}
          />
          <Pagination meta={data.products.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="barang" />
        </TableCard>
      </div>
    </div>
  );
}

/* ----------------------------------------------------------------- stok --- */

type BucketKey = "0-30" | "31-60" | "61-90" | "90+" | "never";

export interface AgingData {
  buckets: Record<BucketKey, { key: BucketKey; label: string; products: number; units: number; stock_value?: number }>;
  rows: Paginated<{ product: OwnerProduct; stock: number; cost?: number | null; stock_value?: number | null; last_out: string | null; age: number | null; bucket: BucketKey }>;
  totals: { products: number; units: number; damaged: number; idle_units: number; stock_value?: number; idle_stock_value?: number; missing_cost: number };
}

const AGE_TONE: Record<BucketKey, string> = { "0-30": "text-emerald-700", "31-60": "text-ink", "61-90": "text-amber-700", "90+": "text-red-600", never: "text-red-600" };
const AGE_BAR: Record<BucketKey, string> = { "0-30": "bg-emerald-500", "31-60": "bg-stone-400", "61-90": "bg-amber-500", "90+": "bg-red-500", never: "bg-red-300" };

export function AgingTab({ data, get, update, openProduct }: TabProps<AgingData>) {
  const t = data.totals;
  const active = get("umur");
  const buckets = Object.values(data.buckets);
  const totalUnits = Math.max(1, buckets.reduce((sum, b) => sum + b.units, 0));

  return (
    <div className="space-y-5">
      <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
        <StatCard label="Nilai Stok" tone="brand" value={rp(t.stock_value)} hint={`${n(t.units)} unit di ${n(t.products)} barang`} icon={<Icons.package />} />
        <StatCard
          label="Barang Tanpa HPP"
          tone={t.missing_cost ? "warning" : "neutral"}
          value={n(t.missing_cost)}
          hint={t.missing_cost ? "Belum masuk nilai stok" : "Semua sudah ada HPP"}
          href={linkHref("/admin/products")}
          icon={<Icons.layers />}
        />
        <StatCard
          label="Stok Diam > 60 Hari"
          tone={t.idle_stock_value ? "warning" : "neutral"}
          value={rp(t.idle_stock_value)}
          hint={`${n(t.idle_units)} unit${t.units > 0 ? ` · ${pct((t.idle_units / t.units) * 100)} dari total unit` : ""}`}
          icon={<Icons.warning />}
        />
        <StatCard label="Stok Rusak" tone={t.damaged ? "danger" : "neutral"} value={n(t.damaged)} href={linkHref("/admin/disposals")} icon={<Icons.packageX />} />
      </div>
      <p className="text-xs text-stone-500">
        Nilai stok = stok × HPP dari barang yang sudah punya HPP. Stok diam adalah barang yang terakhir terjual lebih dari 60 hari lalu, atau belum pernah terjual — modal yang tertahan.
      </p>

      {/* Komposisi unit per kelompok umur, lalu kotak saring per kelompok. */}
      <div className="flex h-2 overflow-hidden rounded-full bg-stone-100" role="img" aria-label="Komposisi unit stok menurut umur">
        {buckets.map((b) => (b.units ? <div key={b.key} className={AGE_BAR[b.key]} style={{ width: `${(b.units / totalUnits) * 100}%` }} title={`${b.label}: ${n(b.units)} unit`} /> : null))}
      </div>
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-5" role="group" aria-label="Saring menurut umur stok">
        {buckets.map((b) => (
          <button
            key={b.key}
            type="button"
            aria-pressed={active === b.key}
            onClick={() => update({ umur: active === b.key ? null : b.key })}
            className={cn("rounded-[var(--radius-card)] border border-line bg-white px-4 py-3 text-left transition hover:bg-stone-50", active === b.key && "border-transparent ring-2 ring-brand-500")}
          >
            <span className="flex items-center gap-1.5 text-xs text-stone-500">
              <span className={cn("size-2 rounded-full", AGE_BAR[b.key])} aria-hidden="true" />
              {b.label}
            </span>
            <span className={cn("mt-1 block text-lg font-semibold tabular", AGE_TONE[b.key])}>
              {n(b.units)} <span className="text-xs font-normal text-stone-400">unit</span>
            </span>
            <span className="block text-xs text-stone-500">
              {n(b.products)} barang · {rp(b.stock_value)}
            </span>
          </button>
        ))}
      </div>

      <TableCard title="Umur Stok per Barang" description="Diurutkan dari yang paling lama tidak terjual. Klik kotak di atas untuk menyaring.">
        <DataTable
          rows={data.rows.data}
          rowKey={(r) => r.product.id}
          caption="Umur stok per barang"
          dense
          onRowClick={(r) => openProduct(r.product.id)}
          columns={[
            { key: "product", header: "Barang", primary: true, cell: (r) => <ProductCell product={r.product} onOpen={openProduct} /> },
            { key: "stock", header: "Stok", align: "right", cell: (r) => <span className="font-semibold tabular">{n(r.stock)}</span> },
            { key: "stock_value", header: "Nilai", align: "right", cell: (r) => <span className="whitespace-nowrap text-stone-600 tabular">{r.stock_value !== null && r.stock_value !== undefined ? rp(r.stock_value) : "—"}</span> },
            { key: "last_out", header: "Terakhir Terjual", cell: (r) => <span className="whitespace-nowrap text-stone-600">{r.last_out ? formatDate(r.last_out) : "Belum pernah"}</span> },
            { key: "age", header: "Diam", align: "right", cell: (r) => <span className={cn("font-semibold whitespace-nowrap tabular", AGE_TONE[r.bucket])}>{r.age !== null ? `${n(r.age)} hari` : "—"}</span> },
          ]}
          empty={<EmptyState icon={Icons.package} title="Tidak ada barang" description="Tidak ada barang berstok pada kelompok ini." />}
        />
        <Pagination meta={data.rows.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="barang" />
      </TableCard>
    </div>
  );
}

/* ------------------------------------------------------------------ tim --- */

interface TeamRow {
  name: string;
  user: string | null;
  packages: number;
  units: number;
  days: number;
  present: number | null;
  late: number;
  per_day: number;
}

export interface TeamData {
  rows: TeamRow[];
  daily: Array<{ day: string; packages: number }>;
  totals: { people: number; packages: number; units: number; days: number; per_day: number };
}

export function TeamTab({ data }: TabProps<TeamData>) {
  const t = data.totals;
  const max = Math.max(1, ...data.rows.map((r) => r.packages));
  const busiest = [...data.daily].sort((a, b) => b.packages - a.packages)[0];
  const chart = [...data.daily].sort((a, b) => (a.day < b.day ? -1 : 1)).map((d) => ({ label: formatDate(d.day), value: d.packages }));

  const columns: Column<TeamRow>[] = [
    {
      key: "name",
      header: "Petugas",
      primary: true,
      cell: (r) => (
        <div>
          <p className="font-medium text-ink">{r.name}</p>
          {r.user && r.user !== r.name ? <p className="text-xs text-stone-500">Akun {r.user}</p> : null}
        </div>
      ),
    },
    { key: "packages", header: "Paket", align: "right", cell: (r) => <span className="font-semibold tabular">{n(r.packages)}</span> },
    { key: "units", header: "Unit", align: "right", cell: (r) => <span className="text-stone-600 tabular">{n(r.units)}</span> },
    { key: "days", header: <span title="Jumlah hari petugas ini memindai paling tidak satu resi.">Hari Mengemas</span>, mobileLabel: "Hari Mengemas", align: "right", cell: (r) => <span className="text-stone-600 tabular">{n(r.days)}</span> },
    {
      key: "present",
      header: <span title="Hari hadir menurut Absensi. Kosong bila akunnya belum dihubungkan ke Karyawan.">Hadir</span>,
      mobileLabel: "Hadir",
      align: "right",
      cell: (r) => <span className="text-stone-600 tabular">{r.present !== null ? n(r.present) : "—"}</span>,
    },
    { key: "late", header: "Telat", align: "right", cell: (r) => <span className={cn("tabular", r.late ? "text-amber-700" : "text-stone-300")}>{r.late ? n(r.late) : "—"}</span> },
    {
      key: "per_day",
      header: <span title="Paket dibagi hari hadir; bila tidak ada data absensi, dibagi hari mengemas.">Paket / Hari</span>,
      mobileLabel: "Paket / Hari",
      align: "right",
      cell: (r) => <span className="font-semibold tabular">{formatDecimal(r.per_day, 1)}</span>,
    },
    {
      key: "bar",
      header: <span className="sr-only">Perbandingan paket</span>,
      hideOnMobile: true,
      className: "w-40",
      cell: (r) => (
        <div className="w-32">
          <MiniBar value={r.packages} max={max} />
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
        <StatCard label="Paket Dikemas" tone="brand" value={n(t.packages)} hint={`${n(t.units)} unit discan`} icon={<Icons.packageCheck />} />
        <StatCard label="Rata-rata per Hari" value={n(Math.round(t.per_day))} hint={`Dari ${n(t.days)} hari kerja ada paket`} icon={<Icons.chart />} />
        <StatCard label="Petugas Mengemas" value={n(t.people)} icon={<Icons.users />} />
        <StatCard
          label="Hari Tersibuk"
          value={busiest ? n(busiest.packages) : "—"}
          hint={busiest ? new Intl.DateTimeFormat("id-ID", { weekday: "short", day: "2-digit", month: "short", year: "numeric", timeZone: "Asia/Jakarta" }).format(new Date(`${busiest.day}T00:00:00+07:00`)) : undefined}
          icon={<Icons.trendingUp />}
        />
      </div>
      <p className="text-xs text-stone-500">Paket dikemas = resi yang lolos verifikasi di QC Kemas pada periode ini, termasuk lewat aplikasi Android.</p>

      {chart.length > 1 ? (
        <Card>
          <CardHeader title="Paket dikemas per hari" />
          <CardBody>
            <Bars data={chart} height={150} valueLabel="Paket" color="#f59e0b" />
          </CardBody>
        </Card>
      ) : null}

      <TableCard title="Per Petugas" description="Hari hadir diambil dari Absensi bila akun petugas sudah dihubungkan ke data Karyawan.">
        <DataTable
          rows={data.rows}
          columns={columns}
          rowKey={(r) => `${r.name}|${r.user ?? ""}`}
          caption="Kinerja per petugas"
          dense
          empty={<EmptyState icon={Icons.packageCheck} title="Belum ada paket dikemas" description="Belum ada resi yang lolos QC Kemas pada periode ini." />}
        />
      </TableCard>
    </div>
  );
}

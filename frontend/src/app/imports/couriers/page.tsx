"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import { REPORT_STAGES, ReadinessBar, StageCountLink, StageLegend, ordersHref, type StageCounts } from "@/components/imports/stage-report";
import { DateRangeFilter } from "@/components/orders/date-range-filter";
import type { DateRangeValue } from "@/components/orders/types";
import { useSort } from "@/components/orders/use-sort";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface CourierRow extends StageCounts {
  courier: string;
  units: number;
}

interface CouriersData {
  range: DateRangeValue;
  couriers: Paginated<CourierRow>;
  totals: { couriers: number; orders: number; units: number; awaiting: number; checked: number; shipped: number; cancelled: number };
}

function Hint({ text }: { text: string }) {
  return (
    <span title={text} className="text-stone-300">
      <Icons.info className="size-3.5" aria-hidden="true" />
      <span className="sr-only">{text}</span>
    </span>
  );
}

export default function CourierReportPage() {
  const { query, get, update } = useQueryState();
  const { sort, onSortChange } = useSort(["total", "desc"], ["total", "units", "awaiting", "checked", "shipped", "cancelled"]);
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<CouriersData>("/admin/imports/couriers", query);
  const rows = data?.couriers.data ?? [];
  const totals = data?.totals;
  const isAll = get("range") === "semua";
  const filtered = ["search", "range", "from", "to"].some((key) => get(key));
  const maxTotal = Math.max(1, ...rows.map((row) => row.total));

  // Tautan ke Pesanan dengan rentang tanggal dan ekspedisi yang sama.
  const detail = (courier: string, stage?: string) =>
    ordersHref(isAll ? { range: "semua", courier, stage } : { from: data?.range.from, to: data?.range.to, courier, stage });

  const columns: Column<CourierRow>[] = [
    {
      key: "courier",
      header: "Ekspedisi",
      sortKey: "courier",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <Link href={detail(row.courier)} className="text-sm font-medium text-ink underline-offset-4 hover:underline">
            {row.courier}
          </Link>
          <span className="mt-1 block h-1 w-28 rounded-full bg-stone-100" aria-hidden="true">
            <span className="block h-full rounded-full bg-stone-400" style={{ width: `${Math.max(4, (row.total / maxTotal) * 100)}%` }} />
          </span>
        </div>
      ),
    },
    {
      key: "total",
      header: (
        <span className="inline-flex items-center gap-1">
          Resi <Hint text="Jumlah resi hasil import untuk ekspedisi ini pada rentang tanggal terpilih." />
        </span>
      ),
      sortKey: "total",
      align: "right",
      cell: (row) => <span className="text-sm font-semibold tabular text-ink">{formatNumber(row.total)}</span>,
    },
    {
      key: "units",
      header: (
        <span className="inline-flex items-center gap-1">
          Unit <Hint text="Total unit barang di semua resi tersebut." />
        </span>
      ),
      sortKey: "units",
      align: "right",
      cell: (row) => <span className="text-sm tabular text-stone-500">{formatNumber(row.units)}</span>,
    },
    ...REPORT_STAGES.map(
      (stage): Column<CourierRow> => ({
        key: stage.key,
        header: stage.label,
        sortKey: stage.key,
        align: "right",
        cell: (row) => <StageCountLink value={row[stage.key]} stage={stage} href={detail(row.courier, stage.stage)} />,
      }),
    ),
    {
      key: "readiness",
      header: (
        <span className="inline-flex items-center gap-1">
          Kesiapan <Hint text="Bagian resi yang sudah tidak menunggu packing: lolos QC, sudah dikirim, atau dibatalkan." />
        </span>
      ),
      sortKey: "readiness",
      cell: (row) => <ReadinessBar row={row} />,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Beban per Ekspedisi"
        summary="Berapa resi yang harus disiapkan tiap ekspedisi, dan berapa yang belum siap."
        actions={
          <Button asChild variant="secondary">
            <a href={buildUrl("/admin/imports/couriers/export", query)} download title="Unduh angka per ekspedisi sesuai rentang yang aktif">
              <Icons.spreadsheet /> Unduh Excel
            </a>
          </Button>
        }
      />

      <StatGrid>
        <StatCard label="Ekspedisi" value={totals ? formatNumber(totals.couriers) : "…"} hint="Yang punya resi pada rentang ini" icon={<Icons.truck />} tone="brand" />
        <StatCard label="Total Resi" value={totals ? formatNumber(totals.orders) : "…"} hint={totals ? `${formatNumber(totals.units)} unit dipesan` : undefined} icon={<Icons.clipboard />} />
        <StatCard label="Belum QC" value={totals ? formatNumber(totals.awaiting) : "…"} hint="Belum tuntas discan di QC Kemas" icon={<Icons.clock />} tone={totals?.awaiting ? "warning" : "neutral"} />
        <StatCard
          label="Sudah Dikirim"
          value={totals ? formatNumber(totals.shipped) : "…"}
          hint={totals ? `${formatNumber(totals.checked)} siap, menunggu diproses` : undefined}
          icon={<Icons.logout />}
          tone="success"
        />
      </StatGrid>

      <Card className="space-y-3 p-3 sm:p-4">
        <SearchInput value={get("search")} onChange={(value) => update({ search: value })} placeholder="Cari nama ekspedisi..." />
        <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
          <DateRangeFilter label="Tanggal unggah berkas" range={data?.range} />
          {filtered ? (
            <Button variant="ghost" onClick={() => update({ search: null, range: null, from: null, to: null })}>
              <Icons.refresh /> Reset filter
            </Button>
          ) : null}
        </div>
      </Card>

      <Card className="overflow-hidden">
        {rows.length ? (
          <div className="flex justify-end border-b border-line px-4 py-2">
            <StageLegend />
          </div>
        ) : null}
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(row) => row.courier}
            loading={isLoading || (isFetching && !data)}
            sort={sort}
            onSortChange={onSortChange}
            caption="Resi per ekspedisi"
            mobileCard={(row) => (
              <div>
                <div className="flex items-start justify-between gap-3">
                  <Link href={detail(row.courier)} className="min-w-0">
                    <span className="block truncate text-sm font-semibold text-ink">{row.courier}</span>
                    <span className="mt-0.5 block text-[11px] text-stone-400">{formatNumber(row.units)} unit dipesan</span>
                  </Link>
                  <div className="shrink-0 text-right">
                    <p className="text-lg font-semibold leading-tight tabular text-ink">{formatNumber(row.total)}</p>
                    <p className="text-[11px] text-stone-400">resi</p>
                  </div>
                </div>
                <div className="mt-3 grid grid-cols-4 gap-2">
                  {REPORT_STAGES.map((stage) => (
                    <StageCountLink key={stage.key} compact value={row[stage.key]} stage={stage} href={detail(row.courier, stage.stage)} />
                  ))}
                </div>
                <ReadinessBar row={row} className="mt-3 [&>div]:w-auto [&>div]:flex-1" suffix=" siap" />
              </div>
            )}
            empty={
              <EmptyState
                icon={Icons.chart}
                title="Tidak ada resi pada rentang ini"
                description="Ekspedisi baru muncul begitu ada resi bertanggal di dalam rentang yang dipilih. Coba lebarkan tanggalnya."
              />
            }
          />
        )}
        {rows.length ? <Pagination meta={data?.couriers.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="ekspedisi" /> : null}
      </Card>

      <p className="text-xs leading-relaxed text-stone-400">
        Angkanya bisa ditekan untuk membuka daftar resinya di halaman Pesanan, dengan rentang tanggal dan ekspedisi yang sama.{" "}
        <span className="font-medium text-stone-500">Kesiapan</span> adalah bagian resi yang sudah lolos QC, sudah dikirim, atau dibatalkan — dengan kata lain yang tidak
        lagi menunggu pekerjaan packing.
      </p>
    </div>
  );
}

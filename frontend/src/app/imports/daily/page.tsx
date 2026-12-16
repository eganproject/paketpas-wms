"use client";

import Link from "next/link";
import { Icons } from "@/components/icons";
import {
  REPORT_STAGES,
  ReadinessBar,
  StageCountLink,
  StageLegend,
  StageStackChart,
  ordersHref,
  rangeLabel,
  readiness,
  type StageCounts,
} from "@/components/imports/stage-report";
import { DateRangeFilter } from "@/components/orders/date-range-filter";
import type { DateRangeValue } from "@/components/orders/types";
import { useSort } from "@/components/orders/use-sort";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface DailyRow extends StageCounts {
  date: string;
  units: number;
  couriers: number;
}

interface DailyData {
  filters: { range: DateRangeValue; search: string | null; courier: string | null };
  rows: Paginated<DailyRow>;
  summary: { days: number; period_days: number; orders: number; average_per_day: number; units: number; awaiting: number; checked: number; shipped: number; cancelled: number };
  couriers: string[];
}

const LONG_DATE = new Intl.DateTimeFormat("id-ID", { day: "2-digit", month: "long", year: "numeric", timeZone: "UTC" });
const SHORT_DATE = new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short", timeZone: "UTC" });

function longDate(date: string) {
  return LONG_DATE.format(new Date(`${date.slice(0, 10)}T00:00:00Z`));
}

function Hint({ text }: { text: string }) {
  return (
    <span title={text} className="text-stone-300">
      <Icons.info className="size-3.5" aria-hidden="true" />
      <span className="sr-only">{text}</span>
    </span>
  );
}

export default function DailyWaybillReportPage() {
  const { query, get, update } = useQueryState();
  const { sort, onSortChange } = useSort(["date", "desc"], ["date", "total", "units", "couriers", "awaiting", "checked", "shipped", "cancelled"]);
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<DailyData>("/admin/imports/daily", query);
  const rows = data?.rows.data ?? [];
  const summary = data?.summary;
  const search = data?.filters.search ?? (get("search") || null);
  const courier = data?.filters.courier ?? (get("courier") || null);
  const filtered = ["search", "courier", "range", "from", "to"].some((key) => get(key));

  const detail = (date: string, stage?: string) => ordersHref({ from: date, to: date, search, courier, stage });

  const resolved = summary ? summary.checked + summary.shipped + summary.cancelled : 0;
  const overall = summary && summary.orders > 0 ? Math.round((resolved / summary.orders) * 100) : 100;
  const chartRows = [...rows].sort((a, b) => a.date.localeCompare(b.date)).map((row) => ({ ...row, label: SHORT_DATE.format(new Date(`${row.date}T00:00:00Z`)) }));

  const columns: Column<DailyRow>[] = [
    {
      key: "date",
      header: (
        <span className="inline-flex items-center gap-1">
          Tanggal Masuk <Hint text="Tanggal pesanan masuk ke Paketpas (bukan tanggal pesanan di marketplace)." />
        </span>
      ),
      sortKey: "date",
      primary: true,
      cell: (row) => (
        <Link href={detail(row.date)} className="text-sm font-medium text-ink underline-offset-4 hover:underline">
          {longDate(row.date)}
        </Link>
      ),
    },
    {
      key: "total",
      header: (
        <span className="inline-flex items-center gap-1">
          Resi <Hint text="Jumlah resi yang masuk pada tanggal itu." />
        </span>
      ),
      sortKey: "total",
      align: "right",
      cell: (row) => (
        <Link href={detail(row.date)} className="text-sm font-semibold tabular text-ink hover:underline">
          {formatNumber(row.total)}
        </Link>
      ),
    },
    {
      key: "units",
      header: (
        <span className="inline-flex items-center gap-1">
          Unit <Hint text="Total unit barang di resi-resi tersebut." />
        </span>
      ),
      sortKey: "units",
      align: "right",
      cell: (row) => <span className="text-sm tabular text-stone-500">{formatNumber(row.units)}</span>,
    },
    {
      key: "couriers",
      header: (
        <span className="inline-flex items-center gap-1">
          Ekspedisi <Hint text="Banyaknya ekspedisi berbeda pada tanggal itu." />
        </span>
      ),
      sortKey: "couriers",
      align: "right",
      cell: (row) => <span className="text-sm tabular text-stone-500">{formatNumber(row.couriers)}</span>,
    },
    ...REPORT_STAGES.map(
      (stage): Column<DailyRow> => ({
        key: stage.key,
        header: stage.label,
        sortKey: stage.key,
        align: "right",
        cell: (row) => <StageCountLink value={row[stage.key]} stage={stage} href={detail(row.date, stage.stage)} />,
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
        title="Laporan Resi per Hari"
        summary="Jumlah resi yang masuk setiap hari beserta posisi prosesnya saat ini."
        actions={
          <Button asChild variant="secondary">
            <a href={buildUrl("/admin/imports/daily/export", query)} download>
              <Icons.spreadsheet /> Unduh Excel
            </a>
          </Button>
        }
      />

      <div className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-5">
        <StatCard
          label="Hari Aktif"
          value={summary ? formatNumber(summary.days) : "…"}
          hint={data ? rangeLabel(data.filters.range, get("range") === "semua") : undefined}
          icon={<Icons.calendar />}
          tone="brand"
        />
        <StatCard label="Total Resi" value={summary ? formatNumber(summary.orders) : "…"} hint={summary ? `${formatNumber(summary.units)} unit dipesan` : undefined} icon={<Icons.clipboard />} />
        <StatCard
          label="Rata-rata Resi"
          value={summary ? `${new Intl.NumberFormat("id-ID", { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(summary.average_per_day)} / hari` : "…"}
          hint={summary ? `Dari ${summary.period_days} hari kalender pada filter` : undefined}
          icon={<Icons.chart />}
        />
        <StatCard label="Belum QC" value={summary ? formatNumber(summary.awaiting) : "…"} hint="Masih membutuhkan pekerjaan packing" icon={<Icons.clock />} tone={summary?.awaiting ? "warning" : "neutral"} />
        <StatCard
          label="Kesiapan"
          value={summary ? `${overall}%` : "…"}
          hint={summary ? `${formatNumber(summary.shipped)} sudah dikirim` : undefined}
          icon={<Icons.circleCheck />}
          tone={overall === 100 ? "success" : "neutral"}
        />
      </div>

      <Card className="space-y-3 p-3 sm:p-4">
        <Toolbar>
          <SearchInput value={get("search")} onChange={(value) => update({ search: value })} placeholder="Cari nomor resi, pesanan, pembeli, atau SKU..." className="min-w-0 flex-1" />
          <Select
            aria-label="Ekspedisi"
            value={get("courier")}
            onChange={(event) => update({ courier: event.target.value })}
            placeholder="Semua ekspedisi"
            options={(data?.couriers ?? []).map((value) => ({ value, label: value }))}
            className="sm:w-52"
          />
        </Toolbar>
        <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
          <DateRangeFilter label="Tanggal masuk resi" range={data?.filters.range} />
          {filtered ? (
            <Button variant="ghost" onClick={() => update({ search: null, courier: null, range: null, from: null, to: null })}>
              <Icons.refresh /> Reset filter
            </Button>
          ) : null}
        </div>
      </Card>

      {chartRows.length > 1 ? (
        <Card>
          <CardHeader title="Resi Masuk per Hari" description="Tanggal pada halaman ini, ditumpuk menurut posisi prosesnya." action={<StageLegend />} />
          <div className="px-4 pb-4">
            <StageStackChart data={chartRows} caption="Jumlah resi per tanggal" />
          </div>
        </Card>
      ) : null}

      <Card className="overflow-hidden">
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(row) => row.date}
            loading={isLoading || (isFetching && !data)}
            sort={sort}
            onSortChange={onSortChange}
            caption="Resi per tanggal masuk"
            mobileCard={(row) => (
              <div>
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <Link href={detail(row.date)} className="text-sm font-semibold text-ink">
                      {longDate(row.date)}
                    </Link>
                    <p className="mt-0.5 text-[11px] text-stone-400">
                      {formatNumber(row.units)} unit · {formatNumber(row.couriers)} ekspedisi
                    </p>
                  </div>
                  <Badge tone={readiness(row) === 100 ? "success" : "neutral"}>{readiness(row)}% siap</Badge>
                </div>
                <div className="mt-3 grid grid-cols-5 gap-1.5">
                  <Link href={detail(row.date)} className="block rounded-lg bg-stone-100 py-2 text-center text-ink">
                    <span className="block text-[11px] text-stone-500">Resi</span>
                    <span className="block text-sm font-semibold tabular">{formatNumber(row.total)}</span>
                  </Link>
                  {REPORT_STAGES.map((stage) => (
                    <StageCountLink key={stage.key} compact value={row[stage.key]} stage={stage} href={detail(row.date, stage.stage)} />
                  ))}
                </div>
              </div>
            )}
            empty={
              <EmptyState
                icon={Icons.calendar}
                title="Tidak ada resi pada rentang ini"
                description="Tanggal akan muncul setelah ada resi yang masuk melalui import pada rentang yang dipilih."
              />
            }
          />
        )}
        {rows.length ? <Pagination meta={data?.rows.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="tanggal" /> : null}
      </Card>

      <p className="text-xs leading-relaxed text-stone-400">
        Tanggal mengikuti saat resi pertama kali masuk melalui import, bukan tanggal pesanan marketplace. Status adalah posisi resi saat laporan dibuka. Klik tanggal atau
        angka tahap untuk membuka daftar resinya. Laporan ini hanya membaca data yang sudah ada dan tidak mengubah status maupun dokumen gudang.
      </p>
    </div>
  );
}

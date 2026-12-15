"use client";

import { Icons } from "@/components/icons";
import { AccountSelect, CardTitle, type ChannelAccountRow } from "@/components/channels/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Alert, EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { FilterChips, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface SyncRun {
  id: number;
  channel_account_id: number;
  operation: string;
  operation_label?: string;
  trigger: string | null;
  trigger_label?: string | null;
  status: string;
  status_label?: string;
  items_count: number | null;
  summary: string | null;
  error: string | null;
  started_at: string | null;
  account?: { id: number; name: string } | null;
}

interface FailedWebhook {
  id: number;
  event_type: string;
  external_order_id: string | null;
  attempts: number;
  error: string | null;
  created_at: string | null;
  account?: { id: number; name: string } | null;
}

interface LogsIndex {
  runs: Paginated<SyncRun>;
  failedWebhooks: FailedWebhook[];
  accounts: ChannelAccountRow[];
  operations: string[];
  labels: { operations: Record<string, string>; statuses: Record<string, string> };
}

/** Sama dengan ChannelSyncLogController::STATUSES. */
const STATUSES = ["running", "success", "partial", "failed", "throttled", "skipped"];

const STATUS_TONES: Record<string, "success" | "danger" | "warning" | "neutral"> = {
  success: "success",
  failed: "danger",
  throttled: "warning",
  partial: "warning",
};

export default function ChannelLogsPage() {
  const { query, get, update } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<LogsIndex>("/admin/channels/logs", query);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const broken = data.accounts.filter((a) => a.last_error);
  const filtered = Boolean(get("account") || get("operation") || get("status"));

  const runColumns: Column<SyncRun>[] = [
    { key: "time", header: "Waktu", cell: (r) => <span className="whitespace-nowrap tabular">{r.started_at ? formatDateTime(r.started_at) : "-"}</span> },
    { key: "account", header: "Toko", cell: (r) => r.account?.name ?? "-" },
    {
      key: "operation",
      header: "Pekerjaan",
      primary: true,
      cell: (r) => (
        <span>
          {r.operation_label ?? r.operation} <span className="text-xs text-stone-400">{r.trigger_label}</span>
        </span>
      ),
    },
    { key: "status", header: "Status", cell: (r) => <Badge tone={STATUS_TONES[r.status] ?? "neutral"}>{r.status_label ?? r.status}</Badge> },
    { key: "items", header: "Item", align: "right", cell: (r) => formatNumber(r.items_count ?? 0) },
    {
      key: "summary",
      header: "Keterangan / galat",
      cell: (r) => (
        <div className="max-w-md text-xs">
          {r.summary ? <p className="text-stone-600">{r.summary}</p> : null}
          {r.error ? <p className="text-red-700">{r.error}</p> : null}
        </div>
      ),
    },
  ];

  const webhookColumns: Column<FailedWebhook>[] = [
    { key: "time", header: "Waktu", cell: (e) => <span className="whitespace-nowrap tabular">{e.created_at ? formatDateTime(e.created_at) : "-"}</span> },
    { key: "account", header: "Toko", cell: (e) => e.account?.name ?? "-" },
    { key: "type", header: "Jenis", primary: true, cell: (e) => e.event_type },
    { key: "order", header: "Pesanan", cell: (e) => <span className="font-mono">{e.external_order_id ?? "—"}</span> },
    { key: "attempts", header: "Percobaan", align: "right", cell: (e) => formatNumber(e.attempts) },
    { key: "error", header: "Galat", cell: (e) => <span className="block max-w-md text-xs text-red-700">{e.error}</span> },
  ];

  return (
    <div className="space-y-5">
      <PageHeader title="Riwayat Sinkron" summary="Setiap tarikan pesanan, kiriman stok, tarikan katalog, dan retur per toko, beserta galatnya." />

      {broken.length > 0 ? (
        <Alert tone="danger" title="Galat terakhir per toko">
          <ul className="mt-1 space-y-1 text-xs" data-account-errors>
            {broken.map((a) => (
              <li key={a.id}>
                <span className="font-semibold">{a.name}:</span> {a.last_error}
              </li>
            ))}
          </ul>
        </Alert>
      ) : null}

      <Card className="space-y-3 p-3 sm:p-4">
        <Toolbar>
          <AccountSelect accounts={data.accounts} value={get("account")} onChange={(account) => update({ account })} className="sm:w-52" />
          <Select
            aria-label="Pekerjaan"
            value={get("operation")}
            onChange={(e) => update({ operation: e.target.value })}
            placeholder="Semua pekerjaan"
            options={data.operations.map((op) => ({ value: op, label: data.labels.operations[op] ?? op }))}
            className="sm:w-48"
          />
        </Toolbar>
        <FilterChips
          label="Status sinkron"
          value={get("status")}
          onChange={(status) => update({ status })}
          chips={[
            { value: "", label: "Semua status" },
            { value: "problem", label: "Bermasalah" },
            ...STATUSES.map((status) => ({ value: status, label: data.labels.statuses[status] ?? status })),
          ]}
        />
      </Card>

      <Card className="overflow-hidden">
        {data.runs.data.length === 0 ? (
          <EmptyState
            icon={Icons.history}
            title="Belum ada riwayat sinkron"
            description={filtered ? "Tidak ada yang cocok dengan saringan ini." : undefined}
            action={
              filtered ? (
                <Button variant="secondary" size="sm" onClick={() => update({ account: null, operation: null, status: null })}>
                  Hapus saringan
                </Button>
              ) : undefined
            }
          />
        ) : (
          <>
            <DataTable rows={data.runs.data} columns={runColumns} rowKey={(r) => r.id} caption="Riwayat sinkron" dense />
            <Pagination meta={data.runs.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="riwayat" />
          </>
        )}
      </Card>

      {data.failedWebhooks.length > 0 ? (
        <Card className="overflow-hidden" data-failed-webhooks>
          <div className="border-b border-line px-4 py-3 sm:px-5">
            <CardTitle title="Push marketplace yang gagal diproses" />
          </div>
          <DataTable rows={data.failedWebhooks} columns={webhookColumns} rowKey={(e) => e.id} caption="Push marketplace yang gagal diproses" dense />
        </Card>
      ) : null}
    </div>
  );
}

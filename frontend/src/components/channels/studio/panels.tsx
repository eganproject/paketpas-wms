"use client";

import Link from "next/link";
import { useState } from "react";
import { MarketplaceMark } from "@/components/channels/shared";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { FilterBar, mapOptions, toOptions } from "@/components/ui/filter-bar";
import { Checkbox } from "@/components/ui/input";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";
import { BATCH_TONES, type BatchRow, type PublicationRow, type StudioAccount, type StudioIndex } from "./types";

export function BatchProgress({ batch }: { batch: Pick<BatchRow, "total" | "succeeded" | "failed" | "skipped"> }) {
  const total = Math.max(batch.total, 1);
  const pct = (n: number) => `${(n / total) * 100}%`;
  return (
    <div className="min-w-32 space-y-1">
      <div className="flex h-1.5 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
        <span className="bg-emerald-500" style={{ width: pct(batch.succeeded) }} />
        <span className="bg-amber-400" style={{ width: pct(batch.skipped) }} />
        <span className="bg-red-500" style={{ width: pct(batch.failed) }} />
      </div>
      <p className="text-xs text-stone-500">
        {formatNumber(batch.succeeded)} berhasil
        {batch.skipped ? ` · ${formatNumber(batch.skipped)} dilewati` : ""}
        {batch.failed ? <span className="text-red-600"> · {formatNumber(batch.failed)} gagal</span> : null} dari {formatNumber(batch.total)}
      </p>
    </div>
  );
}

/** Tab Riwayat: semua kiriman salin/perbarui beserta kemajuannya. */
export function BatchesPanel({ data }: { data: StudioIndex }) {
  const { update } = useQueryState();
  const columns: Column<BatchRow>[] = [
    {
      key: "batch",
      header: "Kiriman",
      primary: true,
      cell: (b) => (
        <div className="min-w-0">
          <Link href={`/channels/studio/batches/detail?id=${b.id}`} className="text-sm font-medium text-ink hover:underline">
            {b.mode_label} #{b.id}
          </Link>
          <p className="text-xs text-stone-500">
            {formatDateTime(b.created_at)}
            {b.creator ? ` · ${b.creator.name}` : ""}
          </p>
        </div>
      ),
    },
    {
      key: "route",
      header: "Dari → ke",
      cell: (b) => (
        <span className="inline-flex items-center gap-1.5 text-sm">
          {b.source_account ? b.source_account.name : "Paketpas"} <span className="text-stone-400">→</span>
          <MarketplaceMark channel={b.target_account?.channel} />
          {b.target_account?.name ?? "-"}
        </span>
      ),
    },
    { key: "progress", header: "Hasil", cell: (b) => <BatchProgress batch={b} /> },
    { key: "status", header: "Status", cell: (b) => <Badge tone={BATCH_TONES[b.status] ?? "neutral"}>{b.status_label}</Badge> },
  ];

  return (
    <div className="space-y-3">
      <Card className="p-3 sm:p-4">
        <FilterBar
          chips={{ key: "status", label: "Status", chips: Object.entries(data.statusLabels).map(([value, label]) => ({ value, label })) }}
          filters={[
            { kind: "select", key: "account", label: "Toko tujuan", options: toOptions(data.accounts), primary: true },
            { kind: "select", key: "mode", label: "Jenis", options: mapOptions({ create: "Salin / terbitkan", update: "Perbarui dari master" }), primary: true },
          ]}
        />
      </Card>
      <Card className="overflow-hidden">
        {data.batches.data.length === 0 ? (
          <EmptyState icon={Icons.history} title="Belum ada kiriman" description="Kiriman dari tab Salin dan Perbarui muncul di sini beserta hasil per produk." />
        ) : (
          <>
            <DataTable rows={data.batches.data} columns={columns} rowKey={(b) => b.id} caption="Riwayat salin produk" />
            <Pagination meta={data.batches.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="kiriman" />
          </>
        )}
      </Card>
    </div>
  );
}

const FIELD_LABELS: Record<string, string> = { title: "Judul", description: "Deskripsi", images: "Foto", weight: "Berat & ukuran" };

/** Tab Perbarui: produk toko hasil terbit yang isinya tertinggal dari master. */
export function UpdatesPanel({ canPublish }: { canPublish: boolean }) {
  const { query, get } = useQueryState();
  const { data, isLoading, error, refetch } = useAdminPage<{ publications: PublicationRow[]; changedCount: number; accounts: StudioAccount[] }>("/admin/channels/studio/updates", {
    account: query.account,
    changed: query.changed,
    search: query.search,
  });
  const [picked, setPicked] = useState<number[]>([]);
  const [fields, setFields] = useState<string[]>(["title", "description", "images", "weight"]);
  const submit = useAdminAction({ onSuccess: () => setPicked([]) });

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <PageSkeleton />;

  const rows = data.publications;
  const selectable = rows.filter((r) => !r.missing);
  const allPicked = selectable.length > 0 && selectable.every((r) => picked.includes(r.id));

  const columns: Column<PublicationRow>[] = [
    {
      key: "pick",
      header: <Checkbox aria-label="Pilih semua" checked={allPicked} onChange={() => setPicked(allPicked ? [] : selectable.map((r) => r.id))} disabled={!canPublish} />,
      cell: (r) => (
        <Checkbox
          aria-label={`Pilih ${r.title}`}
          checked={picked.includes(r.id)}
          disabled={r.missing || !canPublish}
          onChange={() => setPicked((cur) => (cur.includes(r.id) ? cur.filter((id) => id !== r.id) : [...cur, r.id]))}
        />
      ),
      width: "2.5rem",
    },
    {
      key: "product",
      header: "Produk di toko",
      primary: true,
      cell: (r) => (
        <div className="flex min-w-0 items-center gap-3">
          {r.image_url ? (
            <img src={r.image_url} alt="" className="size-9 shrink-0 rounded-md border border-line object-cover" loading="lazy" />
          ) : null}
          <div className="min-w-0">
            <p className="truncate text-sm font-medium text-ink">{r.title}</p>
            {r.master_title && r.master_title !== r.title ? <p className="truncate text-xs text-stone-500">Master: {r.master_title}</p> : null}
            <p className="text-xs text-stone-400">
              ID {r.external_product_id} · terakhir dikirim {formatDateTime(r.synced_at)}
            </p>
          </div>
        </div>
      ),
    },
    {
      key: "account",
      header: "Toko",
      cell: (r) => (
        <span className="inline-flex items-center gap-1.5 text-sm">
          <MarketplaceMark channel={r.account?.channel} /> {r.account?.name ?? "-"}
        </span>
      ),
    },
    {
      key: "state",
      header: "Keadaan",
      cell: (r) => (r.missing ? <Badge tone="danger">Master dihapus</Badge> : r.changed ? <Badge tone="warning">Master berubah</Badge> : <Badge tone="success">Sama</Badge>),
    },
  ];

  const onlyChanged = (get("changed") || "changed") === "changed";

  return (
    <div className="space-y-3">
      <Card className="space-y-3 p-3 sm:p-4">
        <FilterBar
          search="Judul atau ID produk toko"
          chips={{
            key: "changed",
            label: "Tampilkan",
            all: false,
            chips: [
              { value: "", label: "Master berubah", count: onlyChanged ? data.changedCount : undefined },
              { value: "all", label: "Semua hasil terbit" },
            ],
          }}
          filters={[{ kind: "select", key: "account", label: "Toko", options: toOptions(data.accounts), primary: true }]}
        />
      </Card>
      {canPublish ? (
        <Card className="flex flex-wrap items-center gap-x-4 gap-y-2 p-3">
          <span className="text-sm text-stone-600">Kirim ulang:</span>
          {Object.entries(FIELD_LABELS).map(([key, label]) => (
            <Checkbox key={key} label={label} checked={fields.includes(key)} onChange={() => setFields((cur) => (cur.includes(key) ? cur.filter((f) => f !== key) : [...cur, key]))} />
          ))}
          <Button
            variant="primary"
            className="ml-auto"
            disabled={!picked.length || !fields.length}
            loading={submit.isPending}
            onClick={() => submit.mutate({ method: "POST", path: "/admin/channels/studio/updates", body: { publications: picked, fields } })}
          >
            <Icons.refresh /> Perbarui {formatNumber(picked.length)} produk
          </Button>
        </Card>
      ) : null}
      <Card className="overflow-hidden">
        {rows.length === 0 ? (
          <EmptyState
            icon={Icons.circleCheck}
            title={onlyChanged ? "Semua produk toko sudah sama dengan master" : "Belum ada produk yang diterbitkan dari Paketpas"}
            description="Harga dan stok selalu dikirim otomatis lewat sinkron. Di sini untuk judul, deskripsi, foto, dan berat."
          />
        ) : (
          <DataTable rows={rows} columns={columns} rowKey={(r) => r.id} caption="Produk hasil terbit" />
        )}
      </Card>
    </div>
  );
}

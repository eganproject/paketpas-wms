"use client";

import { useEffect, useMemo, useState } from "react";
import { BackLink } from "@/components/adjustments/shared";
import { hasManyWarehouses, warehouseFilterDef } from "@/components/domain/warehouse";
import { Icons } from "@/components/icons";
import type { CandidateOrder, PickBatchCreate } from "@/components/pick-batches/types";
import { Alert, EmptyState, ErrorState } from "@/components/ui/feedback";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { FilterBar, mapOptions } from "@/components/ui/filter-bar";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime, formatNumber } from "@/lib/format";

/**
 * Buat gelombang (PickBatchController::create/store). Resi yang tampil
 * sudah siap dikemas (stok cukup, belum discan di QC Kemas, belum di
 * gelombang lain), urut paling mendesak. Slot sortir dibagi menurut urutan itu.
 */
export default function CreatePickBatchPage() {
  const { query, get } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<PickBatchCreate>("/admin/pick-batches/create", query);
  const action = useAdminAction();
  const [selected, setSelected] = useState<Array<string | number>>([]);
  const [note, setNote] = useState("");
  const max = data?.max_orders ?? 30;
  const rows = useMemo(() => data?.orders ?? [], [data]);
  const warehouseId = data?.warehouse_id;

  // Ganti gudang/saringan: pilihan lama yang tidak tampil lagi dibuang.
  useEffect(() => {
    setSelected((keys) => keys.filter((key) => rows.some((row) => row.id === key)));
  }, [rows]);

  const pickTop = () => setSelected(rows.slice(0, max).map((row) => row.id));
  const over = selected.length > max;

  const submit = () =>
    action.mutate({
      method: "POST",
      path: "/admin/pick-batches",
      body: { warehouse_id: warehouseId, orders: selected, note: note || null },
    });

  const columns: Column<CandidateOrder>[] = [
    {
      key: "resi",
      header: "Resi",
      primary: true,
      cell: (row) => (
        <div className="min-w-0">
          <p className="flex items-center gap-1.5 font-mono text-sm font-semibold text-ink">
            {row.tracking_number}
            {row.is_priority ? <Badge tone="danger">Prioritas</Badge> : null}
          </p>
          <p className="mt-0.5 truncate text-xs text-stone-500">{[row.marketplace, row.store_name, row.order_number].filter(Boolean).join(" · ")}</p>
        </div>
      ),
    },
    { key: "items", header: "Isi", cell: (row) => <span className="line-clamp-2 text-xs text-stone-600">{row.summary}</span> },
    {
      key: "units",
      header: "Unit",
      align: "right",
      mobileLabel: "Unit",
      cell: (row) => (
        <span className="tabular">
          <span className="font-semibold text-ink">{formatNumber(row.units)}</span>
          <span className="block text-[11px] text-stone-400">{row.skus} SKU</span>
        </span>
      ),
    },
    { key: "courier", header: "Kurir", hideOnMobile: true, cell: (row) => <span className="text-xs text-stone-600">{row.courier ?? "-"}</span> },
    { key: "ship_by", header: "Batas kirim", mobileLabel: "Batas kirim", cell: (row) => <span className="text-xs text-stone-600">{formatDateTime(row.ship_by)}</span> },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/pick-batches" label="Picking Gelombang" />}
        title="Buat Gelombang"
        summary={
          data
            ? `${formatNumber(data.ready_total)} resi siap digelombangkan${hasManyWarehouses(data.warehouses) ? " di gudang ini" : ""}. Paling banyak ${max} pesanan per gelombang, slot 1 = paling mendesak.`
            : "Pilih resi yang akan diambil sekali jalan."
        }
      />

      <Card className="overflow-hidden">
        <FilterBar
          search="Cari resi, nomor pesanan, atau SKU…"
          filters={[
            { ...warehouseFilterDef(data?.warehouses), placeholder: "Gudang utama" },
            { kind: "select", key: "deadline", label: "Batas kirim", options: mapOptions(data?.deadlines).filter((o) => o.value !== ""), primary: true },
            { kind: "select", key: "marketplace", label: "Marketplace", options: (data?.marketplaces ?? []).map((m) => ({ value: m, label: m })) },
            { kind: "select", key: "courier", label: "Kurir", options: (data?.couriers ?? []).map((c) => ({ value: c, label: c })) },
          ]}
          actions={
            rows.length ? (
              <Button variant="secondary" size="sm" onClick={pickTop}>
                <Icons.listChecks /> Pilih {Math.min(max, rows.length)} teratas
              </Button>
            ) : null
          }
        />
        {data && data.total > data.limit ? (
          <div className="px-4 pt-3">
            <Alert tone="info">Menampilkan {data.limit} resi paling mendesak dari {formatNumber(data.total)}. Saring per kurir atau batas kirim untuk melihat yang lain.</Alert>
          </div>
        ) : null}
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
            caption="Resi siap digelombangkan"
            empty={
              <EmptyState
                icon={Icons.circleCheck}
                title={get("search") || get("deadline") || get("courier") || get("marketplace") ? "Tidak ada resi yang cocok" : "Tidak ada resi yang siap"}
                description="Resi muncul di sini bila stoknya cukup, belum mulai discan di QC Kemas, dan belum masuk gelombang lain."
              />
            }
          />
        )}
      </Card>

      <div className="sticky bottom-0 z-20 -mx-1 rounded-xl border border-line bg-white/95 px-4 py-3 shadow-sm backdrop-blur">
        <div className="flex flex-wrap items-center gap-3">
          <p className="text-sm text-stone-600">
            <span className={over ? "font-semibold text-red-600" : "font-semibold text-ink"}>{formatNumber(selected.length)}</span> / {max} pesanan dipilih
          </p>
          <Input value={note} onChange={(e) => setNote(e.target.value)} placeholder="Catatan (opsional), mis. troli 2" aria-label="Catatan gelombang" maxLength={500} className="h-9 min-w-0 flex-1 sm:max-w-xs" />
          <Button variant="primary" onClick={submit} loading={action.isPending} disabled={!selected.length || over || !warehouseId}>
            <Icons.layers /> Buat &amp; mulai ambil
          </Button>
        </div>
        {action.error?.errors?.orders?.[0] ? <p className="mt-1 text-xs text-red-600">{action.error.errors.orders[0]}</p> : null}
      </div>
    </div>
  );
}

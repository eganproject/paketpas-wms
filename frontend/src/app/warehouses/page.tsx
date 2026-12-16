"use client";

import Link from "next/link";
import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatNumber } from "@/lib/format";

export interface WarehouseRow {
  id: number;
  code: string;
  name: string;
  address: string | null;
  is_default: boolean;
  is_active: boolean;
  units: number;
  damaged_units: number;
  sku_count: number;
}

/** Daftar gudang (WarehouseController::index), tambah/ubah lewat modal. */
export default function WarehousesPage() {
  const { can } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<{ warehouses: WarehouseRow[] }>("/admin/warehouses");
  const action = useAdminAction({ followRedirect: false });
  const [editing, setEditing] = useState<WarehouseRow | "new" | null>(null);
  const rows = data?.warehouses ?? [];
  const active = rows.filter((w) => w.is_active);
  const canManage = can("warehouses.manage");

  const columns: Column<WarehouseRow>[] = [
    {
      key: "name",
      header: "Gudang",
      primary: true,
      cell: (w) => (
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <Link href={`/warehouses/detail?id=${w.id}`} className="font-medium text-ink underline-offset-4 hover:underline">
              {w.name}
            </Link>
            {w.is_default ? <Badge tone="info">Default</Badge> : null}
            {!w.is_active ? <Badge tone="danger">Nonaktif</Badge> : null}
          </div>
          <p className="font-mono text-[11px] text-stone-500">{w.code}</p>
          {w.address ? <p className="truncate text-[11px] text-stone-400">{w.address}</p> : null}
        </div>
      ),
    },
    { key: "skus", header: "SKU berstok", align: "right", mobileLabel: "SKU berstok", cell: (w) => <span className="tabular text-stone-700">{formatNumber(w.sku_count)}</span> },
    { key: "units", header: "Stok layak jual", align: "right", mobileLabel: "Layak jual", cell: (w) => <span className="tabular font-semibold text-ink">{formatNumber(w.units)}</span> },
    {
      key: "damaged",
      header: "Rusak",
      align: "right",
      hideOnMobile: true,
      cell: (w) => <span className={w.damaged_units > 0 ? "tabular text-red-600" : "tabular text-stone-400"}>{formatNumber(w.damaged_units)}</span>,
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (w) =>
        canManage ? (
          <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
            {!w.is_default && w.is_active ? (
              <Button variant="ghost" size="sm" className="text-xs" onClick={() => action.mutate({ method: "POST", path: `/admin/warehouses/${w.id}/default` })} loading={action.isPending}>
                Jadikan default
              </Button>
            ) : null}
            <Button variant="ghost" size="icon-sm" aria-label={`Ubah gudang ${w.name}`} title="Ubah" onClick={() => setEditing(w)}>
              <Icons.pencil />
            </Button>
          </div>
        ) : null,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Gudang"
        summary="Stok dicatat terpisah per gudang. Total stok barang adalah jumlah semua gudang."
        actions={
          <Can ability="warehouses.manage">
            <Button onClick={() => setEditing("new")}>
              <Icons.plus /> Tambah Gudang
            </Button>
          </Can>
        }
      />

      <StatGrid>
        <StatCard label="Gudang aktif" value={data ? formatNumber(active.length) : "…"} icon={<Icons.warehouse />} />
        <StatCard label="Stok layak jual" value={data ? formatNumber(rows.reduce((s, w) => s + w.units, 0)) : "…"} hint="Semua gudang" icon={<Icons.package />} />
        <StatCard label="Stok rusak" tone="danger" value={data ? formatNumber(rows.reduce((s, w) => s + w.damaged_units, 0)) : "…"} hint="Semua gudang" icon={<Icons.warning />} />
      </StatGrid>

      <Card className="overflow-hidden">
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(w) => w.id}
            loading={isLoading}
            caption="Daftar gudang"
            empty={<EmptyState icon={Icons.warehouse} title="Belum ada gudang" description="Gudang default dibuat otomatis." />}
          />
        )}
      </Card>

      <p className="flex items-start gap-2 rounded-xl bg-stone-50 p-3 text-xs leading-relaxed text-stone-500">
        <Icons.info className="mt-px size-3.5 shrink-0 text-stone-400" aria-hidden="true" />
        Dokumen yang tidak memilih gudang (mis. dari aplikasi HP) memakai gudang default. Pesanan marketplace otomatis dikirim dari gudang yang stoknya cukup, atau dari gudang sumber stok tokonya; gudangnya bisa diubah di halaman Pesanan.
      </p>

      {editing ? <WarehouseModal warehouse={editing === "new" ? null : editing} onClose={() => setEditing(null)} /> : null}
    </div>
  );
}

function WarehouseModal({ warehouse, onClose }: { warehouse: WarehouseRow | null; onClose: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const form = useForm({
    code: warehouse?.code ?? "",
    name: warehouse?.name ?? "",
    address: warehouse?.address ?? "",
    is_active: warehouse?.is_active ?? true,
  });

  const save = () =>
    action.mutate(
      {
        method: warehouse ? "PUT" : "POST",
        path: warehouse ? `/admin/warehouses/${warehouse.id}` : "/admin/warehouses",
        body: { ...form.values, address: form.values.address || null },
      },
      { onSuccess: onClose, onError: (e) => form.setErrors(e.errors) },
    );

  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      size="sm"
      title={warehouse ? `Ubah ${warehouse.name}` : "Tambah gudang"}
      footer={
        <Button onClick={save} loading={action.isPending}>
          <Icons.save /> Simpan
        </Button>
      }
    >
      <form
        className="space-y-4"
        onSubmit={(e) => {
          e.preventDefault();
          save();
        }}
      >
        <Field label="Kode" required error={form.error("code")} hint="Singkat, mis. JKT atau SBY.">
          <Input value={form.values.code} onChange={(e) => form.set("code", e.target.value.toUpperCase())} className="font-mono" maxLength={20} />
        </Field>
        <Field label="Nama" required error={form.error("name")}>
          <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} maxLength={100} placeholder="Gudang Jakarta" />
        </Field>
        <Field label="Alamat" error={form.error("address")}>
          <Input value={form.values.address} onChange={(e) => form.set("address", e.target.value)} maxLength={255} />
        </Field>
        {warehouse && !warehouse.is_default ? (
          <Checkbox
            label="Gudang aktif"
            description="Gudang nonaktif tidak bisa dipilih di dokumen baru. Saldo dan riwayatnya tetap ada."
            checked={form.values.is_active}
            onChange={(e) => form.set("is_active", e.target.checked)}
          />
        ) : null}
      </form>
    </Modal>
  );
}

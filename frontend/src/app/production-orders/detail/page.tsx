"use client";

import Link from "next/link";
import { useState } from "react";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { Field } from "@/components/ui/field";
import { DateInput } from "@/components/ui/input";
import { ItemPicker } from "@/components/manufacturing/item-picker";
import { Badge } from "@/components/ui/badge";
import { originLabel } from "@/components/manufacturing/po-share";
import { ActionButton, NumberInput, PageShell, StatusBadge, TotalRow, formatQty, num } from "@/components/manufacturing/kit";
import type { MaterialOption, ProductionMaterialRow, ProductionOrderRow, ProductionOutputRow } from "@/components/manufacturing/types";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatDateTime, formatRupiah, todayIso } from "@/lib/format";

/** Mulai produksi: keluarkan bahan ke WIP (boleh beda dari rencana). */
function StartForm({ order }: { order: ProductionOrderRow }) {
  const action = useAdminAction();
  const form = useForm({ date: todayIso() });
  const [issues, setIssues] = useState<Record<number, string>>(() => Object.fromEntries((order.materials ?? []).map((m) => [m.id, String(m.planned_quantity)])));
  const short = (order.materials ?? []).filter((m) => num(issues[m.id]) > num(m.material?.available));

  return (
    <Card className="overflow-hidden">
      <CardHeader title="Mulai Produksi" description="Bahan keluar dari stok bahan dan dicatat sebagai barang dalam proses (WIP). Ubah jumlahnya bila yang dikeluarkan berbeda dari rencana." />
      <form
        noValidate
        onSubmit={(e) => {
          e.preventDefault();
          action.mutate({ path: `/admin/production-orders/${order.id}/start`, body: { ...form.values, issues } }, { onError: (error) => form.setErrors(error.errors) });
        }}
      >
        <div className="divide-y divide-line">
          {(order.materials ?? []).map((m) => (
            <div key={m.id} className="grid grid-cols-1 items-center gap-3 px-4 py-3 sm:grid-cols-12 sm:px-5">
              <div className="sm:col-span-7">
                <p className="font-medium text-ink">{m.material?.name}</p>
                <p className={num(issues[m.id]) > num(m.material?.available) ? "text-xs font-medium text-red-600" : "text-xs text-stone-500"}>
                  Rencana {formatQty(m.planned_quantity, m.material?.unit)} · stok di gudang {formatQty(m.material?.available, m.material?.unit)}
                </p>
              </div>
              <div className="flex items-center gap-2 sm:col-span-5">
                <NumberInput value={issues[m.id] ?? ""} onChange={(v) => setIssues({ ...issues, [m.id]: v })} aria-label={`Keluar ${m.material?.name}`} />
                <span className="w-10 shrink-0 text-sm text-stone-500">{m.material?.unit}</span>
              </div>
            </div>
          ))}
        </div>
        {form.errors.materials ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.materials.join(" ")}</p> : null}
        <div className="flex flex-wrap items-end gap-3 border-t border-line px-4 py-3 sm:px-5">
          <Field label="Tanggal keluar" required error={form.error("date")} className="w-48">
            <DateInput value={form.values.date} max={todayIso()} onChange={(e) => form.set("date", e.target.value)} />
          </Field>
          <Button type="submit" variant="primary" loading={action.isPending} disabled={short.length > 0}>
            <Icons.factory /> Keluarkan Bahan & Mulai
          </Button>
          {short.length ? <p className="text-xs font-medium text-red-600">Stok {short.map((m) => m.material?.name).join(", ")} tidak cukup.</p> : null}
        </div>
      </form>
    </Card>
  );
}

/** Tambah bahan di tengah produksi (mis. kain kurang). */
function IssueForm({ order, materials }: { order: ProductionOrderRow; materials: MaterialOption[] }) {
  const action = useAdminAction();
  const initial = { material_id: "", quantity: "", date: todayIso() };
  const form = useForm(initial);
  const material = materials.find((m) => String(m.id) === form.values.material_id);
  return (
    <Card>
      <CardHeader title="Tambah Bahan" description="Bahan tambahan ikut masuk WIP produksi ini." />
      <CardBody>
        <form
          noValidate
          className="space-y-3"
          onSubmit={(e) => {
            e.preventDefault();
            action.mutate({ path: `/admin/production-orders/${order.id}/issue`, body: form.values }, { onError: (error) => form.setErrors(error.errors), onSuccess: () => form.reset(initial) });
          }}
        >
          <Field label="Bahan" required error={form.error("material_id")}>
            <ItemPicker items={materials} value={form.values.material_id} onChange={(id) => form.set("material_id", id)} placeholder="Pilih bahan…" invalid={!!form.error("material_id")} />
          </Field>
          <Field label="Jumlah" required hint={material ? `Stok di gudang ${formatQty(material.available, material.unit)}` : undefined} error={form.error("quantity")}>
            <NumberInput value={form.values.quantity} onChange={(v) => form.set("quantity", v)} />
          </Field>
          <Field label="Tanggal" required error={form.error("date")}>
            <DateInput value={form.values.date} max={todayIso()} onChange={(e) => form.set("date", e.target.value)} />
          </Field>
          <Button type="submit" variant="secondary" className="w-full" loading={action.isPending}>
            <Icons.plus /> Keluarkan Bahan
          </Button>
        </form>
      </CardBody>
    </Card>
  );
}

export default function ProductionDetailPage() {
  const { id } = useQueryState();
  return (
    <PageShell<{ order: ProductionOrderRow; materials: MaterialOption[]; warehouse_name: string | null }>
      path={id ? `/admin/production-orders/${id}` : null}
      back="/production-orders"
      backLabel="Perintah Produksi"
      title={(d) =>
        d ? (
          <span className="inline-flex flex-wrap items-center gap-2">
            <span className="font-mono">{d.order.code}</span> <StatusBadge status={d.order.status} label={d.order.status_label} />
            {originLabel(d.order.origin) ? <Badge tone="purple">{originLabel(d.order.origin)}</Badge> : null}
            {d.order.is_late ? <StatusBadge status="cancelled" label="Lewat target" /> : null}
          </span>
        ) : (
          "Memuat…"
        )
      }
      summary={(d) => `${formatDate(d.order.date)}${d.order.target_date ? ` · target ${formatDate(d.order.target_date)}` : ""}`}
      actions={({ order }) => (
        <>
          {order.status === "draft" ? (
            <>
              <Can ability="production-orders.create">
                <Button asChild size="sm" variant="secondary">
                  <Link href={`/production-orders/detail/edit?id=${order.id}`}>
                    <Icons.pencil /> Ubah
                  </Link>
                </Button>
              </Can>
              <ActionButton ability="production-orders.create" method="DELETE" path={`/admin/production-orders/${order.id}`} label="Hapus" icon={<Icons.trash />} danger confirm={{ title: "Hapus rencana ini?", description: "Belum ada bahan keluar, rencana dihapus permanen." }} />
            </>
          ) : null}
          {order.status === "in_progress" ? (
            <>
              <Can ability="production-orders.process">
                <Button asChild size="sm" variant="primary">
                  <Link href={`/production-orders/detail/complete?id=${order.id}`}>
                    <Icons.check /> Selesaikan Produksi
                  </Link>
                </Button>
              </Can>
              <ActionButton ability="production-orders.process" path={`/admin/production-orders/${order.id}/cancel`} label="Batalkan" icon={<Icons.circleX />} danger confirm={{ title: "Batalkan produksi ini?", description: "Semua bahan yang sudah keluar dikembalikan ke stok bahan." }} />
            </>
          ) : null}
        </>
      )}
    >
      {({ order, materials, warehouse_name }) => {
        const done = order.status === "completed";
        const showCost = order.materials?.some((m) => m.issued_cost !== undefined);
        return (
          <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
            <div className="space-y-5 lg:col-span-2">
              {order.status === "draft" ? (
                <Can ability="production-orders.process">
                  <StartForm order={order} />
                </Can>
              ) : null}

              <Card className="overflow-hidden">
                <CardHeader title="Barang Jadi" />
                <DataTable<ProductionOutputRow>
                  rows={order.outputs ?? []}
                  rowKey={(o) => o.id}
                  caption="Barang jadi"
                  columns={[
                    {
                      key: "product",
                      header: "Barang",
                      primary: true,
                      cell: (o) => (
                        <div>
                          <p className="font-medium text-ink">{o.product?.name}</p>
                          <p className="font-mono text-xs text-stone-500">{o.product?.sku}</p>
                        </div>
                      ),
                    },
                    { key: "planned", header: "Rencana", align: "right", cell: (o) => formatQty(o.planned_quantity) },
                    ...(done
                      ? [
                          { key: "good", header: "Bagus", align: "right" as const, cell: (o: ProductionOutputRow) => <span className="text-emerald-700">{formatQty(o.good_quantity)}</span> },
                          { key: "reject", header: "Reject", align: "right" as const, cell: (o: ProductionOutputRow) => (o.reject_quantity ? <span className="text-red-600">{formatQty(o.reject_quantity)}</span> : "0") },
                          ...(showCost ? [{ key: "cost", header: "HPP/pcs", align: "right" as const, cell: (o: ProductionOutputRow) => formatRupiah(o.unit_cost) }] : []),
                        ]
                      : []),
                  ]}
                />
              </Card>

              <Card className="overflow-hidden">
                <CardHeader title="Bahan" description={done ? "Terpakai = keluar − kembali. Scrap ikut terpakai." : order.status === "in_progress" ? "Bahan yang sudah keluar ke produksi (WIP)." : "Rencana kebutuhan bahan."} />
                <DataTable<ProductionMaterialRow>
                  rows={order.materials ?? []}
                  rowKey={(m) => m.id}
                  caption="Bahan produksi"
                  columns={[
                    { key: "name", header: "Bahan", primary: true, cell: (m) => <span className="font-medium text-ink">{m.material?.name}</span> },
                    { key: "planned", header: "Rencana", align: "right", cell: (m) => formatQty(m.planned_quantity, m.material?.unit) },
                    ...(order.status !== "draft" ? [{ key: "issued", header: "Keluar", align: "right" as const, cell: (m: ProductionMaterialRow) => formatQty(m.issued_quantity) }] : []),
                    ...(done
                      ? [
                          { key: "returned", header: "Kembali", align: "right" as const, cell: (m: ProductionMaterialRow) => formatQty(m.returned_quantity) },
                          { key: "scrap", header: "Scrap", align: "right" as const, cell: (m: ProductionMaterialRow) => (m.scrap_quantity ? <span className="text-amber-700">{formatQty(m.scrap_quantity)}</span> : "0") },
                          {
                            key: "variance",
                            header: "Selisih",
                            align: "right" as const,
                            cell: (m: ProductionMaterialRow) => <span className={m.variance_quantity > 0 ? "text-red-600" : m.variance_quantity < 0 ? "text-emerald-700" : undefined}>{m.variance_quantity > 0 ? "+" : ""}{formatQty(m.variance_quantity)}</span>,
                            hideOnMobile: true,
                          },
                        ]
                      : []),
                    ...(showCost && order.status !== "draft" ? [{ key: "cost", header: done ? "Biaya terpakai" : "Nilai keluar", align: "right" as const, cell: (m: ProductionMaterialRow) => formatRupiah(done ? m.consumed_cost : m.issued_cost) }] : []),
                  ]}
                />
              </Card>
            </div>
            <div className="space-y-5">
              {order.status === "in_progress" ? (
                <Can ability="production-orders.process">
                  <IssueForm order={order} materials={materials} />
                </Can>
              ) : null}
              <Card className="lg:self-start">
                <CardHeader title="Keterangan" />
                <CardBody>
                  {showCost && order.status === "in_progress" && order.wip_value !== undefined && order.wip_value !== null ? (
                    <div className="mb-4">
                      <TotalRow label="Nilai WIP" value={formatRupiah(order.wip_value)} strong />
                    </div>
                  ) : null}
                  {showCost && done ? (
                    <div className="mb-4">
                      <TotalRow label="Biaya bahan" value={formatRupiah(order.material_cost)} />
                      <TotalRow label="Biaya tambahan" value={formatRupiah(order.extra_cost)} />
                      <TotalRow label="Total biaya produksi" value={formatRupiah(order.total_cost)} strong />
                    </div>
                  ) : null}
                  <DescriptionList
                    items={[
                      ...(warehouse_name ? [{ label: "Gudang produksi", value: warehouse_name }] : []),
                      { label: "Tanggal rencana", value: formatDate(order.date) },
                      { label: "Target selesai", value: formatDate(order.target_date) },
                      { label: "Mulai", value: formatDateTime(order.started_at) },
                      { label: "Selesai", value: formatDate(order.completed_date) },
                      { label: "Dibatalkan", value: formatDateTime(order.cancelled_at) },
                      { label: "Dibuat oleh", value: order.user?.name ?? "-" },
                      { label: "Catatan", value: order.note ?? "-" },
                    ]}
                  />
                </CardBody>
              </Card>
            </div>
          </div>
        );
      }}
    </PageShell>
  );
}

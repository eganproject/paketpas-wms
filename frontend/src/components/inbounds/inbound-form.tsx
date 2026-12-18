"use client";

import { defaultWarehouseId, WarehouseField } from "@/components/domain/warehouse";
import Link from "next/link";
import { useMemo, useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Field } from "@/components/ui/field";
import { Input, Select, Textarea, DateInput } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { formatNumber, todayIso } from "@/lib/format";
import { adminToApp } from "@/lib/routes";
import { initialRows, LineItems, rowsPayload, type CatalogItem, type LineRow } from "./line-items";
import { locationOptions } from "@/components/locations/types";
import { asRecord, inputDate, type InboundFormData } from "./types";

/**
 * Form barang masuk (admin/inbounds/partials/form.blade.php), untuk buat
 * maupun ubah.
 */
export function InboundForm({ data }: { data: InboundFormData }) {
  const { can, setting } = useSession();
  const confirm = useConfirm();
  const inbound = data.inbound;
  const isEdit = !!inbound;
  const canApprove = can("inbounds.approve");
  const action = useAdminAction();

  const form = useForm({
    date: inputDate(inbound?.date) ?? todayIso(),
    warehouse_id: inbound?.warehouse_id ? String(inbound.warehouse_id) : defaultWarehouseId(data.warehouses),
    supplier_id: inbound?.supplier_id ? String(inbound.supplier_id) : "",
    reference: inbound?.reference ?? "",
    note: inbound?.note ?? "",
  });
  const [rows, setRows] = useState<LineRow[]>(() =>
    initialRows(inbound?.items.map((item) => ({ product_id: item.product_id, quantity: item.quantity, damaged: item.damaged_quantity, cartons: item.carton_quantity ?? 0, loose: item.loose_quantity ?? 0, note: item.note, location_id: item.location_id ?? null, lot_code: item.lot_code ?? null, expiry_date: item.expiry_date ?? null }))),
  );

  const catalog: CatalogItem[] = useMemo(
    () => data.products.map((p) => ({ id: p.id, sku: p.sku, name: p.name, unit: p.unit, stock: p.available_stock ?? p.stock, is_bundle: p.is_bundle, units_per_carton: p.units_per_carton ?? null })),
    [data.products],
  );
  const returns = asRecord(data.openReturns)[form.values.supplier_id] ?? [];

  const save = async (submit: boolean) => {
    if (submit && canApprove) {
      const ok = await confirm({ title: "Simpan dan setujui sekarang?", description: "Stok bertambah sekarang dan dokumen tidak bisa dibatalkan.", confirmLabel: "Ya, simpan" });
      if (!ok) return;
    }
    action.mutate(
      {
        method: isEdit ? "PUT" : "POST",
        path: isEdit ? `/admin/inbounds/${inbound.id}` : "/admin/inbounds",
        body: { ...form.values, supplier_id: form.values.supplier_id || null, items: rowsPayload(rows, "inbound", catalog), ...(submit ? { submit: 1 } : {}) },
      },
      { onError: (error) => form.setErrors(error.errors) },
    );
  };

  return (
    <form
      noValidate
      className="space-y-5"
      onSubmit={(e) => {
        e.preventDefault();
        save(false);
      }}
    >
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader title="Informasi Dokumen" description="Data penerimaan barang dari pemasok." />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Nomor Dokumen" hint="Dibuat otomatis oleh sistem.">
              <Input value={data.code} disabled className="font-mono" />
            </Field>
            <Field label="Tanggal" required error={form.error("date")} hint="Tanggal barang diterima di gudang. Stok bertambah pada tanggal ini setelah disetujui.">
              <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} />
            </Field>
            <WarehouseField warehouses={data.warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} hint="Gudang tempat barang diterima. Stok gudang ini yang bertambah." />
            <div className="space-y-2">
              <Field
                label="Pemasok"
                required={setting("inbounds.require_supplier") === true}
                error={form.error("supplier_id")}
                hint={
                  <>
                    {setting("inbounds.require_supplier") === true ? "Wajib diisi (Pengaturan Modul)." : "Boleh dikosongkan untuk penerimaan non-pembelian."}
                    <Can ability="suppliers.create">
                      {" "}
                      Pemasok belum terdaftar?{" "}
                      <Link href="/suppliers/create" className="font-medium text-ink underline-offset-4 hover:underline">
                        Tambah pemasok
                      </Link>
                    </Can>
                  </>
                }
              >
                <Select
                  value={form.values.supplier_id}
                  onChange={(e) => form.set("supplier_id", e.target.value)}
                  placeholder="Pilih pemasok…"
                  options={data.suppliers.map((s) => ({ value: String(s.id), label: `${s.code} · ${s.name}` }))}
                />
              </Field>
              {returns.length ? (
                <div role="status" className="rounded-xl bg-amber-50 p-3 text-xs text-amber-800 ring-1 ring-inset ring-amber-200">
                  <p className="font-semibold">Ada {formatNumber(returns.reduce((sum, item) => sum + item.units, 0))} unit retur dari pemasok ini yang belum diganti.</p>
                  <p className="mt-0.5">
                    Bila barang yang datang adalah pengganti retur, catat lewat tombol <span className="font-medium">Terima Pengganti</span> di dokumen returnya, bukan di sini, supaya returnya ikut tertutup.
                  </p>
                  <ul className="mt-1.5 space-y-0.5">
                    {returns.map((item) => {
                      const app = adminToApp(item.url);
                      return (
                        <li key={item.code}>
                          <a href={app ?? item.url} target="_blank" rel="noreferrer" className="font-mono font-medium underline underline-offset-2">
                            {item.code}
                          </a>
                          <span>
                            {" "}
                            · {formatNumber(item.units)} unit · {item.status}
                          </span>
                        </li>
                      );
                    })}
                  </ul>
                </div>
              ) : null}
            </div>
            <Field label="Nomor Referensi" error={form.error("reference")} hint="Nomor surat jalan / faktur pemasok.">
              <Input value={form.values.reference} onChange={(e) => form.set("reference", e.target.value)} className="font-mono" placeholder="SJ-00123" maxLength={100} />
            </Field>
            <Field label="Catatan" error={form.error("note")} className="sm:col-span-2">
              <Textarea rows={2} value={form.values.note} onChange={(e) => form.set("note", e.target.value)} placeholder="Catatan tambahan (opsional)" maxLength={1000} />
            </Field>
          </CardBody>
        </Card>

        <Card className="lg:self-start">
          <CardHeader title="Aksi" description="Simpan sebagai draft atau langsung tambahkan ke stok." />
          <CardBody className="space-y-2.5">
            <Can ability="inbounds.post">
              <Button type="button" variant="primary" className="w-full" onClick={() => save(true)} loading={action.isPending && !!(action.variables?.body as { submit?: number })?.submit}>
                {canApprove ? <Icons.check /> : <Icons.clock />} {canApprove ? "Simpan & Tambah Stok" : "Simpan & Ajukan"}
              </Button>
            </Can>
            <Button type="submit" variant="secondary" className="w-full" loading={action.isPending && !(action.variables?.body as { submit?: number })?.submit}>
              <Icons.save /> Simpan sebagai Draft
            </Button>
            <Button asChild variant="ghost" className="w-full">
              <Link href="/inbounds">Batal</Link>
            </Button>
            <p className="mt-2 flex items-start gap-2 rounded-xl bg-stone-50 p-3 text-[11px] leading-relaxed text-stone-500">
              <Icons.info className="mt-px size-3.5 shrink-0 text-stone-400" aria-hidden="true" />
              Stok hanya bertambah setelah dokumen disetujui. Draft masih bisa diubah kapan saja.
            </p>
          </CardBody>
        </Card>
      </div>

      <LineItems
        mode="inbound"
        catalog={catalog}
        rows={rows}
        onChange={setRows}
        errors={form.errors}
        locations={Array.isArray(data.locations) && data.locations.length ? locationOptions(data.locations, form.values.warehouse_id) : undefined}
        locationRequired={setting("locations.require_inbound") === true}
        lots={setting("lots.method") !== undefined ? { codeRequired: setting("lots.require_inbound") === true, expiryRequired: setting("lots.require_expiry") === true } : undefined}
      />
    </form>
  );
}

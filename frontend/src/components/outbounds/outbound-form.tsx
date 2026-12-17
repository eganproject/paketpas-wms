"use client";

import { defaultWarehouseId, WarehouseField } from "@/components/domain/warehouse";
import Link from "next/link";
import { useMemo, useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { initialRows, LineItems, lineRow, rowsPayload, type CatalogItem, type LineRow } from "@/components/inbounds/line-items";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Field } from "@/components/ui/field";
import { Input, Textarea, DateInput } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { todayIso } from "@/lib/format";
import { bundleRow, BundleRows, type BundleCatalogItem, type BundleRow } from "./bundle-rows";
import { ResiLookup } from "./resi-lookup";
import type { OutboundFormData } from "./types";
import { inputDate } from "@/components/inbounds/types";

/**
 * Form barang keluar (admin/outbounds/partials/form.blade.php): penjualan
 * manual dibuat di sini; dokumen pesanan marketplace (dibuat QC Kemas) juga
 * diubah di sini.
 */
export function OutboundForm({ data }: { data: OutboundFormData }) {
  const { can, setting } = useSession();
  const confirm = useConfirm();
  const outbound = data.outbound;
  const isEdit = !!outbound;
  const type = outbound?.type ?? data.defaultType;
  const marketplace = type === "marketplace";
  const canApprove = can("outbounds.approve");
  const action = useAdminAction();

  const form = useForm({
    date: inputDate(outbound?.date) ?? todayIso(),
    warehouse_id: outbound?.warehouse_id ? String(outbound.warehouse_id) : defaultWarehouseId(data.warehouses),
    recipient: outbound?.recipient ?? "",
    tracking_number: outbound?.tracking_number ?? "",
    sale_amount: outbound?.sale_amount !== null && outbound?.sale_amount !== undefined ? String(Math.round(Number(outbound.sale_amount))) : "",
    note: outbound?.note ?? "",
  });

  // Baris barang lepas: yang dipesan di luar paket.
  const [rows, setRows] = useState<LineRow[]>(() => initialRows(isEdit ? (data.loose_items ?? []) : []));
  const [bundles, setBundles] = useState<BundleRow[]>(() => (outbound?.bundles ?? []).map((b) => bundleRow({ bundle_id: b.bundle_id, quantity: b.quantity })));

  const { itemCatalog, bundleCatalog } = useMemo(() => {
    const items: CatalogItem[] = [];
    const packs: BundleCatalogItem[] = [];
    for (const p of data.products) {
      if (p.is_bundle) {
        packs.push({ id: p.id, sku: p.sku, name: p.name, unit: p.unit, available: p.available_stock ?? 0, units: (p.bundle_components ?? []).reduce((sum, c) => sum + Number(c.quantity), 0) });
      } else {
        items.push({ id: p.id, sku: p.sku, name: p.name, unit: p.unit, stock: p.available_stock ?? p.stock, is_bundle: false });
      }
    }
    return { itemCatalog: items, bundleCatalog: packs };
  }, [data.products]);

  const save = async (submit: boolean) => {
    if (submit && canApprove) {
      const ok = await confirm({ title: "Simpan dan setujui sekarang?", description: "Stok berkurang sekarang dan dokumen tidak bisa dibatalkan.", confirmLabel: "Ya, simpan" });
      if (!ok) return;
    }
    const values = form.values;
    action.mutate(
      {
        method: isEdit ? "PUT" : "POST",
        path: isEdit ? `/admin/outbounds/${outbound.id}` : "/admin/outbounds",
        body: {
          type,
          date: values.date,
          recipient: values.recipient,
          note: values.note,
          ...(marketplace
            ? { tracking_number: values.tracking_number }
            : can("fields.selling_price")
              ? { sale_amount: values.sale_amount === "" ? null : values.sale_amount }
              : {}),
          bundles: bundles.map((row) => ({ bundle_id: row.bundle_id, quantity: row.quantity })),
          items: rowsPayload(rows, "outbound"),
          ...(submit ? { submit: 1 } : {}),
        },
      },
      { onError: (error) => form.setErrors(error.errors) },
    );
  };

  const submitting = (action.variables?.body as { submit?: number } | undefined)?.submit === 1;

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
          <CardHeader title="Informasi Dokumen" />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Nomor Dokumen" hint="Dibuat otomatis oleh sistem.">
              <Input value={data.code} disabled className="font-mono" />
            </Field>
            <Field label="Tanggal" required error={form.error("date")} hint="Tanggal barang dikirim dari gudang. Mutasi stok dicatat pada tanggal ini.">
              <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} />
            </Field>
            <WarehouseField warehouses={data.warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} hint="Gudang asal barang. Stok gudang ini yang berkurang." />
            <Field label="Penerima" required error={form.error("recipient")} hint="Nama pembeli, toko, atau pihak yang menerima barang." className="sm:col-span-2">
              <Input value={form.values.recipient} onChange={(e) => form.set("recipient", e.target.value)} placeholder="Nama pembeli, toko, atau cabang tujuan" maxLength={255} />
            </Field>
            {marketplace ? (
              <div className="sm:col-span-2">
                <Field label="Nomor Resi" required error={form.error("tracking_number")} hint="Dicari otomatis ke pesanan toko TikTok Shop atau Shopee yang sudah masuk.">
                  <Input
                    value={form.values.tracking_number}
                    onChange={(e) => form.set("tracking_number", e.target.value)}
                    className="font-mono uppercase"
                    placeholder="SPXID01234567890"
                    autoCapitalize="characters"
                    autoComplete="off"
                  />
                </Field>
                <ResiLookup tracking={form.values.tracking_number} onApply={(found) => setRows(found.length ? found.map((row) => lineRow(row)) : [lineRow()])} />
              </div>
            ) : can("fields.selling_price") ? (
              <Field
                label="Total Harga Jual"
                error={form.error("sale_amount")}
                required={setting("sales.require_sale_amount") === true}
                hint={setting("sales.require_sale_amount") === true ? "Rupiah. Wajib diisi (Pengaturan Modul)." : "Rupiah. Boleh dikosongkan bila harganya belum diketahui."} className="sm:col-span-2">
                <MoneyInput value={form.values.sale_amount} onValueChange={(raw) => form.set("sale_amount", raw)} placeholder="mis. 450.000" />
              </Field>
            ) : null}
            <Field label="Catatan" error={form.error("note")} className="sm:col-span-2">
              <Textarea rows={2} value={form.values.note} onChange={(e) => form.set("note", e.target.value)} placeholder="Catatan tambahan (opsional)" />
            </Field>
          </CardBody>
        </Card>

        <Card className="lg:self-start">
          <CardHeader title="Aksi" />
          <CardBody className="space-y-2.5">
            {marketplace ? (
              <>
                <Button type="submit" variant="primary" className="w-full" loading={action.isPending}>
                  <Icons.scanBarcode /> {isEdit ? "Simpan & Lanjut Scan" : "Simpan & Mulai Scan"}
                </Button>
                <p className="flex items-start gap-2 rounded-lg bg-blue-50 p-3 text-xs leading-relaxed text-blue-800">
                  <Icons.shield className="mt-px size-3.5 shrink-0 text-blue-600" aria-hidden="true" />
                  {isEdit
                    ? "Setelah disimpan, Anda kembali ke halaman verifikasi. Hasil scan yang masih cocok tetap tersimpan; hanya baris yang berubah, dan resi bila nomornya diganti, yang perlu diulang."
                    : "Pesanan marketplace tidak bisa langsung diproses. Setelah disimpan, Anda diarahkan ke halaman verifikasi untuk scan resi lalu scan barang."}
                </p>
              </>
            ) : (
              <>
                <Can ability="outbounds.post">
                  <Button type="button" variant="primary" className="w-full" onClick={() => save(true)} loading={action.isPending && submitting}>
                    <Icons.check /> {canApprove ? "Simpan & Kurangi Stok" : "Simpan & Ajukan"}
                  </Button>
                </Can>
                <Button type="submit" variant="secondary" className="w-full" loading={action.isPending && !submitting}>
                  <Icons.save /> Simpan sebagai Draft
                </Button>
              </>
            )}
            <Button asChild variant="ghost" className="w-full">
              <Link href={isEdit ? `/outbounds/detail?id=${outbound.id}` : "/outbounds"}>Batal</Link>
            </Button>
          </CardBody>
        </Card>
      </div>

      <BundleRows catalog={bundleCatalog} rows={bundles} onChange={setBundles} errors={form.errors} />
      <LineItems mode="outbound" catalog={itemCatalog} rows={rows} onChange={setRows} errors={form.errors} />
    </form>
  );
}

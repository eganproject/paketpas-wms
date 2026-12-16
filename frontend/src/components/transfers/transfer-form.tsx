"use client";

import Link from "next/link";
import { useMemo, useState } from "react";
import { defaultWarehouseId, warehouseOptions } from "@/components/domain/warehouse";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { initialRows, LineItems, lineRow, lineSummary, type CatalogItem, type LineRow } from "@/components/inbounds/line-items";
import { inputDate } from "@/components/inbounds/types";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Alert, EmptyState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { DateInput, Input, Select, Textarea } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { formatNumber, todayIso } from "@/lib/format";
import { CartonScan, type TransferCarton } from "./carton-scan";
import { asMap, type TransferFormData } from "./types";

/**
 * Form pindah stok antar gudang (StockTransferController create/edit).
 * Stok yang ditampilkan per baris adalah saldo layak jual di gudang asal.
 */
export function TransferForm({ data, from }: { data: TransferFormData; from?: string | null }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const action = useAdminAction();
  const transfer = data.transfer;
  const isEdit = !!transfer;
  const stocks = useMemo(() => asMap(data.warehouse_stocks), [data.warehouse_stocks]);
  const options = warehouseOptions(data.warehouses);

  const initialFrom =
    transfer?.from_warehouse_id ? String(transfer.from_warehouse_id) : from && data.warehouses.some((w) => String(w.id) === from) ? from : defaultWarehouseId(data.warehouses);
  const initialTo = transfer?.to_warehouse_id ? String(transfer.to_warehouse_id) : String(data.warehouses.find((w) => String(w.id) !== initialFrom)?.id ?? "");

  const form = useForm({
    date: inputDate(transfer?.date) ?? todayIso(),
    from_warehouse_id: initialFrom,
    to_warehouse_id: initialTo,
    note: transfer?.note ?? "",
  });
  const [rows, setRows] = useState<LineRow[]>(() => initialRows(transfer?.items.map((item) => ({ product_id: item.product_id, quantity: item.quantity }))));
  const [cartons, setCartons] = useState<TransferCarton[]>(() => (transfer?.carton_links ?? []).map((link) => link.carton).filter((c): c is TransferCarton => !!c));

  // Isi koli yang discan masuk ke baris barangnya (baris baru bila belum ada).
  const addCarton = (carton: TransferCarton) => {
    setCartons((current) => [...current, carton]);
    setRows((current) => {
      const id = String(carton.product_id);
      const index = current.findIndex((row) => row.product_id === id);
      if (index >= 0) return current.map((row, i) => (i === index ? { ...row, quantity: Number(row.quantity || 0) + carton.quantity } : row));
      const blank = current.findIndex((row) => !row.product_id);
      const row = lineRow({ product_id: id, quantity: carton.quantity });
      return blank >= 0 ? current.map((r, i) => (i === blank ? row : r)) : [...current, row];
    });
  };
  const removeCarton = (carton: TransferCarton) => {
    setCartons((current) => current.filter((c) => c.id !== carton.id));
    setRows((current) =>
      current.map((row) => (row.product_id === String(carton.product_id) ? { ...row, quantity: Math.max(0, Number(row.quantity || 0) - carton.quantity) } : row)).filter((row) => !row.product_id || Number(row.quantity) > 0),
    );
  };
  const setFrom = (value: string) => {
    // Koli terikat ke gudang asal: ganti gudang asal = daftar koli dikosongkan.
    if (cartons.length) cartons.forEach(removeCarton);
    form.set("from_warehouse_id", value);
  };

  const source = form.values.from_warehouse_id;
  const catalog: CatalogItem[] = useMemo(
    () =>
      data.products
        .map((p) => ({ id: p.id, sku: p.sku, name: p.name, unit: p.unit, stock: Number(stocks[String(p.id)]?.[source] ?? 0), is_bundle: false }))
        // Barang yang tidak ada di gudang asal disembunyikan, kecuali sudah dipilih di draf ini.
        .filter((p) => p.stock > 0 || rows.some((row) => row.product_id === String(p.id))),
    [data.products, stocks, source, rows],
  );
  const summary = lineSummary(rows, catalog);
  const sameWarehouse = !!source && source === form.values.to_warehouse_id;

  if (data.warehouses.length < 2) {
    return (
      <Card>
        <EmptyState
          icon={Icons.warehouse}
          title="Butuh minimal dua gudang aktif"
          description="Tambahkan gudang kedua dulu, lalu stok bisa dipindahkan antar gudang."
          action={
            <Can ability="warehouses.manage">
              <Button asChild variant="primary">
                <Link href="/warehouses">
                  <Icons.plus /> Kelola Gudang
                </Link>
              </Button>
            </Can>
          }
        />
      </Card>
    );
  }

  const save = async (post: boolean) => {
    if (post) {
      const ok = await confirm({
        title: "Proses pindah stok sekarang?",
        description: "Stok langsung berkurang di gudang asal dan bertambah di gudang tujuan. Dokumen tidak bisa diubah lagi.",
        confirmLabel: "Ya, proses",
      });
      if (!ok) return;
    }
    action.mutate(
      {
        method: isEdit ? "PUT" : "POST",
        path: isEdit ? `/admin/transfers/${transfer.id}` : "/admin/transfers",
        body: {
          ...form.values,
          note: form.values.note || null,
          items: rows.map((row) => ({ product_id: row.product_id, quantity: row.quantity })),
          cartons: cartons.map((carton) => carton.id),
          ...(post ? { post: 1 } : {}),
        },
      },
      { onError: (error) => form.setErrors(error.errors) },
    );
  };
  const posting = action.isPending && !!(action.variables?.body as { post?: number } | undefined)?.post;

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
          <CardHeader title="Informasi Dokumen" description="Barang dipindah dari gudang asal ke gudang tujuan." />
          <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Nomor Dokumen" hint="Dibuat otomatis oleh sistem.">
              <Input value={data.code} disabled className="font-mono" />
            </Field>
            <Field label="Tanggal" required error={form.error("date")}>
              <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} />
            </Field>
            <Field label="Gudang Asal" required error={form.error("from_warehouse_id")} hint="Stok gudang ini yang berkurang.">
              <Select aria-label="Gudang asal" value={form.values.from_warehouse_id} onChange={(e) => setFrom(e.target.value)} options={options} />
            </Field>
            <Field label="Gudang Tujuan" required error={form.error("to_warehouse_id") ?? (sameWarehouse ? "Gudang tujuan harus berbeda dari gudang asal." : undefined)} hint="Stok gudang ini yang bertambah.">
              <Select aria-label="Gudang tujuan" value={form.values.to_warehouse_id} onChange={(e) => form.set("to_warehouse_id", e.target.value)} options={options} />
            </Field>
            <Field label="Catatan" error={form.error("note")} className="sm:col-span-2">
              <Textarea rows={2} value={form.values.note} onChange={(e) => form.set("note", e.target.value)} placeholder="Mis. nomor surat jalan atau nama pengantar (opsional)" maxLength={1000} />
            </Field>
          </CardBody>
        </Card>

        <Card className="lg:self-start">
          <CardHeader title="Aksi" description="Simpan sebagai draf atau langsung pindahkan stok." />
          <CardBody className="space-y-2.5">
            <Can ability="transfers.post">
              <Button type="button" variant="primary" className="w-full" onClick={() => save(true)} loading={posting} disabled={sameWarehouse || summary.overStock}>
                <Icons.check /> Simpan & Proses
              </Button>
            </Can>
            <Button type="submit" variant={can("transfers.post") ? "secondary" : "primary"} className="w-full" loading={action.isPending && !posting} disabled={sameWarehouse}>
              <Icons.save /> Simpan sebagai Draf
            </Button>
            <Button asChild variant="ghost" className="w-full">
              <Link href={isEdit ? `/transfers/detail?id=${transfer.id}` : "/transfers"}>Batal</Link>
            </Button>
            <p className="mt-2 flex items-start gap-2 rounded-xl bg-stone-50 p-3 text-[11px] leading-relaxed text-stone-500">
              <Icons.info className="mt-px size-3.5 shrink-0 text-stone-400" aria-hidden="true" />
              Total stok barang tidak berubah, hanya lokasinya. Draf belum memindahkan stok.
            </p>
          </CardBody>
        </Card>
      </div>

      {summary.filled ? (
        <p className="text-xs text-stone-500" aria-live="polite">
          {formatNumber(summary.total)} unit akan dipindah.
        </p>
      ) : null}

      <CartonScan from={form.values.from_warehouse_id} cartons={cartons} onAdd={addCarton} onRemove={removeCarton} error={form.errors.cartons?.join(" ") ?? form.error("cartons")} />

      <LineItems
        mode="outbound"
        catalog={catalog}
        rows={rows}
        onChange={setRows}
        errors={form.errors}
        title="Barang yang Dipindah"
        withNote={false}
        emptyState={
          <div className="p-4 sm:p-5">
            <Alert tone="info">Gudang asal belum punya stok layak jual. Pilih gudang asal lain.</Alert>
          </div>
        }
      />
    </form>
  );
}

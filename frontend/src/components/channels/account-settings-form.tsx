"use client";

import { hasManyWarehouses, warehouseOptions, type WarehouseOption } from "@/components/domain/warehouse";
import type { FormEvent } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Checkbox, Select } from "@/components/ui/input";
import { Field } from "@/components/ui/field";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import type { ChannelAccountRow } from "./shared";

/** Saklar per toko (PUT /admin/channels/{id}); sama dengan form di kartu toko Blade. */
export function AccountSettingsForm({ account, warehouses }: { account: ChannelAccountRow; warehouses?: WarehouseOption[] }) {
  const multi = hasManyWarehouses(warehouses);
  const form = useForm({
    is_active: Boolean(account.is_active),
    order_sync_enabled: Boolean(account.order_sync_enabled),
    stock_push_enabled: Boolean(account.stock_push_enabled),
    confirm_single_writer: false,
    stock_warehouse_id: account.stock_warehouse_id ? String(account.stock_warehouse_id) : "",
  });
  const action = useAdminAction({ followRedirect: false });

  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      {
        method: "PUT",
        path: `/admin/channels/${account.id}`,
        // Sumber stok hanya dikirim bila pilihan gudangnya tampil.
        body: {
          is_active: form.values.is_active,
          order_sync_enabled: form.values.order_sync_enabled,
          stock_push_enabled: form.values.stock_push_enabled,
          confirm_single_writer: form.values.confirm_single_writer,
          ...(multi ? { stock_warehouse_id: form.values.stock_warehouse_id || null } : {}),
        },
      },
      {
        onSuccess: () => form.setDirty(false),
        onError: (error) => {
          if (error.isValidation) form.setErrors(error.errors);
        },
      },
    );
  };

  const confirmError = form.error("confirm_single_writer");
  const pushError = form.error("stock_push_enabled");

  return (
    <form onSubmit={submit} className="mt-4 space-y-3 border-t border-line pt-4" aria-label={`Pengaturan ${account.name}`}>
      <Checkbox
        label="Toko aktif"
        description="Matikan untuk menghentikan semua sinkron toko ini sementara."
        checked={form.values.is_active}
        onChange={(e) => form.set("is_active", e.target.checked)}
      />
      <Checkbox
        label="Tarik pesanan & retur"
        description="Pesanan yang sudah beresi dan SKU-nya terpetakan masuk ke Pesanan untuk dikemas di QC Kemas; stoknya ditahan sejak pesanan masuk. Retur dibuatkan dokumen draf."
        checked={form.values.order_sync_enabled}
        onChange={(e) => form.set("order_sync_enabled", e.target.checked)}
      />
      <Checkbox
        label="Kirim stok ke toko"
        description="Stok listing yang sudah dipetakan dikirim ke toko. Hanya satu aplikasi yang boleh mengirim stok ke satu toko."
        checked={form.values.stock_push_enabled}
        onChange={(e) => form.set("stock_push_enabled", e.target.checked)}
        aria-invalid={pushError ? true : undefined}
      />
      {multi ? (
        <Field label="Sumber stok" error={form.error("stock_warehouse_id")} hint="Stok yang dikirim ke toko ini: jumlah semua gudang, atau hanya satu gudang. Pesanan toko ini juga otomatis dikirim dari gudang itu.">
          <Select
            aria-label={`Sumber stok ${account.name}`}
            value={form.values.stock_warehouse_id}
            onChange={(e) => form.set("stock_warehouse_id", e.target.value)}
            placeholder="Semua gudang (jumlah)"
            options={warehouseOptions(warehouses)}
          />
        </Field>
      ) : null}
      {!account.stock_push_enabled ? (
        <label className="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
          <input
            type="checkbox"
            className="mt-0.5 size-4 shrink-0 accent-brand-500"
            checked={form.values.confirm_single_writer}
            onChange={(e) => form.set("confirm_single_writer", e.target.checked)}
            aria-invalid={confirmError ? true : undefined}
          />
          <span>Saya sudah mematikan kirim stok dari aplikasi lain (mis. Optima) untuk toko ini. Wajib dicentang saat menyalakan kirim stok.</span>
        </label>
      ) : null}
      {confirmError ? (
        <p role="alert" className="text-xs font-medium text-red-600">
          {confirmError}
        </p>
      ) : null}
      {pushError ? (
        <p role="alert" className="text-xs font-medium text-red-600">
          {pushError}
        </p>
      ) : null}
      <div className="flex justify-end">
        <Button type="submit" size="sm" loading={action.isPending}>
          <Icons.check /> Simpan pengaturan
        </Button>
      </div>
    </form>
  );
}

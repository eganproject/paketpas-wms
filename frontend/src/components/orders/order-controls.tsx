"use client";

import { defaultWarehouseId, hasManyWarehouses, WarehouseField, type WarehouseOption } from "@/components/domain/warehouse";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { Modal } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { Input, DateTimeInput } from "@/components/ui/input";
import { Tooltip } from "@/components/ui/tooltip";
import { useAdminAction } from "@/hooks/use-admin-action";
import type { ShipmentOrderRow } from "./types";
import { dmyHm, endOfTodayInput, toLocalInput } from "./utils";

/** Saringan halaman Pesanan yang ikut dikirim bersama aksi (FILTER_KEYS di OrderController). */
export const ORDER_FILTER_KEYS = [
  "stage",
  "search",
  "search_by",
  "marketplace",
  "store",
  "courier",
  "duplicate",
  "unmatched",
  "from",
  "to",
  "range",
  "sort",
  "per_page",
  "ready",
  "deadline",
  "warehouse",
] as const;

/**
 * Tandai batal / cabut pembatalan (partial cancel-control). Hanya untuk
 * pemegang izin imports.cancel.
 */
export function OrderCancelControl({ order, filters }: { order: ShipmentOrderRow; filters: Record<string, string> }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });
  const [marking, setMarking] = useState(false);
  const [reason, setReason] = useState("");
  const [error, setError] = useState<string | undefined>();

  if (!can("imports.cancel")) return null;

  if (order.is_cancelled) {
    const restore = async () => {
      const ok = await confirm({ title: "Cabut pembatalan pesanan ini?", description: "Pesanan kembali masuk antrean kemas dan kirim.", confirmLabel: "Ya, cabut" });
      if (!ok) return;
      action.mutate({ method: "DELETE", path: `/admin/imports/orders/${order.id}/cancel`, body: filters });
    };
    return (
      <Button variant="ghost" size="sm" onClick={restore} loading={action.isPending} className="text-xs text-stone-600">
        <Icons.refresh /> Cabut pembatalan
      </Button>
    );
  }

  if (order.cancellation_blocker) {
    return (
      <Tooltip content={order.cancellation_blocker}>
        <span tabIndex={0} className="inline-flex h-8 cursor-help items-center gap-1.5 rounded-lg px-2.5 text-[11px] font-medium text-stone-400">
          <Icons.circleX className="size-3.5" aria-hidden="true" /> Tidak bisa batal
          <span className="sr-only">: {order.cancellation_blocker}</span>
        </span>
      </Tooltip>
    );
  }

  const submit = () => {
    setError(undefined);
    action.mutate(
      { method: "POST", path: `/admin/imports/orders/${order.id}/cancel`, body: { ...filters, cancellation_reason: reason } },
      {
        onSuccess: () => {
          setMarking(false);
          setReason("");
        },
        onError: (e) => setError(e.errors.cancellation_reason?.[0]),
      },
    );
  };

  if (!marking) {
    const button = (
      <Button variant="ghost" size="sm" onClick={() => setMarking(true)} className="text-xs text-red-600 hover:bg-red-50 hover:text-red-700">
        <Icons.circleX /> Tandai batal
      </Button>
    );
    return order.stage === "dikirim" ? (
      <Tooltip content="Batal setelah serah terima: paket ini di-QC kemas hari ini, jadi masih bisa dibatalkan. Stoknya akan dikembalikan; ambil kembali paketnya dari kurir.">
        {button}
      </Tooltip>
    ) : (
      button
    );
  }

  return (
    <form
      className="mt-1 w-full space-y-1.5 sm:w-56"
      onSubmit={(e) => {
        e.preventDefault();
        submit();
      }}
    >
      <Field label={<span className="sr-only">Alasan pembatalan resi {order.tracking_number}</span>} error={error}>
        <Input value={reason} onChange={(e) => setReason(e.target.value)} required maxLength={255} placeholder="Alasan pembatalan…" autoFocus className="h-9 text-xs" />
      </Field>
      <div className="flex gap-1.5">
        <Button type="submit" variant="danger" size="sm" className="flex-1" loading={action.isPending}>
          Batalkan Pesanan
        </Button>
        <Button type="button" variant="secondary" size="sm" className="flex-1" onClick={() => setMarking(false)}>
          Tutup
        </Button>
      </div>
    </form>
  );
}

/** Ubah batas kirim satu resi (PUT/DELETE /admin/orders/{id}/deadline). Izin imports.create. */
export function OrderDeadlineControl({ order }: { order: ShipmentOrderRow }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });
  const [open, setOpen] = useState(false);
  const [value, setValue] = useState("");
  const [error, setError] = useState<string | undefined>();

  if (!can("imports.create") || !order.is_open) return null;

  const show = () => {
    setValue(order.ship_by ? toLocalInput(order.ship_by) : endOfTodayInput());
    setError(undefined);
    setOpen(true);
  };

  const save = () =>
    action.mutate(
      { method: "PUT", path: `/admin/orders/${order.id}/deadline`, body: { ship_by: value } },
      { onSuccess: () => setOpen(false), onError: (e) => setError(e.errors.ship_by?.[0]) },
    );

  const reset = async () => {
    const ok = await confirm({ title: "Kembalikan batas kirim ke hitungan sistem?", description: "Batas kirim yang diisi manual untuk resi ini akan dihapus.", confirmLabel: "Ya, kembalikan" });
    if (!ok) return;
    action.mutate({ method: "DELETE", path: `/admin/orders/${order.id}/deadline` }, { onSuccess: () => setOpen(false) });
  };

  return (
    <>
      <Button variant="ghost" size="icon-sm" onClick={show} aria-label={`Ubah batas kirim ${order.tracking_number}`} title="Ubah batas kirim">
        <Icons.clock />
      </Button>
      <Modal
        open={open}
        onOpenChange={setOpen}
        size="sm"
        title="Batas kirim resi ini"
        description={<span className="font-mono">{order.tracking_number}</span>}
        footer={
          <div className="flex w-full flex-col-reverse gap-2 sm:flex-row sm:justify-end">
            {order.is_ship_by_locked ? (
              <Button variant="ghost" onClick={reset} disabled={action.isPending}>
                Kembalikan ke hitungan sistem
              </Button>
            ) : null}
            <Button onClick={save} loading={action.isPending} disabled={!value}>
              Simpan Batas Kirim
            </Button>
          </div>
        }
      >
        <form
          onSubmit={(e) => {
            e.preventDefault();
            save();
          }}
        >
          <Field label="Batas kirim" required error={error} hint={`Hitungan sistem: ${order.computed_ship_by ? dmyHm(order.computed_ship_by) : "belum ada"}`}>
            <DateTimeInput value={value} onChange={(e) => setValue(e.target.value)} required />
          </Field>
        </form>
      </Modal>
    </>
  );
}

/**
 * Pindah gudang pengirim satu pesanan (PUT /admin/orders/{id}/warehouse).
 * Tidak tampil bila hanya ada satu gudang atau paketnya sudah dikirim.
 */
export function OrderWarehouseControl({ order, warehouses }: { order: ShipmentOrderRow; warehouses: WarehouseOption[] | undefined }) {
  const { can } = useSession();
  const action = useAdminAction({ followRedirect: false });
  const [open, setOpen] = useState(false);
  const [value, setValue] = useState("");
  const [error, setError] = useState<string | undefined>();

  if (!can("imports.create") || !order.is_open || !hasManyWarehouses(warehouses)) return null;

  const show = () => {
    setValue(order.warehouse_id ? String(order.warehouse_id) : defaultWarehouseId(warehouses));
    setError(undefined);
    setOpen(true);
  };

  const save = () =>
    action.mutate(
      { method: "PUT", path: `/admin/orders/${order.id}/warehouse`, body: { warehouse_id: value } },
      { onSuccess: () => setOpen(false), onError: (e) => setError(e.errors.warehouse_id?.[0]) },
    );

  return (
    <>
      <Button variant="ghost" size="icon-sm" onClick={show} aria-label={`Ubah gudang pengirim ${order.tracking_number}`} title="Ubah gudang pengirim">
        <Icons.warehouse />
      </Button>
      <Modal
        open={open}
        onOpenChange={setOpen}
        size="sm"
        title="Gudang pengirim"
        description={<span className="font-mono">{order.tracking_number}</span>}
        footer={
          <Button onClick={save} loading={action.isPending} disabled={!value}>
            Simpan
          </Button>
        }
      >
        <WarehouseField
          warehouses={warehouses}
          value={value}
          onChange={setValue}
          error={error}
          hint="Paket dikemas dan stoknya diambil dari gudang ini. Dokumen kirim yang belum diproses ikut pindah."
        />
      </Modal>
    </>
  );
}

/**
 * Batas kirim normal: pesanan harus dikirim paling lambat N hari setelah
 * dibayar (pesanan Instan/same day: hari itu juga). Disimpan lewat
 * PUT /admin/orders/settings dan langsung menghitung ulang batas kirim.
 */
export function ShipDaysControl({ days }: { days: number }) {
  const [open, setOpen] = useState(false);
  const [value, setValue] = useState(String(days));
  const [error, setError] = useState<string | undefined>();
  const action = useAdminAction({ followRedirect: false });

  const save = (event: React.FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "PUT", path: "/admin/orders/settings", body: { normal_ship_days: value } },
      { onSuccess: () => setOpen(false), onError: (e) => setError(e.errors?.normal_ship_days?.[0]) },
    );
  };

  return (
    <>
      <Button
        variant="secondary"
        onClick={() => {
          setValue(String(days));
          setError(undefined);
          setOpen(true);
        }}
        title="Atur berapa hari setelah dibayar pesanan harus dikirim"
      >
        <Icons.clock /> Batas kirim: {days} hari
      </Button>
      <Modal
        open={open}
        onOpenChange={setOpen}
        title="Batas kirim pesanan"
        description="Pesanan biasa harus dikirim paling lambat sekian hari setelah dibayar. Pesanan Instan atau same day tetap harus dikirim hari itu juga."
        size="sm"
        footer={
          <>
            <Button variant="ghost" onClick={() => setOpen(false)}>
              Batal
            </Button>
            <Button type="submit" form="ship-days-form" loading={action.isPending}>
              Simpan
            </Button>
          </>
        }
      >
        <form id="ship-days-form" onSubmit={save}>
          <Field label="Hari setelah dibayar" error={error} hint="0 berarti hari itu juga. Batas kirim pesanan yang belum dikirim langsung dihitung ulang.">
            <Input type="number" inputMode="numeric" min={0} max={30} step={1} value={value} onChange={(e) => setValue(e.target.value)} required className="w-32" />
          </Field>
        </form>
      </Modal>
    </>
  );
}

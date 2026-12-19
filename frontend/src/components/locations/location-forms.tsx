"use client";

import { defaultWarehouseId, WarehouseField } from "@/components/domain/warehouse";
import type { WarehouseOption } from "@/components/domain/warehouse";
import { Icons } from "@/components/icons";
import { useConfirm } from "@/components/ui/confirm";
import { Button } from "@/components/ui/button";
import { Modal } from "@/components/ui/dialog";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { useMeasureUnits } from "@/components/domain/measure";
import { cbmToVolume, kgToWeight, volumeToCbm, weightToKg } from "@/lib/measure";
import type { LocationRow } from "./types";

const trim = (n: number) => String(Math.round(n * 10000) / 10000);

interface FormContext {
  warehouses?: WarehouseOption[];
  types?: Record<string, string>;
}

const typeOptions = (types: Record<string, string> | undefined) => Object.entries(types ?? {}).map(([value, label]) => ({ value, label }));

/** Tambah / ubah satu lokasi rak (LocationController store/update/destroy). */
export function LocationModal({ location, data, onClose, onDeleted }: { location: LocationRow | null; data: FormContext | undefined; onClose: () => void; onDeleted?: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const remove = useAdminAction({ followRedirect: false });
  const confirm = useConfirm();
  const units = useMeasureUnits();
  const form = useForm({
    warehouse_id: location ? String(location.warehouse_id) : defaultWarehouseId(data?.warehouses),
    max_volume: location?.max_cbm ? trim(cbmToVolume(Number(location.max_cbm), units.volume)) : "",
    max_weight: location?.max_weight_kg ? trim(kgToWeight(Number(location.max_weight_kg), units.weight)) : "",
    code: location?.code ?? "",
    zone: location?.zone ?? "",
    name: location?.name ?? "",
    type: location?.type ?? "storage",
    pick_sequence: location?.pick_sequence ?? 0,
    is_active: location?.is_active ?? true,
  });

  const save = () =>
    action.mutate(
      {
        method: location ? "PUT" : "POST",
        path: location ? `/admin/locations/${location.id}` : "/admin/locations",
        body: (({ max_volume, max_weight, ...rest }) => ({
          ...rest,
          zone: rest.zone || null,
          name: rest.name || null,
          // Disimpan dalam m³ dan kg, ditampilkan dalam satuan Pengaturan Modul.
          max_cbm: Number(max_volume) > 0 ? volumeToCbm(Number(max_volume), units.volume) : null,
          max_weight_kg: Number(max_weight) > 0 ? weightToKg(Number(max_weight), units.weight) : null,
        }))(form.values),
      },
      { onSuccess: onClose, onError: (e) => form.setErrors(e.errors) },
    );

  const destroy = async () => {
    if (!location) return;
    const ok = await confirm({
      title: `Hapus lokasi ${location.code}?`,
      description: "Lokasi yang pernah dipakai tidak dihapus, hanya dinonaktifkan supaya riwayatnya tetap ada.",
      confirmLabel: "Ya, hapus",
      danger: true,
    });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/locations/${location.id}` }, { onSuccess: () => (onDeleted ?? onClose)() });
  };

  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      size="sm"
      title={location ? `Ubah lokasi ${location.code}` : "Tambah lokasi rak"}
      footer={
        <div className="flex w-full items-center justify-between gap-2">
          {location ? (
            <Button variant="ghost" className="text-red-600 hover:bg-red-50" onClick={destroy} loading={remove.isPending}>
              <Icons.trash /> Hapus
            </Button>
          ) : (
            <span />
          )}
          <Button onClick={save} loading={action.isPending}>
            <Icons.save /> Simpan
          </Button>
        </div>
      }
    >
      <form
        className="space-y-4"
        onSubmit={(e) => {
          e.preventDefault();
          save();
        }}
      >
        <WarehouseField warehouses={data?.warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} />
        <Field label="Kode lokasi" required error={form.error("code")} hint="Unik per gudang, mis. A-01-02 (zona-rak-tingkat). Dicetak di label QR.">
          <Input value={form.values.code} onChange={(e) => form.set("code", e.target.value.toUpperCase())} className="font-mono" maxLength={50} placeholder="A-01-02" autoFocus />
        </Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label="Zona" error={form.error("zone")}>
            <Input value={form.values.zone} onChange={(e) => form.set("zone", e.target.value.toUpperCase())} className="font-mono" maxLength={50} placeholder="A" />
          </Field>
          <Field label="Urutan jalur" error={form.error("pick_sequence")} hint="Kecil = dilewati lebih dulu.">
            <Input type="number" inputMode="numeric" min={0} value={form.values.pick_sequence} onChange={(e) => form.set("pick_sequence", Number(e.target.value || 0))} />
          </Field>
        </div>
        <Field label="Jenis" error={form.error("type")}>
          <Select value={form.values.type} onChange={(e) => form.set("type", e.target.value)} options={typeOptions(data?.types)} aria-label="Jenis lokasi" />
        </Field>
        <Field label="Keterangan" error={form.error("name")}>
          <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} maxLength={100} placeholder="Mis. rak besi depan, barang besar" />
        </Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label={`Kapasitas ${units.volumeTitle.toLowerCase()} (${units.volumeLabel})`} error={form.error("max_cbm")} hint="Kosong = tanpa batas.">
            <Input type="number" inputMode="decimal" min={0} step="any" value={form.values.max_volume} onChange={(e) => form.set("max_volume", e.target.value)} placeholder="mis. 1,2" className="text-right tabular" />
          </Field>
          <Field label={`Kapasitas berat (${units.weightLabel})`} error={form.error("max_weight_kg")} hint="Beban maks. rak.">
            <Input type="number" inputMode="decimal" min={0} step="any" value={form.values.max_weight} onChange={(e) => form.set("max_weight", e.target.value)} placeholder="mis. 300" className="text-right tabular" />
          </Field>
        </div>
        {location ? (
          <Checkbox
            label="Lokasi aktif"
            description="Lokasi nonaktif tidak bisa dipilih sebagai tujuan. Barang yang masih ada di sana tetap bisa diambil."
            checked={form.values.is_active}
            onChange={(e) => form.set("is_active", e.target.checked)}
          />
        ) : null}
      </form>
    </Modal>
  );
}

/** Buat banyak lokasi dari pola zona-rak-tingkat-bin (LocationController::bulk). */
export function LocationBulkModal({ data, onClose }: { data: FormContext | undefined; onClose: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const form = useForm({
    warehouse_id: defaultWarehouseId(data?.warehouses),
    prefix: "A",
    rack_from: 1,
    rack_to: 5,
    level_from: 1 as number | "",
    level_to: 4 as number | "",
    bin_from: "" as number | "",
    bin_to: "" as number | "",
    separator: "-",
    pad: 2,
    type: "storage",
  });
  const v = form.values;
  const range = (from: number | "", to: number | "") => (from === "" || to === "" ? 1 : Math.max(0, Number(to) - Number(from) + 1));
  const count = range(v.rack_from, v.rack_to) * range(v.level_from, v.level_to) * range(v.bin_from, v.bin_to);
  const pad = (n: number | "") => String(n).padStart(Number(v.pad) || 1, "0");
  const sample = (rack: number | "", level: number | "", bin: number | "") =>
    [v.prefix.trim().toUpperCase() || null, pad(rack), level === "" ? null : pad(level), bin === "" ? null : pad(bin)].filter(Boolean).join(v.separator);

  const save = () =>
    action.mutate(
      {
        method: "POST",
        path: "/admin/locations/bulk",
        body: {
          ...v,
          level_from: v.level_from === "" ? null : v.level_from,
          level_to: v.level_to === "" ? null : v.level_to,
          bin_from: v.bin_from === "" ? null : v.bin_from,
          bin_to: v.bin_to === "" ? null : v.bin_to,
        },
      },
      { onSuccess: onClose, onError: (e) => form.setErrors(e.errors) },
    );

  const num = (key: "rack_from" | "rack_to" | "level_from" | "level_to" | "bin_from" | "bin_to", label: string, optional = false) => (
    <Field label={label} error={form.error(key)}>
      <Input
        type="number"
        inputMode="numeric"
        min={0}
        value={v[key]}
        placeholder={optional ? "–" : undefined}
        onChange={(e) => form.set(key, (e.target.value === "" ? (optional ? "" : 0) : Number(e.target.value)) as never)}
      />
    </Field>
  );

  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title="Buat lokasi massal"
      description="Semua kombinasi zona, rak, tingkat, dan bin dibuat sekaligus. Kode yang sudah ada dilewati."
      footer={
        <Button onClick={save} loading={action.isPending} disabled={count < 1 || count > 1000}>
          <Icons.plus /> Buat {count.toLocaleString("id-ID")} lokasi
        </Button>
      }
    >
      <div className="space-y-4">
        <WarehouseField warehouses={data?.warehouses} value={v.warehouse_id} onChange={(value) => form.set("warehouse_id", value)} error={form.error("warehouse_id")} />
        <div className="grid grid-cols-3 gap-3">
          <Field label="Awalan / zona" error={form.error("prefix")} className="col-span-1">
            <Input value={v.prefix} onChange={(e) => form.set("prefix", e.target.value.toUpperCase())} className="font-mono" maxLength={20} placeholder="A" />
          </Field>
          <Field label="Pemisah">
            <Select value={v.separator} onChange={(e) => form.set("separator", e.target.value)} options={[{ value: "-", label: "A-01-01" }, { value: ".", label: "A.01.01" }, { value: "/", label: "A/01/01" }]} aria-label="Pemisah" />
          </Field>
          <Field label="Digit angka">
            <Select value={String(v.pad)} onChange={(e) => form.set("pad", Number(e.target.value))} options={[{ value: "1", label: "1 (A-1)" }, { value: "2", label: "2 (A-01)" }, { value: "3", label: "3 (A-001)" }]} aria-label="Digit angka" />
          </Field>
        </div>
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-6">
          <div className="col-span-2 grid grid-cols-2 gap-2">
            {num("rack_from", "Rak dari")}
            {num("rack_to", "s/d")}
          </div>
          <div className="col-span-2 grid grid-cols-2 gap-2">
            {num("level_from", "Tingkat dari", true)}
            {num("level_to", "s/d", true)}
          </div>
          <div className="col-span-2 grid grid-cols-2 gap-2">
            {num("bin_from", "Bin dari", true)}
            {num("bin_to", "s/d", true)}
          </div>
        </div>
        <Field label="Jenis">
          <Select value={v.type} onChange={(e) => form.set("type", e.target.value)} options={typeOptions(data?.types)} aria-label="Jenis lokasi" />
        </Field>
        <p className="rounded-xl bg-stone-50 p-3 text-xs text-stone-600" aria-live="polite">
          Contoh: <span className="font-mono font-semibold text-ink">{sample(v.rack_from, v.level_from, v.bin_from)}</span> … <span className="font-mono font-semibold text-ink">{sample(v.rack_to, v.level_to, v.bin_to)}</span>
          {count > 1000 ? <span className="mt-1 block font-medium text-red-600">Maksimal 1.000 lokasi sekali buat.</span> : null}
        </p>
      </div>
    </Modal>
  );
}

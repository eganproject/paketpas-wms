"use client";

import { defaultWarehouseId, WarehouseField, type WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { Icons } from "@/components/icons";
import { BackLink, useAdminRedirect, useDocumentPage } from "@/components/adjustments/shared";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Select, Textarea, DateInput } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { todayIso } from "@/lib/format";
import { locationOptions, type LocationOption } from "@/components/locations/types";

interface CreateData {
  code: string;
  categories: string[];
  locations: string[];
  warehouses?: WarehouseOption[];
  /** Modul Lokasi Rak: master lokasi aktif (kosong bila modul tertutup). */
  bin_locations?: LocationOption[];
}

const SCOPES = [
  { value: "all", label: "Seluruh gudang" },
  { value: "category", label: "Satu kategori" },
  { value: "location", label: "Satu lokasi rak" },
];

function OpnameCreateForm({ data }: { data: CreateData }) {
  const go = useAdminRedirect();
  const form = useForm({ date: todayIso(), scope: "all", scope_value: "", note: "", warehouse_id: defaultWarehouseId(data.warehouses) });
  const action = useAdminAction({ followRedirect: false, onSuccess: (r) => go(r.redirect), onError: (e) => form.setErrors(e.errors ?? {}) });

  const submit = () => {
    form.setErrors({});
    action.mutate({
      method: "POST",
      path: "/admin/opnames",
      body: { date: form.values.date, warehouse_id: form.values.warehouse_id || null, scope: form.values.scope, scope_value: form.values.scope === "all" ? null : form.values.scope_value || null, note: form.values.note || null },
    });
  };

  const hasBins = (data.bin_locations?.length ?? 0) > 0;
  const scopes = hasBins ? [...SCOPES, { value: "bin", label: "Satu rak (master lokasi)" }] : SCOPES;
  const options =
    form.values.scope === "bin"
      ? locationOptions(data.bin_locations, form.values.warehouse_id)
      : (form.values.scope === "category" ? data.categories : data.locations).map((v) => ({ value: v, label: v }));
  const valueLabel = form.values.scope === "category" ? "Kategori" : form.values.scope === "bin" ? "Rak" : "Lokasi rak (teks di master barang)";

  return (
    <form
      className="mx-auto max-w-3xl space-y-5"
      noValidate
      onSubmit={(e) => {
        e.preventDefault();
        submit();
      }}
    >
      <Card>
        <CardHeader title="Cakupan Hitung" description="Barang yang akan masuk ke daftar hitung sesi ini." />
        <CardBody className="space-y-4">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label="Tanggal opname" required error={form.error("date")}>
              <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} />
            </Field>
            <WarehouseField warehouses={data.warehouses} value={form.values.warehouse_id} onChange={(v) => form.set("warehouse_id", v)} error={form.error("warehouse_id")} hint="Gudang yang dihitung. Selisih dibandingkan dengan saldo gudang ini." />
            <Field label="Cakupan" error={form.error("scope")}>
              <Select
                value={form.values.scope}
                onChange={(e) => {
                  form.set("scope", e.target.value);
                  form.set("scope_value", "");
                }}
                options={scopes}
              />
            </Field>
          </div>
          {form.values.scope !== "all" ? (
            <Field label={valueLabel} error={form.error("scope_value")} hint={form.values.scope === "bin" ? "Saldo tercatat diambil dari isi rak ini menurut Lokasi Rak." : undefined}>
              <Select
                value={form.values.scope_value}
                onChange={(e) => form.set("scope_value", e.target.value)}
                placeholder={form.values.scope === "category" ? "Pilih kategori…" : "Pilih lokasi…"}
                options={options}
              />
            </Field>
          ) : form.error("scope_value") ? (
            <p role="alert" className="text-xs font-medium text-red-600">
              {form.error("scope_value")}
            </p>
          ) : null}
          <Field label="Catatan (opsional)" error={form.error("note")}>
            <Textarea rows={2} value={form.values.note} placeholder="Misal: opname rutin akhir bulan, tim gudang shift pagi." onChange={(e) => form.set("note", e.target.value)} />
          </Field>
          <p className="flex items-start gap-2 rounded-xl bg-stone-50 px-4 py-3 text-xs leading-relaxed text-stone-500">
            <Icons.info className="mt-px size-4 shrink-0 text-stone-400" aria-hidden="true" />
            <span>
              Saldo tercatat tiap barang ikut dipotret saat sesi dibuka, jadi selisihnya tetap terbaca meski stok berubah di tengah penghitungan. Stok baru bergerak setelah hasilnya disetujui.
            </span>
          </p>
        </CardBody>
      </Card>
      <div className="flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-end">
        <Button asChild variant="ghost">
          <Link href="/opnames">Batal</Link>
        </Button>
        <Button type="submit" loading={action.isPending}>
          <Icons.check /> Buka Sesi &amp; Mulai Hitung
        </Button>
      </div>
    </form>
  );
}

export default function CreateOpnamePage() {
  const { data, error, refetch } = useDocumentPage<CreateData>("/admin/opnames/create");
  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/opnames" label="Stok Opname" />}
        title="Buka Sesi Opname"
        summary={data ? `Nomor sesi ${data.code}, isinya dipotret saat sesi dibuka.` : "Isinya dipotret saat sesi dibuka."}
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <OpnameCreateForm data={data} /> : <PageSkeleton />}
    </div>
  );
}

"use client";

import Link from "next/link";
import { useState, type FormEvent, type ReactNode } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { BundleEditor, recipeRow, recipeStats, type CatalogItem, type RecipeRow } from "@/components/products/bundle-editor";
import { ImagePicker } from "@/components/products/image-picker";
import { generateVariants, variantErrors, variantPayload, variantRow, VariantRowsTable, type VariantRow } from "@/components/products/variant-rows";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Alert } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { toFormData } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";
import type { ValidationErrors } from "@/lib/types";
import { cn } from "@/lib/utils";

const CATEGORY_OPTIONS = ["Pelumas", "Filter", "Pengereman", "Kelistrikan", "Aksesoris", "Ban"];
const UNIT_OPTIONS = ["pcs", "box", "set", "botol", "unit", "liter", "paket"];

export interface EditableProduct {
  id: number;
  sku: string;
  barcode: string | null;
  name: string;
  category: string | null;
  unit: string;
  units_per_carton?: number | null;
  location: string | null;
  stock: number;
  min_stock: number;
  is_active: boolean;
  type: "single" | "bundle";
  option1: string | null;
  option2: string | null;
  cost?: number | string | null;
  image_url: string | null;
  is_bundle: boolean;
  is_variant: boolean;
  group: { id: number; name: string; option1_name: string; option2_name: string | null; has_second_option: boolean } | null;
  bundle_components?: Array<{ component_id: number; quantity: number }>;
}

/** Kartu bagian formulir. */
function FormCard({ title, description, children }: { title: string; description?: ReactNode; children: ReactNode }) {
  return (
    <Card>
      <CardHeader title={title} description={description} />
      <CardBody>{children}</CardBody>
    </Card>
  );
}

function InfoBox({ children }: { children: ReactNode }) {
  return (
    <div className="flex items-start gap-2.5 rounded-xl border border-line bg-stone-50/60 p-4 text-xs text-stone-600">
      <Icons.info className="mt-px size-4 shrink-0 text-stone-300" aria-hidden="true" />
      <span>{children}</span>
    </div>
  );
}

function first(errors: ValidationErrors, key: string): string | undefined {
  return errors[key]?.[0];
}

/**
 * Formulir tambah/ubah barang — padanan partials/form.blade.php beserta editor
 * isi paket (bundle-recipe.js) dan pembuat varian (variant-builder.js).
 */
export function ProductForm({
  product,
  catalog,
  lockedToSingle = false,
  initial = {},
}: {
  product?: EditableProduct;
  catalog: CatalogItem[];
  lockedToSingle?: boolean;
  initial?: { name?: string; sku?: string; hasVariants?: boolean };
}) {
  const { can } = useSession();
  const isEdit = Boolean(product);
  const variantGroup = product?.is_variant ? product.group : null;
  const showCost = can("owner-reports.view");

  const [type, setType] = useState<"single" | "bundle">(product?.type ?? "single");
  const [hasVariants, setHasVariants] = useState(!isEdit && Boolean(initial.hasVariants));
  const [values, setValues] = useState({
    name: product?.name ?? initial.name ?? "",
    sku: product?.sku ?? initial.sku ?? "",
    barcode: product?.barcode ?? "",
    category: product?.category ?? "",
    unit: product?.unit ?? "pcs",
    location: product?.location ?? "",
    min_stock: String(product?.min_stock ?? 0),
    units_per_carton: product?.units_per_carton ? String(product.units_per_carton) : "",
    cost: product?.cost !== null && product?.cost !== undefined ? String(Math.round(Number(product.cost))) : "",
    is_active: product?.is_active ?? true,
    option1: product?.option1 ?? "",
    option2: product?.option2 ?? "",
  });
  const [image, setImage] = useState<{ file: File | null; remove: boolean }>({ file: null, remove: false });
  const [components, setComponents] = useState<RecipeRow[]>(() => (product?.bundle_components?.length ? product.bundle_components.map((c) => recipeRow({ component_id: String(c.component_id), quantity: c.quantity })) : [recipeRow()]));
  const [variants, setVariants] = useState({ option1Name: "Warna", option2Name: "Ukuran", skuPrefix: "", values1: "", values2: "" });
  const [variantRows, setVariantRows] = useState<VariantRow[]>([]);
  const [errors, setErrors] = useState<ValidationErrors>({});

  const isBundle = type === "bundle";
  const isVariant = hasVariants && !isBundle;
  const hasSecond = variants.option2Name.trim() !== "";
  const stats = recipeStats(components, catalog);
  const action = useAdminAction();

  const set = (key: keyof typeof values, value: string | boolean) => {
    setValues((current) => ({ ...current, [key]: value }));
    setErrors((current) => {
      if (!current[key]) return current;
      const next = { ...current };
      delete next[key];
      return next;
    });
  };
  const error = (key: string) => first(errors, key) ?? Object.entries(errors).find(([k]) => k.startsWith(`${key}.`))?.[1][0];

  const submit = (event: FormEvent) => {
    event.preventDefault();
    let path: string;
    let method: "POST" | "PUT" = "POST";
    let body: Record<string, unknown>;

    if (!isEdit && isVariant) {
      // Barang bervarian disimpan sebagai produk induk beserta SKU variannya.
      path = "/admin/products/variants";
      body = {
        has_variants: 1,
        name: values.name,
        category: values.category,
        unit: values.unit,
        option1_name: variants.option1Name,
        option2_name: variants.option2Name,
        is_active: values.is_active,
        remove_image: 0,
        ...(image.file ? { image: image.file } : {}),
        variants: variantPayload(variantRows, hasSecond, showCost),
      };
    } else {
      path = isEdit ? `/admin/products/${product!.id}` : "/admin/products";
      method = isEdit ? "PUT" : "POST";
      body = {
        type: variantGroup || lockedToSingle ? "single" : type,
        ...(variantGroup ? {} : { name: values.name, category: values.category }),
        sku: values.sku,
        ...(isBundle ? {} : { barcode: values.barcode, location: values.location }),
        unit: values.unit,
        min_stock: isBundle ? 0 : values.min_stock,
        ...(isBundle ? {} : { units_per_carton: values.units_per_carton }),
        ...(showCost ? { cost: values.cost } : {}),
        is_active: values.is_active,
        remove_image: image.remove ? 1 : 0,
        ...(image.file ? { image: image.file } : {}),
        ...(variantGroup ? { option1: values.option1, ...(variantGroup.has_second_option ? { option2: values.option2 } : {}) } : {}),
        ...(isBundle ? { components: components.map((row) => ({ component_id: row.component_id, quantity: row.quantity })) } : {}),
      };
    }

    setErrors({});
    action.mutate({ method, path, body: toFormData(body) }, { onError: (e) => setErrors(e.errors) });
  };

  const rowErrors = variantErrors(errors);

  return (
    <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-5 lg:grid-cols-3" aria-label={isEdit ? "Ubah barang" : "Tambah barang"}>
      {Object.keys(errors).length ? (
        <div className="lg:col-span-3">
          <Alert tone="danger" title="Data belum benar">
            Periksa kembali isian yang ditandai merah.
          </Alert>
        </div>
      ) : null}
      <div className="space-y-5 lg:col-span-2">
        {variantGroup ? (
          <FormCard title="Varian" description="Nama dan kategori mengikuti produk induk. Ubah nilai atribut varian di sini.">
            <div className="mb-4 flex items-center gap-3 rounded-xl border border-line bg-stone-50/60 p-3 text-sm">
              <Icons.layers className="size-4 shrink-0 text-stone-400" aria-hidden="true" />
              <span className="min-w-0 flex-1">
                Varian dari{" "}
                <Link href={linkHref(`/admin/products/variants/${variantGroup.id}`)} className="font-medium text-ink underline underline-offset-4">
                  {variantGroup.name}
                </Link>
              </span>
            </div>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <Field label={variantGroup.option1_name} error={error("option1")} required>
                <Input value={values.option1} onChange={(e) => set("option1", e.target.value)} />
              </Field>
              {variantGroup.has_second_option ? (
                <Field label={variantGroup.option2_name ?? "Atribut 2"} error={error("option2")} required>
                  <Input value={values.option2} onChange={(e) => set("option2", e.target.value)} />
                </Field>
              ) : null}
            </div>
            {error("type") ? (
              <p role="alert" className="mt-3 text-xs font-medium text-red-600">
                {error("type")}
              </p>
            ) : null}
          </FormCard>
        ) : (
          <FormCard title="Jenis" description="Paket bundling dijual sebagai satu SKU, tetapi yang ada di rak hanya barang isinya.">
            {lockedToSingle && product ? (
              <InfoBox>
                <span className="font-medium text-ink">{product.sku}</span> tidak bisa dijadikan paket karena sudah punya stok atau riwayat pergerakan. Buat paketnya sebagai barang baru, lalu
                nonaktifkan yang lama.
              </InfoBox>
            ) : (
              <div role="radiogroup" aria-label="Jenis barang" className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                {(
                  [
                    { value: "single", icon: Icons.package, label: "Barang", desc: "Punya wujud di rak dan punya stok sendiri." },
                    { value: "bundle", icon: Icons.layers, label: "Paket Bundling", desc: "Tidak punya stok — dihitung dari isinya." },
                  ] as const
                ).map((option) => {
                  const active = type === option.value;
                  const Icon = option.icon;
                  return (
                    <label
                      key={option.value}
                      className={cn(
                        "relative flex cursor-pointer items-start gap-3 rounded-lg border p-3.5 transition focus-within:ring-2 focus-within:ring-brand-500",
                        active ? "border-ink bg-white ring-1 ring-ink" : "border-line hover:border-stone-300 hover:bg-stone-50",
                      )}
                    >
                      <input type="radio" name="type" value={option.value} checked={active} onChange={() => setType(option.value)} className="sr-only" />
                      <span className={cn("mt-0.5 inline-flex size-9 shrink-0 items-center justify-center rounded-lg", active ? "bg-ink text-white" : "bg-stone-100 text-stone-700")}>
                        <Icon className="size-4" aria-hidden="true" />
                      </span>
                      <span className="min-w-0">
                        <span className="block text-sm font-semibold">{option.label}</span>
                        <span className="block text-xs text-stone-500">{option.desc}</span>
                      </span>
                    </label>
                  );
                })}
              </div>
            )}
            {error("type") ? (
              <p role="alert" className="mt-3 text-xs font-medium text-red-600">
                {error("type")}
              </p>
            ) : null}
          </FormCard>
        )}

        <FormCard title="Identitas Barang" description="SKU dan barcode dipakai saat proses scan QC Kemas.">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            {variantGroup ? (
              <Field label="Nama Barang" className="sm:col-span-2" hint="Dibentuk otomatis dari nama produk induk dan atribut varian.">
                <Input value={product?.name ?? ""} disabled />
              </Field>
            ) : (
              <Field label={isVariant ? "Nama Produk" : "Nama Barang"} error={error("name")} required className="sm:col-span-2">
                <Input value={values.name} onChange={(e) => set("name", e.target.value)} placeholder="Contoh: Filter Oli Standar" autoFocus={!isEdit} />
              </Field>
            )}
            {!isVariant ? (
              <Field
                label="SKU"
                error={error("sku")}
                required
                hint={isBundle ? "Isi persis seperti SKU paket di marketplace — inilah yang dicocokkan saat pesanan toko masuk." : "Kode internal, otomatis dibuat huruf besar. Samakan dengan SKU di Shopee/TikTok Shop agar pesanan bisa dicocokkan otomatis."}
              >
                <Input value={values.sku} onChange={(e) => set("sku", e.target.value)} className="font-mono uppercase" placeholder="FLT-OLI-STD" autoCapitalize="characters" />
              </Field>
            ) : null}
            {!isBundle && !isVariant ? (
              <Field label="Barcode" error={error("barcode")} hint="Kode batang pada kemasan yang dibaca scanner saat verifikasi; bisa discan sebagai pengganti SKU di QC Kemas.">
                <Input value={values.barcode} onChange={(e) => set("barcode", e.target.value)} className="font-mono" placeholder="8991234500035" />
              </Field>
            ) : null}
          </div>
        </FormCard>

        {isBundle ? <BundleEditor rows={components} catalog={catalog} onChange={setComponents} errors={error} /> : null}

        {!isEdit && !isBundle ? (
          <FormCard title="Varian" description="Untuk produk yang dijual dalam beberapa pilihan, mis. warna dan ukuran. Setiap varian menjadi SKU sendiri dengan stoknya sendiri.">
            <Checkbox
              checked={hasVariants}
              onChange={(e) => setHasVariants(e.target.checked)}
              label="Produk ini punya varian"
              description="SKU, barcode, lokasi, dan stok minimum lalu diisi per varian di tabel bawah."
            />
            {isVariant ? (
              <div className="mt-5 space-y-5 border-t border-line pt-5">
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                  <Field label="Nama Atribut Pertama" error={error("option1_name")} required hint="Jenis pembeda varian, mis. Warna, Model, atau Motif.">
                    <Input value={variants.option1Name} onChange={(e) => setVariants((v) => ({ ...v, option1Name: e.target.value }))} />
                  </Field>
                  <Field label="Nama Atribut Kedua" error={error("option2_name")} hint="Opsional, mis. Ukuran. Kosongkan bila varian hanya dibedakan satu atribut.">
                    <Input value={variants.option2Name} onChange={(e) => setVariants((v) => ({ ...v, option2Name: e.target.value }))} />
                  </Field>
                </div>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-4 sm:items-end">
                  <Field label="Awalan SKU" hint="Mis. KAOS → KAOS-MERAH-L">
                    <Input value={variants.skuPrefix} onChange={(e) => setVariants((v) => ({ ...v, skuPrefix: e.target.value }))} className="font-mono uppercase" placeholder="KAOS" />
                  </Field>
                  <Field label={`${variants.option1Name || "Atribut 1"} (pisah koma)`}>
                    <Input value={variants.values1} onChange={(e) => setVariants((v) => ({ ...v, values1: e.target.value }))} placeholder="Merah, Biru, Hitam" />
                  </Field>
                  {hasSecond ? (
                    <Field label={`${variants.option2Name || "Atribut 2"} (pisah koma)`}>
                      <Input value={variants.values2} onChange={(e) => setVariants((v) => ({ ...v, values2: e.target.value }))} placeholder="S, M, L, XL" />
                    </Field>
                  ) : null}
                  <div className="sm:pb-[1.375rem]">
                    <Button
                      type="button"
                      variant="secondary"
                      onClick={() => {
                        const next = generateVariants(variantRows, variants.values1, variants.values2, hasSecond, variants.skuPrefix);
                        if (next) setVariantRows(next);
                      }}
                    >
                      <Icons.refresh /> Buat Kombinasi
                    </Button>
                  </div>
                </div>
                {error("variants") && !rowErrors.length ? (
                  <p role="alert" className="text-xs font-medium text-red-600">
                    {first(errors, "variants")}
                  </p>
                ) : null}
                <VariantRowsTable rows={variantRows} onChange={setVariantRows} option1Label={variants.option1Name} option2Label={hasSecond ? variants.option2Name : null} showCost={showCost} />
                {rowErrors.length ? (
                  <ul className="space-y-1 text-xs text-red-600" role="alert">
                    {rowErrors.map((message) => (
                      <li key={message}>{message}</li>
                    ))}
                  </ul>
                ) : null}
                <Button type="button" variant="ghost" size="sm" onClick={() => setVariantRows((rows) => [...rows, variantRow()])}>
                  <Icons.plus /> Tambah baris
                </Button>
              </div>
            ) : null}
          </FormCard>
        ) : null}

        <FormCard title="Klasifikasi & Penyimpanan">
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <Field label="Kategori" error={error("category")} hint="Pengelompokan untuk pencarian dan laporan.">
              <Input value={variantGroup ? product?.category ?? "" : values.category} onChange={(e) => set("category", e.target.value)} placeholder="Filter" list="product-category-options" disabled={Boolean(variantGroup)} />
            </Field>
            <Field label="Satuan" error={error("unit")} required hint="Mis. pcs, set, atau box.">
              <Input value={values.unit} onChange={(e) => set("unit", e.target.value)} placeholder="pcs" list="product-unit-options" />
            </Field>
            {!isBundle && !isVariant ? (
              <Field label="Lokasi Rak" error={error("location")} hint="Posisi di gudang, mis. A-01-03. Ditampilkan saat packing.">
                <Input value={values.location} onChange={(e) => set("location", e.target.value)} className="font-mono" placeholder="A-01-01" />
              </Field>
            ) : null}
          </div>
          <datalist id="product-category-options">
            {CATEGORY_OPTIONS.map((option) => (
              <option key={option} value={option} />
            ))}
          </datalist>
          <datalist id="product-unit-options">
            {UNIT_OPTIONS.map((option) => (
              <option key={option} value={option} />
            ))}
          </datalist>
        </FormCard>
      </div>

      <div className="space-y-5">
        <FormCard
          title="Gambar Barang"
          description="Membantu packer mengenali barang. JPG, PNG, atau WEBP, maks. 4 MB. Untuk barang bervarian, ini gambar utama yang dipakai varian tanpa gambar sendiri."
        >
          <ImagePicker savedUrl={product?.image_url} file={image.file} remove={image.remove} onChange={setImage} error={error("image")} label="Gambar barang" />
        </FormCard>

        <FormCard title="Pengaturan Stok">
          <div className="space-y-4">
            {!isBundle && !isVariant ? (
              <Field label="Stok Minimum" error={error("min_stock")} required hint="Sistem menandai barang sebagai menipis bila stok mencapai angka ini (muncul di peringatan dan Kebutuhan Restock).">
                <Input type="number" min={0} inputMode="numeric" value={values.min_stock} onChange={(e) => set("min_stock", e.target.value)} />
              </Field>
            ) : null}
            {!isBundle && !isVariant ? (
              <Field
                label="Isi per Koli"
                error={error("units_per_carton")}
                hint={`Jumlah ${values.unit || "pcs"} dalam satu koli/kardus dari pemasok. Diisi bila barang ini diterima per koli: penerimaan bisa diisi dalam koli, setiap koli dapat label QR sendiri, dan stok tetap dihitung per ${values.unit || "pcs"}. Kosongkan bila tidak.`}
              >
                <Input type="number" min={1} inputMode="numeric" placeholder="mis. 24" value={values.units_per_carton} onChange={(e) => set("units_per_carton", e.target.value)} />
              </Field>
            ) : null}
            {showCost && (!isVariant || isEdit) ? (
              <Field
                label="HPP (Harga Pokok)"
                error={error("cost")}
                hint="Rupiah per satuan; dipakai Ringkasan Bisnis untuk nilai stok dan laba kotor. Boleh dikosongkan; paket tanpa HPP dihitung dari HPP isinya."
              >
                <Input type="number" min={0} step={1} inputMode="numeric" placeholder="mis. 45000" value={values.cost} onChange={(e) => set("cost", e.target.value)} />
              </Field>
            ) : null}
            {isBundle ? (
              <div className="rounded-xl border border-line bg-stone-50/60 p-4">
                <p className="text-xs text-stone-400">Bisa dirakit sekarang</p>
                <p className="mt-1 text-2xl font-semibold text-ink tabular">
                  {stats.availability} <span className="text-sm font-normal text-stone-400">paket</span>
                </p>
                <p className="mt-2 flex items-start gap-1.5 text-[11px] text-stone-500">
                  <Icons.info className="mt-px size-3.5 shrink-0 text-stone-300" aria-hidden="true" />
                  Dihitung dari stok komponen, tidak pernah disimpan. Angkanya ikut berubah setiap kali komponennya bergerak.
                </p>
              </div>
            ) : null}
            {isEdit && !isBundle && product ? (
              <div className="rounded-xl border border-line bg-stone-50/60 p-4">
                <p className="text-xs text-stone-400">Stok saat ini</p>
                <p className="mt-1 text-2xl font-semibold text-ink tabular">
                  {formatNumber(product.stock)} <span className="text-sm font-normal text-stone-400">{product.unit}</span>
                </p>
                <p className="mt-2 flex items-start gap-1.5 text-[11px] text-stone-500">
                  <Icons.info className="mt-px size-3.5 shrink-0 text-stone-300" aria-hidden="true" />
                  Stok hanya berubah lewat dokumen stok seperti penerimaan barang, pesanan marketplace, dan penjualan manual.
                </p>
              </div>
            ) : null}
            <div className="rounded-xl border border-line bg-stone-50/60 p-4">
              <Checkbox checked={values.is_active} onChange={(e) => set("is_active", e.target.checked)} label="Barang aktif" description="Barang nonaktif tidak muncul di dokumen baru." />
              {error("is_active") ? <p className="mt-2 text-xs font-medium text-red-600">{error("is_active")}</p> : null}
            </div>
          </div>
        </FormCard>

        <div className="flex flex-col gap-2 sm:flex-row">
          <Button type="submit" variant="primary" className="flex-1" loading={action.isPending}>
            <Icons.check /> {isEdit ? "Simpan Perubahan" : "Simpan Barang"}
          </Button>
          <Button asChild variant="secondary" className="flex-1">
            <Link href="/products">Batal</Link>
          </Button>
        </div>
      </div>
    </form>
  );
}

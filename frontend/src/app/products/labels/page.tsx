"use client";

import { useMemo, useState } from "react";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/products/back-link";
import { LabelPicker, type LabelChoice, type LabelItem } from "@/components/products/label-picker";
import { useSession } from "@/components/session";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Checkbox, Input } from "@/components/ui/input";
import { Select } from "@/components/ui/select";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

interface Layout {
  key: string;
  label: string;
  hint: string;
  sheet: boolean;
  cols: number;
  per_page: number;
  gap_x: number;
  stacked: boolean;
}

interface CatalogProduct {
  id: number;
  sku: string;
  name: string;
  is_variant?: boolean;
  variant_label?: string | null;
  group?: { id: number; name: string } | null;
}

interface LabelsData {
  items: Array<LabelItem & { copies: number }>;
  catalog: CatalogProduct[];
  groups: Array<{ id: number; name: string; variants: LabelItem[] }>;
  layouts: Record<string, Layout>;
  defaultLayout: string;
  maxLabels: number;
  maxCopies: number;
}

type Row = LabelItem & { copies: number | "" };

const PDF_URL = "/admin/products/labels/pdf";
const LAYOUT_KEY = "qr-label-layout";
const GAP_KEY = "qr-label-gap";

const CODE_KEY = "qr-label-code";

const CODES = [
  { value: "qr", title: "QR code", hint: "Kecil dan tahan kusut. Untuk kamera HP & scanner 2D." },
  { value: "barcode", title: "Barcode garis", hint: "Code 128. Untuk scanner laser/CCD yang tidak bisa membaca QR." },
] as const;

const CONTENTS = [
  { value: "sku", title: "SKU" },
  { value: "barcode", title: "Barcode pabrik", hint: "EAN/UPC dari data barang; barang tanpa barcode tetap memakai SKU." },
] as const;

const POSITIONS = [
  { value: "below", title: "Di bawah QR", hint: "QR di atas, tulisan rata tengah" },
  { value: "right", title: "Di kanan QR", hint: "QR di kiri, tulisan di sampingnya" },
] as const;

function readStorage(key: string): string | null {
  try {
    return typeof window === "undefined" ? null : window.localStorage.getItem(key);
  } catch {
    return null; // penyimpanan browser tidak tersedia
  }
}

function writeStorage(key: string, value: string) {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    /* abaikan */
  }
}

/** Celah antar kolom hanya berlaku untuk rol thermal berkolom (sama dengan Blade). */
function gapDefaultOf(layout: Layout | undefined): number | null {
  if (!layout || layout.sheet || layout.cols < 2) return null;
  return layout.gap_x;
}

const toInt = (value: unknown) => parseInt(String(value), 10) || 0;

export default function ProductLabelsPage() {
  const { searchParams } = useQueryState();
  // ids[] dikirim apa adanya (useQueryState menyimpan kuncinya dengan "[]").
  const query = useMemo(() => {
    const out: Record<string, string | string[]> = {};
    searchParams.forEach((value, key) => {
      if (["id", "buka", "panel"].includes(key)) return;
      if (key.endsWith("[]")) {
        const k = key.slice(0, -2);
        out[k] = [...((out[k] as string[]) ?? []), value];
      } else out[key] = value;
    });
    return out;
  }, [searchParams]);
  const { data, error, refetch } = useAdminPage<LabelsData>("/admin/products/labels", query);

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/products">Barang</BackLink>}
        title="Cetak Label QR & Barcode"
        summary="Label berisi QR code atau barcode garis (Code 128) dari SKU barang dan tiap variannya. Bisa langsung discan di semua layar scan aplikasi."
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : !data ? <PageSkeleton /> : <LabelsForm key={JSON.stringify(query)} data={data} />}
    </div>
  );
}

function LabelsForm({ data }: { data: LabelsData }) {
  const { session } = useSession();
  const layouts = data.layouts;
  const [items, setItems] = useState<Row[]>(() => data.items.map((item) => ({ ...item })));
  const [bulkCopies, setBulkCopies] = useState<number | "">(1);
  const [layout, setLayout] = useState(() => {
    const saved = readStorage(LAYOUT_KEY);
    return saved && saved in layouts ? saved : data.defaultLayout in layouts ? data.defaultLayout : Object.keys(layouts)[0];
  });
  const current = layouts[layout];
  const gapDefault = gapDefaultOf(current);
  const [gap, setGap] = useState<string>(() => {
    const saved = readStorage(GAP_KEY);
    return saved !== null && saved !== "" ? saved : gapDefault === null ? "" : String(gapDefault);
  });
  const [position, setPosition] = useState<"below" | "right">(current?.stacked ? "below" : "right");
  const [positionTouched, setPositionTouched] = useState(false);
  const [showName, setShowName] = useState(true);
  const [code, setCode] = useState<"qr" | "barcode">(() => (readStorage(CODE_KEY) === "barcode" ? "barcode" : "qr"));
  const [content, setContent] = useState<"sku" | "barcode">("sku");
  const [skip, setSkip] = useState<number | "">(0);
  const [itemsError, setItemsError] = useState<string | null>(null);

  const choices = useMemo<LabelChoice[]>(
    () => [
      ...data.groups.map((group) => ({ key: `group-${group.id}`, section: "group" as const, title: group.name, items: group.variants })),
      ...data.catalog.map((product) => ({
        key: String(product.id),
        section: "item" as const,
        title: product.name,
        sku: product.sku,
        items: [
          {
            id: product.id,
            sku: product.sku,
            name: product.is_variant ? (product.group?.name ?? product.name) : product.name,
            variant: product.variant_label ?? "",
          },
        ],
      })),
    ],
    [data.groups, data.catalog],
  );

  const perPage = current?.per_page ?? 1;
  const sheet = Boolean(current?.sheet);
  const total = items.reduce((sum, item) => sum + Math.max(0, toInt(item.copies)), 0);
  const skipped = sheet ? Math.min(toInt(skip), perPage - 1) : 0;
  const pages = total > 0 ? Math.ceil((total + skipped) / perPage) : 0;
  const tooMany = total > data.maxLabels;
  const zebraWidth = perPage * 33 + (perPage - 1) * (parseFloat(gap) || 0);

  const add = (picked: LabelItem[]) => {
    setItemsError(null);
    setItems((list) => {
      const next = [...list];
      for (const item of picked) {
        if (next.some((row) => row.id === item.id)) continue;
        next.push({ ...item, copies: Math.max(1, toInt(bulkCopies) || 1) });
      }
      return next;
    });
  };

  const changeLayout = (value: string) => {
    setLayout(value);
    writeStorage(LAYOUT_KEY, value);
    const next = layouts[value];
    if (!positionTouched) setPosition(next?.stacked ? "below" : "right");
    const nextGap = gapDefaultOf(next);
    if (gap === "" && nextGap !== null) changeGap(String(nextGap));
  };

  const changeGap = (value: string) => {
    setGap(value);
    writeStorage(GAP_KEY, value);
  };

  const applyCopies = () => {
    const copies = Math.min(data.maxCopies, Math.max(1, toInt(bulkCopies) || 1));
    setItems((list) => list.map((item) => ({ ...item, copies })));
  };

  return (
    <form
      method="POST"
      action={PDF_URL}
      target="_blank"
      className="grid grid-cols-1 gap-5 lg:grid-cols-3"
      onSubmit={(event) => {
        if (items.length === 0) {
          event.preventDefault();
          setItemsError("Pilih minimal satu barang untuk dicetak.");
        } else if (tooMany) {
          event.preventDefault();
        }
      }}
    >
      <input type="hidden" name="_token" value={session?.csrf_token ?? ""} />
      <div className="space-y-5 lg:col-span-2">
        <Card>
          <CardHeader title="Barang yang dicetak" description="Satu label per salinan. Untuk produk bervarian, pilih produknya untuk menambah semua variannya sekaligus." />
          <CardBody className="space-y-4">
            <div>
              <LabelPicker choices={choices} onPick={add} placeholder="Cari SKU atau nama barang / produk bervarian..." />
              {itemsError ? (
                <p role="alert" className="mt-1.5 text-sm font-medium text-red-600">
                  {itemsError}
                </p>
              ) : null}
            </div>

            {items.length === 0 ? (
              <div className="rounded-xl border border-dashed border-stone-200 px-6 py-10 text-center">
                <span className="inline-flex size-10 items-center justify-center rounded-lg bg-stone-100 text-stone-600">
                  <Icons.qr className="size-5" aria-hidden="true" />
                </span>
                <p className="mt-3 text-sm font-semibold text-ink">Belum ada barang</p>
                <p className="mt-1 text-sm text-stone-500">Cari barang di atas, atau centang beberapa barang di daftar Barang lalu tekan Cetak QR.</p>
              </div>
            ) : (
              <div className="overflow-hidden rounded-xl border border-line">
                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-stone-50/60 px-3 py-2">
                  <p className="text-xs text-stone-500">{formatNumber(items.length)} barang</p>
                  <div className="flex flex-wrap items-center gap-2">
                    <label className="flex items-center gap-2 rounded-lg bg-white px-2.5 py-1 ring-1 ring-inset ring-stone-200">
                      <span className="whitespace-nowrap text-xs text-stone-500">Label per barang</span>
                      <input
                        type="number"
                        min={1}
                        max={data.maxCopies}
                        inputMode="numeric"
                        value={bulkCopies}
                        onChange={(e) => setBulkCopies(e.target.value === "" ? "" : toInt(e.target.value))}
                        className="w-14 border-0 bg-transparent p-0 text-center text-sm font-semibold focus:outline-none"
                      />
                    </label>
                    <Button type="button" variant="secondary" size="sm" onClick={applyCopies}>
                      Terapkan ke semua
                    </Button>
                    <Button type="button" variant="ghost" size="sm" onClick={() => setItems([])}>
                      Kosongkan
                    </Button>
                  </div>
                </div>
                <ul className="max-h-[60vh] divide-y divide-line overflow-y-auto">
                  {items.map((item, index) => (
                    <li key={item.id} className="flex items-center gap-3 px-3 py-2.5">
                      <input type="hidden" name={`items[${index}][id]`} value={item.id} />
                      <div className="min-w-0 flex-1">
                        <p className="truncate font-mono text-xs font-semibold text-ink">{item.sku}</p>
                        <p className="truncate text-sm text-stone-600">
                          {item.name}
                          {item.variant ? <span className="font-medium text-ink"> — {item.variant}</span> : null}
                        </p>
                      </div>
                      <label className="flex shrink-0 items-center gap-1.5">
                        <Input
                          aria-label={`Jumlah label ${item.sku}`}
                          type="number"
                          min={1}
                          max={data.maxCopies}
                          required
                          inputMode="numeric"
                          name={`items[${index}][copies]`}
                          value={item.copies}
                          onChange={(e) => {
                            const copies = e.target.value === "" ? "" : toInt(e.target.value);
                            setItems((list) => list.map((row) => (row.id === item.id ? { ...row, copies } : row)));
                          }}
                          className="w-20 text-center"
                        />
                        <span className="text-xs text-stone-400">label</span>
                      </label>
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label={`Hapus ${item.sku} dari daftar`}
                        title="Hapus dari daftar"
                        onClick={() => setItems((list) => list.filter((row) => row.id !== item.id))}
                      >
                        <Icons.close />
                      </Button>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </CardBody>
        </Card>
      </div>

      <div className="space-y-5">
        <Card>
          <CardHeader title="Jenis & ukuran label" />
          <CardBody>
            <fieldset className="mb-4 border-b border-line pb-4">
              <legend className="text-sm text-ink">Jenis kode</legend>
              <div className="mt-2 grid grid-cols-2 gap-2">
                {CODES.map((option) => (
                  <label
                    key={option.value}
                    className={cn(
                      "flex cursor-pointer flex-col gap-1 rounded-lg border p-3 transition focus-within:ring-2 focus-within:ring-brand-500",
                      code === option.value ? "border-ink bg-stone-50/60" : "border-line hover:border-stone-300",
                    )}
                  >
                    <input
                      type="radio"
                      name="code"
                      value={option.value}
                      checked={code === option.value}
                      onChange={() => {
                        setCode(option.value);
                        writeStorage(CODE_KEY, option.value);
                      }}
                      className="sr-only"
                    />
                    <span className="flex items-center gap-1.5 text-sm font-medium text-ink">
                      {option.value === "qr" ? <Icons.qr /> : <Icons.barcode />} {option.title}
                    </span>
                    <span className="text-[11px] leading-tight text-stone-500">{option.hint}</span>
                  </label>
                ))}
              </div>
              <label className="mt-3 block">
                <span className="text-sm text-ink">Isi kode</span>
                <input type="hidden" name="content" value={content} />
                <Select
                  className="mt-1.5"
                  value={content}
                  onChange={(e) => setContent(e.target.value === "barcode" ? "barcode" : "sku")}
                  options={CONTENTS.map((option) => ({ value: option.value, label: option.title }))}
                />
                {content === "barcode" ? <span className="mt-1 block text-xs text-stone-500">{CONTENTS[1].hint}</span> : null}
              </label>
              {code === "barcode" && perPage > 1 && !sheet ? (
                <p className="mt-2 text-xs text-amber-700">Label 33 × 15 mm sempit untuk barcode garis. SKU lebih dari ±10 karakter lebih aman dicetak sebagai QR.</p>
              ) : null}
            </fieldset>
            <fieldset className="space-y-2">
              <legend className="sr-only">Ukuran label</legend>
              {Object.entries(layouts).map(([key, item]) => (
                <label
                  key={key}
                  className={cn(
                    "flex cursor-pointer items-start gap-3 rounded-lg border p-3 transition focus-within:ring-2 focus-within:ring-brand-500",
                    layout === key ? "border-ink bg-stone-50/60" : "border-line hover:border-stone-300",
                  )}
                >
                  <input type="radio" name="layout" value={key} checked={layout === key} onChange={() => changeLayout(key)} className="mt-0.5 size-4 accent-stone-900" />
                  <span className="min-w-0">
                    <span className="block text-sm font-medium text-ink">{item.label}</span>
                    <span className="mt-0.5 block text-xs text-stone-500">{item.hint}</span>
                  </span>
                </label>
              ))}
            </fieldset>

            <fieldset className={cn("mt-4 border-t border-line pt-4", code === "barcode" && "hidden")}>
              <legend className="text-sm text-ink">Posisi tulisan SKU &amp; nama</legend>
              <div className="mt-2 grid grid-cols-2 gap-2">
                {POSITIONS.map((option) => (
                  <label
                    key={option.value}
                    className={cn(
                      "flex cursor-pointer flex-col items-center gap-2 rounded-lg border p-3 text-center transition focus-within:ring-2 focus-within:ring-brand-500",
                      position === option.value ? "border-ink bg-stone-50/60" : "border-line hover:border-stone-300",
                    )}
                  >
                    <input
                      type="radio"
                      name="text_position"
                      value={option.value}
                      checked={position === option.value}
                      onChange={() => {
                        setPosition(option.value);
                        setPositionTouched(true);
                      }}
                      className="sr-only"
                    />
                    {option.value === "below" ? (
                      <span aria-hidden="true" className="flex h-10 w-14 flex-col items-center justify-center gap-1 rounded border border-stone-200 bg-white">
                        <span className="size-4 bg-ink" />
                        <span className="h-0.5 w-8 rounded bg-stone-400" />
                      </span>
                    ) : (
                      <span aria-hidden="true" className="flex h-10 w-14 items-center justify-center gap-1 rounded border border-stone-200 bg-white">
                        <span className="size-5 bg-ink" />
                        <span className="flex flex-col gap-1">
                          <span className="h-0.5 w-5 rounded bg-stone-400" />
                          <span className="h-0.5 w-4 rounded bg-stone-300" />
                        </span>
                      </span>
                    )}
                    <span className="text-sm font-medium text-ink">{option.title}</span>
                    <span className="text-[11px] leading-tight text-stone-500">{option.hint}</span>
                  </label>
                ))}
              </div>
            </fieldset>

            <div className="mt-4 space-y-3 border-t border-line pt-4">
              <input type="hidden" name="show_name" value={showName ? "1" : "0"} />
              <Checkbox
                checked={showName}
                onChange={(e) => setShowName(e.target.checked)}
                label="Tampilkan nama barang & varian"
                description="Matikan untuk label kecil yang hanya berisi kode dan SKU."
              />
              {gapDefault !== null ? (
                <label className="block">
                  <span className="text-sm text-ink">Jarak antar kolom (mm)</span>
                  <span className="block text-xs text-stone-500">
                    Celah kosong di antara dua label dalam satu baris rol. Ukur dengan penggaris bila hasil cetak bergeser ke samping.
                  </span>
                  <Input type="number" name="gap" min={0} max={10} step={0.5} inputMode="decimal" value={gap} onChange={(e) => changeGap(e.target.value)} className="mt-1.5 w-24" />
                </label>
              ) : null}
              <label className={cn("block", !sheet && "hidden")}>
                <span className="text-sm text-ink">Lewati label pertama</span>
                <span className="block text-xs text-stone-500">Untuk memakai lembar stiker A4 yang sebagian sudah terpakai.</span>
                <Input
                  type="number"
                  name="skip"
                  min={0}
                  max={99}
                  inputMode="numeric"
                  value={skip}
                  onChange={(e) => setSkip(e.target.value === "" ? "" : toInt(e.target.value))}
                  className="mt-1.5 w-24"
                />
              </label>
            </div>
          </CardBody>
        </Card>

        <Card className="p-4 sm:p-5">
          <div className="flex items-end justify-between gap-3">
            <div>
              <p className="text-xs text-stone-500">Total label</p>
              <p className="text-2xl font-semibold text-ink" aria-live="polite">
                {formatNumber(total)}
              </p>
            </div>
            {total > 0 ? (
              <p className="text-right text-xs text-stone-500">
                {formatNumber(pages)} {sheet ? "lembar A4" : perPage > 1 ? "baris label di printer" : "label di printer"}
              </p>
            ) : null}
          </div>
          {tooMany ? (
            <p role="alert" className="mt-2 text-xs text-red-600">
              Maksimal {formatNumber(data.maxLabels)} label sekali cetak. Kurangi jumlahnya atau bagi menjadi beberapa kali cetak.
            </p>
          ) : null}
          <Button type="submit" variant="primary" className="mt-4 w-full" disabled={items.length === 0 || tooMany}>
            <Icons.printer /> Buat PDF Label
          </Button>
          <p className="mt-2 text-center text-xs text-stone-400">PDF terbuka di tab baru, siap dicetak. Saat mencetak, pilih skala 100% / ukuran asli.</p>
          {gapDefault !== null ? (
            <div className="mt-3 rounded-lg bg-stone-50 p-3 text-xs leading-relaxed text-stone-600">
              <p className="font-medium text-ink">
                Zebra ZD230, rol 33 × 15 mm {perPage} line
              </p>
              <p className="mt-1">
                Di driver ZDesigner (Printing Preferences → Page Setup) atur Width <b>{zebraWidth.toLocaleString("id-ID")}</b> mm × Height 15 mm, kertas <i>Labels with gaps</i>, Darkness ±20. Lalu cetak PDF dengan skala 100% / Actual size.
              </p>
            </div>
          ) : null}
        </Card>
      </div>
    </form>
  );
}

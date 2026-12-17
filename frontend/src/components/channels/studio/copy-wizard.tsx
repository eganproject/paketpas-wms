"use client";

import { useMemo, useRef, useState } from "react";
import { keepPreviousData, useQuery } from "@tanstack/react-query";
import { MarketplaceMark, rupiah } from "@/components/channels/shared";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Modal } from "@/components/ui/dialog";
import { Alert, EmptyState } from "@/components/ui/feedback";
import { SearchInput } from "@/components/ui/filters";
import { Checkbox, Input, Select, Textarea } from "@/components/ui/input";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { ApiError, getView, send } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";
import { CategoryMapModal } from "./category-map-modal";
import type { Overrides, PrepareResult, PreviewCategory, PreviewRow, StudioAccount, StudioOptions, StudioSource } from "./types";

const PAKETPAS = "paketpas";

const DEFAULT_OPTIONS: StudioOptions = { price_adjust: "0", price_round: "0", stock_mode: "paketpas", listed: true, save_master: true };

function priceRange(min: unknown, max: unknown): string {
  if (min === null || min === undefined) return "Harga belum ada";
  return Number(min) === Number(max) || max === null || max === undefined ? rupiah(min) : `${rupiah(min)} – ${rupiah(max)}`;
}

function Thumb({ url, className }: { url?: string | null; className?: string }) {
  return url ? (
    <img src={url} alt="" className={cn("size-10 shrink-0 rounded-md border border-line object-cover", className)} loading="lazy" />
  ) : (
    <span className={cn("flex size-10 shrink-0 items-center justify-center rounded-md border border-dashed border-line text-stone-300", className)}>
      <Icons.image className="size-4" />
    </span>
  );
}

function sleep(ms: number) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

/**
 * Langkah salin: pilih sumber (master Paketpas atau toko) dan toko tujuan,
 * centang produk, periksa (pratinjau per toko: kategori, atribut, harga,
 * stok, foto), lalu kirim ke antrean.
 */
export function CopyWizard({ accounts, maxItems, prepareChunk }: { accounts: StudioAccount[]; maxItems: number; prepareChunk: number }) {
  const [source, setSource] = useState<string>(PAKETPAS);
  const [targets, setTargets] = useState<number[]>([]);
  const [options, setOptions] = useState<StudioOptions>(DEFAULT_OPTIONS);
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<Map<string, string>>(new Map());
  const [overrides, setOverrides] = useState<Record<string, Overrides>>({});
  const [preview, setPreview] = useState<PrepareResult | null>(null);
  const [progress, setProgress] = useState<{ done: number; total: number } | null>(null);
  const [prepareError, setPrepareError] = useState<string | null>(null);
  const [mapping, setMapping] = useState<PreviewCategory | null>(null);
  const [editing, setEditing] = useState<PreviewRow | null>(null);
  const run = useRef(0);
  const overridesRef = useRef<Record<string, Overrides>>({});
  const applyOverrides = (next: Record<string, Overrides>) => {
    overridesRef.current = next;
    setOverrides(next);
  };
  const submit = useAdminAction();

  const fromPaketpas = source === PAKETPAS;
  const sourceAccounts = accounts.filter((a) => a.supported);
  const targetAccounts = accounts.filter((a) => a.supported && String(a.id) !== source);
  const accountName = (id: number | null) => accounts.find((a) => a.id === id)?.name ?? "-";

  const sources = useQuery({
    queryKey: ["studio-sources", source, search, page],
    queryFn: () => getView<{ sources: Paginated<StudioSource> }>("/admin/channels/studio/sources", { source, search, page }),
    placeholderData: keepPreviousData,
  });
  const rows = sources.data?.data.sources.data ?? [];

  function resetPreview() {
    run.current++;
    setPreview(null);
    setProgress(null);
    setPrepareError(null);
  }

  function changeSource(value: string) {
    setSource(value);
    setSelected(new Map());
    applyOverrides({});
    setTargets((cur) => cur.filter((id) => String(id) !== value));
    setOptions((cur) => ({ ...cur, stock_mode: value === PAKETPAS ? "paketpas" : cur.stock_mode === "source" ? "source" : "paketpas" }));
    setPage(1);
    resetPreview();
  }

  function toggle(ref: string, label: string) {
    setSelected((cur) => {
      const next = new Map(cur);
      if (next.has(ref)) next.delete(ref);
      else if (next.size < maxItems) next.set(ref, label);
      return next;
    });
    resetPreview();
  }

  const allOnPage = rows.length > 0 && rows.every((r) => selected.has(r.ref));
  function togglePage() {
    setSelected((cur) => {
      const next = new Map(cur);
      rows.forEach((r) => {
        if (allOnPage) next.delete(r.ref);
        else if (next.size < maxItems) next.set(r.ref, r.title ?? r.ref);
      });
      return next;
    });
    resetPreview();
  }

  const body = (refs: string[]) => ({
    source,
    targets,
    refs,
    options: { ...options, price_adjust: Number(options.price_adjust || 0), price_round: Number(options.price_round) },
    overrides: Object.fromEntries(refs.filter((r) => overridesRef.current[r]).map((r) => [r, overridesRef.current[r]])),
  });

  async function prepareRefs(refs: string[], token: number): Promise<PrepareResult | null> {
    let pending = refs;
    const out: PrepareResult = { rows: [], categories: [], waiting: [] };
    for (let attempt = 0; pending.length && attempt < 6; attempt++) {
      if (attempt > 0) await sleep(3000);
      if (run.current !== token) return null;
      const result = (await send("POST", "/admin/channels/studio/prepare", body(pending))) as { data?: PrepareResult };
      const data = result.data ?? { rows: [], categories: [], waiting: [] };
      out.rows.push(...data.rows);
      out.categories.push(...data.categories);
      pending = data.waiting;
    }
    out.waiting = pending;
    return out;
  }

  async function prepare(only?: string[]) {
    const all = [...selected.keys()];
    const refs = only ?? all;
    if (!refs.length || !targets.length) return;
    const token = ++run.current;
    setPrepareError(null);
    setProgress({ done: 0, total: refs.length });
    const merged: PrepareResult = only && preview ? { rows: preview.rows.filter((r) => !refs.includes(r.ref)), categories: [...preview.categories], waiting: [] } : { rows: [], categories: [], waiting: [] };
    try {
      for (let i = 0; i < refs.length; i += prepareChunk) {
        const chunk = refs.slice(i, i + prepareChunk);
        const result = await prepareRefs(chunk, token);
        if (result === null) return;
        merged.rows.push(...result.rows);
        for (const c of result.categories) {
          const at = merged.categories.findIndex((x) => x.source_key === c.source_key && x.channel === c.channel);
          if (at >= 0) merged.categories[at] = { ...c, count: only ? c.count : merged.categories[at].count + c.count };
          else merged.categories.push(c);
        }
        merged.waiting.push(...result.waiting);
        setProgress({ done: Math.min(i + chunk.length, refs.length), total: refs.length });
      }
      const order = new Map(all.map((r, i) => [r, i]));
      merged.rows.sort((a, b) => (order.get(a.ref) ?? 0) - (order.get(b.ref) ?? 0) || (a.target_account_id ?? 0) - (b.target_account_id ?? 0));
      if (run.current === token) setPreview({ ...merged });
    } catch (e) {
      const err = e as ApiError;
      setPrepareError(Object.values(err.errors ?? {})[0]?.[0] ?? err.message);
    } finally {
      if (run.current === token) setProgress(null);
    }
  }

  const byRef = useMemo(() => {
    const map = new Map<string, PreviewRow[]>();
    preview?.rows.forEach((r) => map.set(r.ref, [...(map.get(r.ref) ?? []), r]));
    return map;
  }, [preview]);
  const readyRefs = [...byRef.entries()].filter(([, list]) => list.every((r) => !r.error && r.ok)).map(([ref]) => ref);
  const blocked = byRef.size - readyRefs.length;
  const needMapping = (preview?.categories ?? []).filter((c) => !c.same_channel && !c.map);

  function publish() {
    submit.mutate({ method: "POST", path: "/admin/channels/studio/batches", body: body(readyRefs) });
  }

  const sourceOptions = [{ value: PAKETPAS, label: "Master produk Paketpas" }, ...sourceAccounts.map((a) => ({ value: String(a.id), label: `${a.name} (${a.channel_label})` }))];

  return (
    <div className="space-y-4">
      <Card className="grid gap-4 p-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)]">
        <div className="space-y-3">
          <label className="block">
            <span className="mb-1 block text-[13px] font-medium text-ink">1. Ambil produk dari</span>
            <Select aria-label="Sumber produk" value={source} options={sourceOptions} onChange={(e) => changeSource(e.target.value)} className="w-full" />
          </label>
          <div>
            <span className="mb-1 block text-[13px] font-medium text-ink">2. Terbitkan ke toko</span>
            {targetAccounts.length === 0 ? (
              <p className="text-[13px] text-stone-500">Belum ada toko Shopee/TikTok Shop yang tersambung.</p>
            ) : (
              <div className="flex flex-wrap gap-2">
                {targetAccounts.map((a) => {
                  const on = targets.includes(a.id);
                  return (
                    <button
                      key={a.id}
                      type="button"
                      disabled={!a.usable}
                      aria-pressed={on}
                      title={a.usable ? undefined : "Toko tidak tersambung"}
                      onClick={() => {
                        setTargets((cur) => (on ? cur.filter((id) => id !== a.id) : [...cur, a.id]));
                        resetPreview();
                      }}
                      className={cn(
                        "inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-sm transition-colors disabled:cursor-not-allowed disabled:opacity-50",
                        on ? "border-ink bg-ink text-white" : "border-line bg-white text-ink hover:bg-stone-50",
                      )}
                    >
                      <MarketplaceMark channel={a.channel} />
                      {a.name}
                      {on ? <Icons.check className="size-3.5" /> : null}
                    </button>
                  );
                })}
              </div>
            )}
          </div>
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className="block">
            <span className="mb-1 block text-[13px] font-medium text-ink">Ubah harga (%)</span>
            <Input
              type="number"
              inputMode="decimal"
              min={-90}
              max={500}
              value={options.price_adjust}
              onChange={(e) => {
                setOptions({ ...options, price_adjust: e.target.value });
                resetPreview();
              }}
              aria-describedby="price-adjust-help"
            />
            <span id="price-adjust-help" className="mt-1 block text-xs text-stone-500">
              {fromPaketpas ? "Dari harga jual Paketpas per toko (ikut Harga per Toko bila ada)." : "Dari harga di toko sumber, mis. 5 untuk +5%."}
            </span>
          </label>
          <label className="block">
            <span className="mb-1 block text-[13px] font-medium text-ink">Pembulatan harga</span>
            <Select
              aria-label="Pembulatan harga"
              value={options.price_round}
              options={[
                { value: "0", label: "Tanpa pembulatan" },
                { value: "100", label: "Ke atas Rp 100" },
                { value: "500", label: "Ke atas Rp 500" },
                { value: "1000", label: "Ke atas Rp 1.000" },
              ]}
              onChange={(e) => {
                setOptions({ ...options, price_round: e.target.value });
                resetPreview();
              }}
              className="w-full"
            />
          </label>
          <label className="block">
            <span className="mb-1 block text-[13px] font-medium text-ink">Stok awal</span>
            <Select
              aria-label="Stok awal"
              value={options.stock_mode}
              options={[
                { value: "paketpas", label: "Stok Paketpas (ikut alokasi toko)" },
                ...(fromPaketpas ? [] : [{ value: "source", label: "Sama dengan toko sumber" }]),
                { value: "zero", label: "Nol dulu" },
              ]}
              onChange={(e) => {
                setOptions({ ...options, stock_mode: e.target.value as StudioOptions["stock_mode"] });
                resetPreview();
              }}
              className="w-full"
            />
          </label>
          <div className="space-y-2 pt-1">
            <Checkbox label="Langsung tayang" description="Mati: disimpan tidak tayang/draf di toko." checked={options.listed} onChange={(e) => setOptions({ ...options, listed: e.target.checked })} />
            {fromPaketpas ? (
              <Checkbox label="Simpan koreksi ke master" description="Berat, ukuran, dan deskripsi yang diubah di pratinjau ikut disimpan." checked={options.save_master} onChange={(e) => setOptions({ ...options, save_master: e.target.checked })} />
            ) : null}
          </div>
        </div>
      </Card>

      {preview === null ? (
        <Card className="overflow-hidden">
          <div className="flex flex-wrap items-center gap-2 border-b border-line p-3">
            <SearchInput
              value={search}
              onChange={(v) => {
                setSearch(v);
                setPage(1);
              }}
              placeholder={fromPaketpas ? "Cari nama atau SKU produk" : "Cari judul, SKU, atau ID produk toko"}
              className="min-w-0 flex-1 sm:max-w-sm"
            />
            <span className="text-[13px] text-stone-500">
              {formatNumber(selected.size)} dipilih{selected.size >= maxItems ? ` (maks. ${maxItems})` : ""}
            </span>
            {selected.size ? (
              <Button
                variant="ghost"
                size="sm"
                onClick={() => {
                  setSelected(new Map());
                  applyOverrides({});
                }}
              >
                Kosongkan
              </Button>
            ) : null}
            <div className="ml-auto">
              <Button variant="primary" disabled={!selected.size || !targets.length || progress !== null} loading={progress !== null} onClick={() => prepare()}>
                <Icons.listChecks /> {progress ? `Memeriksa ${progress.done}/${progress.total}` : "3. Periksa sebelum terbit"}
              </Button>
            </div>
          </div>
          {prepareError ? <Alert tone="danger" className="m-3">{prepareError}</Alert> : null}
          {!targets.length && selected.size ? <p className="px-3 pt-3 text-[13px] text-amber-700">Pilih toko tujuan dulu.</p> : null}
          {sources.error ? (
            <Alert tone="danger" className="m-3">
              {(sources.error as Error).message}
            </Alert>
          ) : rows.length === 0 && !sources.isLoading ? (
            <EmptyState icon={Icons.package} title={search ? "Tidak ada produk yang cocok" : fromPaketpas ? "Belum ada produk aktif" : "Katalog toko ini belum ditarik"} description={fromPaketpas ? undefined : "Tarik katalog dari halaman Pemetaan SKU dulu."} />
          ) : (
            <>
              <div className="flex items-center gap-3 border-b border-line bg-stone-50/60 px-3 py-2 text-[13px] text-stone-500">
                <Checkbox aria-label="Pilih semua di halaman ini" checked={allOnPage} onChange={togglePage} />
                <span>Produk</span>
              </div>
              <ul className="divide-y divide-line">
                {rows.map((row) => (
                  <li key={row.ref}>
                    <label className="flex cursor-pointer items-center gap-3 px-3 py-2.5 hover:bg-stone-50">
                      <Checkbox aria-label={`Pilih ${row.title}`} checked={selected.has(row.ref)} onChange={() => toggle(row.ref, row.title ?? row.ref)} />
                      <Thumb url={row.image_url} />
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium text-ink">{row.title}</p>
                        <p className="truncate text-xs text-stone-500">
                          {row.variant_count ? `${row.variant_count} varian` : (row.sku ?? "")}
                          {row.category ? ` · ${row.category}` : ""} · {priceRange(row.min_price, row.max_price)}
                          {row.stock !== undefined && row.stock !== null ? ` · stok ${formatNumber(row.stock)}` : ""}
                        </p>
                      </div>
                      <div className="hidden flex-wrap justify-end gap-1 sm:flex">
                        {row.has_weight === false ? <Badge tone="warning">Berat kosong</Badge> : null}
                        {row.published_to.slice(0, 3).map((p) => (
                          <Badge key={`${p.account_id}-${p.external_product_id}`} tone="success">
                            Sudah di {p.account}
                          </Badge>
                        ))}
                      </div>
                    </label>
                  </li>
                ))}
              </ul>
              {sources.data?.data.sources.meta ? <Pagination meta={sources.data.data.sources.meta} onPageChange={setPage} label="produk" /> : null}
            </>
          )}
        </Card>
      ) : (
        <div className="space-y-4">
          <Card className="flex flex-wrap items-center gap-3 p-3">
            <Button variant="ghost" size="sm" onClick={resetPreview}>
              <Icons.arrowLeft /> Ubah pilihan
            </Button>
            <p className="text-sm text-stone-600">
              <span className="font-medium text-ink">{formatNumber(readyRefs.length)}</span> dari {formatNumber(byRef.size)} produk siap ke {targets.length} toko
              {blocked ? <span className="text-red-600"> · {blocked} perlu dibereskan</span> : null}
            </p>
            <div className="ml-auto flex gap-2">
              <Button variant="secondary" size="sm" onClick={() => prepare()} loading={progress !== null}>
                <Icons.refresh /> Periksa ulang
              </Button>
              <Button variant="primary" disabled={!readyRefs.length || progress !== null} loading={submit.isPending} onClick={publish}>
                <Icons.send /> Terbitkan {formatNumber(readyRefs.length)} produk
              </Button>
            </div>
          </Card>

          {preview.waiting.length ? <Alert tone="warning">{preview.waiting.length} produk belum terbaca karena jatah panggilan toko sumber habis. Klik Periksa ulang sebentar lagi.</Alert> : null}
          {prepareError ? <Alert tone="danger">{prepareError}</Alert> : null}

          {preview.categories.length ? (
            <Card className="p-3">
              <p className="mb-2 text-sm font-medium text-ink">Kategori {needMapping.length ? <Badge tone="warning">{needMapping.length} belum dipetakan</Badge> : null}</p>
              <div className="flex flex-wrap gap-2">
                {preview.categories.map((c) => (
                  <div key={`${c.source_key}|${c.channel}`} className={cn("flex items-center gap-2 rounded-lg border px-2.5 py-1.5 text-[13px]", !c.same_channel && !c.map ? "border-amber-300 bg-amber-50" : "border-line")}>
                    <MarketplaceMark channel={c.channel} />
                    <span className="max-w-56 truncate" title={c.source_label}>
                      {c.source_label}
                    </span>
                    <span className="text-stone-400">→</span>
                    <span className="max-w-56 truncate text-stone-600" title={c.map?.target_category_name ?? undefined}>
                      {c.map?.target_category_name ?? (c.same_channel ? "Sama dengan sumber" : "Belum dipetakan")}
                    </span>
                    <Button variant="link" size="sm" onClick={() => setMapping(c)}>
                      {c.map ? "Ubah" : "Petakan"}
                    </Button>
                  </div>
                ))}
              </div>
            </Card>
          ) : null}

          <Card className="divide-y divide-line overflow-hidden">
            {preview.rows.map((row, i) => (
              <PreviewLine key={`${row.ref}-${row.target_account_id}-${i}`} row={row} account={accountName(row.target_account_id)} edited={Boolean(overrides[row.ref])} onEdit={() => setEditing(row)} />
            ))}
          </Card>
        </div>
      )}

      <CategoryMapModal
        category={mapping}
        onClose={() => setMapping(null)}
        onSaved={() => {
          setMapping(null);
          prepare();
        }}
      />
      <OverrideModal
        row={editing}
        value={editing ? (overrides[editing.ref] ?? {}) : {}}
        onClose={() => setEditing(null)}
        onSave={(value) => {
          if (!editing) return;
          const ref = editing.ref;
          applyOverrides({ ...overridesRef.current, [ref]: value });
          setEditing(null);
          prepare([ref]);
        }}
      />
    </div>
  );
}

function PreviewLine({ row, account, edited, onEdit }: { row: PreviewRow; account: string; edited: boolean; onEdit: () => void }) {
  const issues = row.issues ?? [];
  const errors = issues.filter((i) => i.level === "error");
  const warnings = issues.filter((i) => i.level === "warning");
  return (
    <div className="flex flex-col gap-2 p-3 sm:flex-row sm:items-start">
      <div className="flex min-w-0 flex-1 gap-3">
        <Thumb url={row.image_url} />
        <div className="min-w-0 flex-1">
          <p className="truncate text-sm font-medium text-ink">{row.title}</p>
          {row.error ? (
            <p className="text-[13px] text-red-600">{row.error}</p>
          ) : (
            <>
              <p className="truncate text-xs text-stone-500">
                ke <span className="font-medium text-stone-700">{account}</span> · {row.category_name ?? "Kategori belum dipetakan"}
              </p>
              <p className="text-xs text-stone-500">
                {row.variant_count} varian{row.tiers?.length ? ` (${row.tiers.join(", ")})` : ""} · {priceRange(row.price_min, row.price_max)} · stok {formatNumber(row.stock_total ?? 0)} · {row.weight_grams ? `${formatNumber(row.weight_grams)} g` : "berat kosong"} · {row.image_count ?? 0} foto
              </p>
              {errors.length || warnings.length ? (
                <ul className="mt-1 space-y-0.5 text-xs">
                  {errors.map((e, i) => (
                    <li key={`e${i}`} className="text-red-600">
                      • {e.message}
                    </li>
                  ))}
                  {warnings.map((w, i) => (
                    <li key={`w${i}`} className="text-amber-700">
                      • {w.message}
                    </li>
                  ))}
                </ul>
              ) : null}
            </>
          )}
        </div>
      </div>
      <div className="flex shrink-0 items-center gap-2 sm:pl-2">
        {row.error ? <Badge tone="danger">Gagal dibaca</Badge> : row.ok ? <Badge tone="success">Siap</Badge> : <Badge tone="danger">Perlu dibereskan</Badge>}
        {edited ? <Badge tone="info">Diubah</Badge> : null}
        {!row.error ? (
          <Button variant="secondary" size="sm" onClick={onEdit}>
            <Icons.pencil /> Ubah
          </Button>
        ) : null}
      </div>
    </div>
  );
}

function OverrideModal({ row, value, onClose, onSave }: { row: PreviewRow | null; value: Overrides; onClose: () => void; onSave: (value: Overrides) => void }) {
  const [form, setForm] = useState<Overrides>({});
  const [key, setKey] = useState<string | null>(null);
  const current = row ? `${row.ref}` : null;
  if (current !== key) {
    setKey(current);
    setForm(
      row
        ? {
            title: value.title ?? row.title,
            description: value.description ?? row.description ?? "",
            weight_grams: value.weight_grams ?? row.weight_grams ?? "",
            length_cm: value.length_cm ?? row.dimensions?.length ?? "",
            width_cm: value.width_cm ?? row.dimensions?.width ?? "",
            height_cm: value.height_cm ?? row.dimensions?.height ?? "",
          }
        : {},
    );
  }
  const set = (k: keyof Overrides) => (e: { target: { value: string } }) => setForm((cur) => ({ ...cur, [k]: e.target.value }));
  const clean = (): Overrides =>
    Object.fromEntries(
      Object.entries(form)
        .filter(([, v]) => v !== "" && v !== null && v !== undefined)
        .map(([k, v]) => [k, ["title", "description"].includes(k) ? v : Number(v)]),
    ) as Overrides;

  return (
    <Modal
      open={row !== null}
      onOpenChange={(open) => !open && onClose()}
      size="lg"
      title="Ubah sebelum terbit"
      description="Berlaku untuk produk ini di semua toko tujuan."
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Batal
          </Button>
          <Button variant="primary" onClick={() => onSave(clean())}>
            Simpan & periksa ulang
          </Button>
        </>
      }
    >
      <div className="space-y-3">
        <label className="block">
          <span className="mb-1 block text-[13px] font-medium text-ink">Judul</span>
          <Input value={String(form.title ?? "")} onChange={set("title")} maxLength={255} />
        </label>
        <label className="block">
          <span className="mb-1 block text-[13px] font-medium text-ink">Deskripsi</span>
          <Textarea rows={6} value={String(form.description ?? "")} onChange={set("description")} maxLength={10000} />
        </label>
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
          {(
            [
              ["weight_grams", "Berat (gram)"],
              ["length_cm", "Panjang (cm)"],
              ["width_cm", "Lebar (cm)"],
              ["height_cm", "Tinggi (cm)"],
            ] as const
          ).map(([k, label]) => (
            <label key={k} className="block">
              <span className="mb-1 block text-[13px] font-medium text-ink">{label}</span>
              <Input type="number" inputMode="numeric" min={1} value={String(form[k] ?? "")} onChange={set(k)} />
            </label>
          ))}
        </div>
      </div>
    </Modal>
  );
}

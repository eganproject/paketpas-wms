"use client";

/**
 * Form pengeluaran barang di luar penjualan (admin/disposals/create + resources/js/stock-picker.js).
 * Barangnya dicari lebih dulu; hanya yang dipilih yang menjadi baris. Pemindai
 * barcode bisa dipakai langsung di kotak pencarian (kode persis didahulukan).
 */

import { defaultWarehouseId, hasManyWarehouses, WarehouseField, type WarehouseOption } from "@/components/domain/warehouse";
import Link from "next/link";
import { useEffect, useId, useMemo, useRef, useState } from "react";
import { Icons } from "@/components/icons";
import { useAdminRedirect } from "@/components/adjustments/shared";
import { useSession } from "@/components/session";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Select, Textarea, DateInput } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { formatDate, formatNumber, todayIso } from "@/lib/format";
import { cn, matchesWords } from "@/lib/utils";
import { actionDescription, actionsFor, type DisposalProduct } from "./types";

export interface DisposalFormData {
  code: string;
  bucket: "good" | "damaged";
  products: DisposalProduct[];
  preselected: DisposalProduct | null;
  /** Tindakan yang dipilih dari tombol cepat di tab Stok Karantina. */
  preselectedAction?: string | null;
  suppliers: Array<{ id: number; name: string }>;
  warehouses?: WarehouseOption[];
  /** product_id => warehouse_id => saldo. */
  warehouse_stocks?: Record<string, Record<string, { stock: number; damaged_stock: number }>> | [];
  /** Barang yang boleh menjadi hasil rakit ulang (semua barang satuan aktif). */
  outputProducts?: DisposalProduct[];
  canProcess?: boolean;
  /** Dibuka dari menu Batch & Kedaluwarsa: unit dikeluarkan dari batch ini. */
  preselected_lot?: { id: number; product_id: number; warehouse_id: number; lot_code: string; expiry_date: string | null; stock: number; damaged_stock: number; warehouse?: { name: string } | null } | null;
}

interface Row {
  id: number;
  quantity: number | "";
}

/** Urutan hasil: kecocokan persis didahulukan supaya pemindai barcode selalu tepat. */
function rank(p: DisposalProduct, term: string): number | null {
  const sku = p.sku.toLowerCase();
  const barcode = (p.barcode ?? "").toLowerCase();
  const name = p.name.toLowerCase();
  if (sku === term || barcode === term) return 0;
  if (sku.startsWith(term)) return 1;
  if (name.startsWith(term)) return 2;
  if (sku.includes(term)) return 3;
  if (name.includes(term)) return 4;
  if (barcode.includes(term)) return 5;
  // "kaos merah l" tetap menemukan "Kaos Polos - Merah / L".
  if (matchesWords(`${sku} ${name}`, term)) return 6;
  return null;
}

/**
 * Hasil rakit ulang: barang jadi yang masuk stok layak jual. Boleh SKU yang
 * sama dengan bahannya atau SKU lain. Dicari dari kotak yang sama cara kerjanya
 * dengan kotak bahan, termasuk pemindai barcode.
 */
function OutputPicker({ products, rows, setRows, error }: { products: DisposalProduct[]; rows: Row[]; setRows: (update: (rows: Row[]) => Row[]) => void; error?: string | null }) {
  const listId = useId();
  const [term, setTerm] = useState("");
  const [open, setOpen] = useState(false);
  const [highlight, setHighlight] = useState(0);
  const byId = useMemo(() => new Map(products.map((p) => [p.id, p])), [products]);
  const matches = useMemo(() => {
    const q = term.trim().toLowerCase();
    if (!q) return products.slice(0, 8);
    return products
      .map((p) => ({ p, r: rank(p, q) }))
      .filter((x): x is { p: DisposalProduct; r: number } => x.r !== null)
      .sort((a, b) => a.r - b.r)
      .slice(0, 8)
      .map((x) => x.p);
  }, [products, term]);
  const choose = (p: DisposalProduct) => {
    setRows((current) => (current.some((r) => r.id === p.id) ? current : [...current, { id: p.id, quantity: 1 }]));
    setTerm("");
    setHighlight(0);
    setOpen(false);
  };
  const total = rows.reduce((t, r) => t + Math.max(0, Number(r.quantity || 0)), 0);

  return (
    <Card>
      <div className="border-b border-line px-4 py-4 sm:px-6">
        <div className="flex flex-wrap items-baseline justify-between gap-2">
          <h2 className="text-sm font-semibold text-ink">Hasil Rakit Ulang</h2>
          <p className="text-xs text-stone-500">
            <span className="font-medium text-ink">{rows.length}</span> barang · <span className="font-medium text-ink">{formatNumber(total)}</span> unit masuk stok layak jual
          </p>
        </div>
        <div className="relative mt-3" onBlur={(e) => (!e.currentTarget.contains(e.relatedTarget as Node) ? setOpen(false) : undefined)}>
          <Icons.search className="pointer-events-none absolute left-3.5 top-1/2 size-4 -translate-y-1/2 text-stone-400" aria-hidden="true" />
          <input
            type="search"
            role="combobox"
            aria-expanded={open}
            aria-controls={listId}
            aria-autocomplete="list"
            aria-label="Cari barang hasil"
            autoComplete="off"
            value={term}
            placeholder="Cari barang jadi: SKU, barcode, atau nama…"
            onChange={(e) => {
              setTerm(e.target.value);
              setOpen(true);
              setHighlight(0);
            }}
            onFocus={() => setOpen(true)}
            onKeyDown={(e) => {
              if (e.key === "ArrowDown" || e.key === "ArrowUp") {
                e.preventDefault();
                if (!matches.length) return;
                setOpen(true);
                setHighlight((h) => (h + (e.key === "ArrowDown" ? 1 : -1) + matches.length) % matches.length);
              } else if (e.key === "Enter") {
                e.preventDefault();
                const match = matches[highlight] ?? matches[0];
                if (match) choose(match);
              } else if (e.key === "Escape") {
                e.preventDefault();
                setOpen(false);
              }
            }}
            className="h-12 w-full rounded-lg border border-line bg-white pl-10 pr-4 text-sm text-ink outline-none focus:border-ink focus:ring-2 focus:ring-ink/10"
          />
          {open ? (
            <div className="absolute z-20 mt-1.5 w-full overflow-hidden rounded-xl border border-line bg-white shadow-lg">
              {term.trim() && !matches.length ? <p className="px-4 py-3.5 text-sm text-stone-400">Tidak ada barang yang cocok.</p> : null}
              <ul id={listId} role="listbox" className="max-h-72 divide-y divide-stone-50 overflow-y-auto">
                {matches.map((p, index) => (
                  <li key={p.id} role="option" aria-selected={index === highlight}>
                    <button
                      type="button"
                      tabIndex={-1}
                      onMouseDown={(e) => e.preventDefault()}
                      onClick={() => choose(p)}
                      onMouseEnter={() => setHighlight(index)}
                      className={cn("flex w-full items-center gap-3 px-4 py-2.5 text-left", index === highlight ? "bg-stone-50" : "hover:bg-stone-50/60")}
                    >
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium text-ink">{p.name}</p>
                        <p className="mt-0.5 font-mono text-[11px] text-stone-500">SKU {p.sku}</p>
                      </div>
                      <p className="shrink-0 text-[11px] text-stone-400">stok {formatNumber(p.stock)}</p>
                    </button>
                  </li>
                ))}
              </ul>
            </div>
          ) : null}
        </div>
      </div>
      {!rows.length ? (
        <p className="px-4 py-6 text-center text-xs text-stone-500 sm:px-6">Belum ada hasil. Pilih barang jadi yang terbentuk dari bahan di atas, boleh SKU yang sama atau SKU lain.</p>
      ) : (
        <ul className="divide-y divide-stone-50">
          {rows.map((row) => {
            const p = byId.get(row.id);
            if (!p) return null;
            return (
              <li key={row.id} className="flex flex-col gap-3 px-4 py-3.5 sm:flex-row sm:items-center sm:gap-4 sm:px-6">
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-medium text-ink">{p.name}</p>
                  <p className="mt-1 font-mono text-[11px] text-stone-500">SKU {p.sku}</p>
                </div>
                <div className="flex items-center gap-2">
                  <input
                    type="number"
                    min={1}
                    inputMode="numeric"
                    aria-label={`Jumlah hasil ${p.name}`}
                    value={row.quantity}
                    onChange={(e) => setRows((current) => current.map((r) => (r.id === row.id ? { ...r, quantity: e.target.value === "" ? "" : Number(e.target.value) } : r)))}
                    className="h-11 w-24 rounded-xl border border-line bg-white text-center text-base font-semibold text-ink outline-none tabular focus:border-ink sm:text-sm"
                  />
                  <span className="text-xs text-stone-400">{p.unit}</span>
                  <Button type="button" variant="ghost" size="icon" aria-label={`Hapus hasil ${p.name}`} className="hover:text-red-600" onClick={() => setRows((current) => current.filter((r) => r.id !== row.id))}>
                    <Icons.trash />
                  </Button>
                </div>
              </li>
            );
          })}
        </ul>
      )}
      {error ? <p className="border-t border-red-100 bg-red-50 px-4 py-3 text-sm font-medium text-red-700 sm:px-6">{error}</p> : null}
    </Card>
  );
}

export function DisposalForm({ data }: { data: DisposalFormData }) {
  const go = useAdminRedirect();
  const { can } = useSession();
  const listId = useId();
  const fromGood = data.bucket === "good";
  const balanceLabel = fromGood ? "layak jual" : "karantina";
  const lot = data.preselected_lot ?? null;
  const [warehouseId, setWarehouseId] = useState(() => (lot ? String(lot.warehouse_id) : defaultWarehouseId(data.warehouses)));
  const balances = hasManyWarehouses(data.warehouses) && data.warehouse_stocks && !Array.isArray(data.warehouse_stocks) ? data.warehouse_stocks : null;
  // Saldo yang bisa dikeluarkan: saldo gudang terpilih bila ada beberapa gudang.
  const available = (p: DisposalProduct | undefined) => {
    if (!p) return 0;
    if (balances) {
      const b = balances[String(p.id)]?.[warehouseId];
      return Number((fromGood ? b?.stock : b?.damaged_stock) ?? 0);
    }
    return Number((fromGood ? p.stock : p.damaged_stock) ?? 0);
  };
  const byId = useMemo(() => new Map(data.products.map((p) => [p.id, p])), [data.products]);

  const initialAction = data.preselectedAction && actionsFor(data.bucket).some((a) => a.value === data.preselectedAction) ? data.preselectedAction : "dibuang";
  const form = useForm({ date: todayIso(), action: initialAction, supplier_id: "", note: "" });
  const [outputs, setOutputs] = useState<Row[]>(() => (initialAction === "dirakit_ulang" && data.preselected ? [{ id: data.preselected.id, quantity: 1 }] : []));
  const rework = form.values.action === "dirakit_ulang";
  const processAllowed = can("disposals.post");
  const [rows, setRows] = useState<Row[]>(() =>
    data.preselected ? [{ id: data.preselected.id, quantity: lot && lot.product_id === data.preselected.id ? (fromGood ? lot.stock : lot.damaged_stock) : available(data.preselected) }] : [],
  );
  const [term, setTerm] = useState("");
  const [open, setOpen] = useState(false);
  const [highlight, setHighlight] = useState(0);
  const [flashed, setFlashed] = useState<number | null>(null);
  const search = useRef<HTMLInputElement>(null);
  const wrapper = useRef<HTMLDivElement>(null);
  const quantityRefs = useRef(new Map<number, HTMLInputElement>());
  const focusTarget = useRef<number | null>(null);

  const action = useAdminAction({
    followRedirect: false,
    onSuccess: (result) => go(result.redirect),
    onError: (error) => form.setErrors(error.errors ?? {}),
  });

  const matches = useMemo(() => {
    const q = term.trim().toLowerCase();
    if (!q) return data.products.slice(0, 8);
    return data.products
      .map((p) => ({ p, r: rank(p, q) }))
      .filter((x): x is { p: DisposalProduct; r: number } => x.r !== null)
      .sort((a, b) => a.r - b.r)
      .slice(0, 8)
      .map((x) => x.p);
  }, [data.products, term]);

  useEffect(() => {
    if (focusTarget.current === null) return;
    const el = quantityRefs.current.get(focusTarget.current);
    focusTarget.current = null;
    el?.focus();
    el?.select();
  });

  useEffect(() => {
    if (flashed === null) return;
    const timer = setTimeout(() => setFlashed(null), 1200);
    return () => clearTimeout(timer);
  }, [flashed]);

  useEffect(() => {
    if (!open) return;
    const close = (e: MouseEvent) => {
      if (wrapper.current && !wrapper.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener("mousedown", close);
    return () => document.removeEventListener("mousedown", close);
  }, [open]);

  const choose = (p: DisposalProduct) => {
    // Barang yang sama tidak pernah menjadi dua baris.
    setRows((current) => (current.some((r) => r.id === p.id) ? current : [...current, { id: p.id, quantity: 1 }]));
    setTerm("");
    setHighlight(0);
    setOpen(false);
    setFlashed(p.id);
    focusTarget.current = p.id;
  };

  const step = (row: Row, delta: number) =>
    setRows((current) => current.map((r) => (r.id === row.id ? { ...r, quantity: Math.min(Math.max(Number(r.quantity || 0) + delta, 1), available(byId.get(r.id))) } : r)));

  const over = (row: Row) => Number(row.quantity || 0) > available(byId.get(row.id));
  const blank = (row: Row) => Number(row.quantity || 0) < 1;
  const totalUnits = rows.reduce((t, r) => t + Math.max(0, Number(r.quantity || 0)), 0);
  const overCount = rows.filter(over).length;
  const blankCount = rows.filter(blank).length;
  const actions = actionsFor(data.bucket);

  if (!data.products.length) {
    return (
      <Card>
        <EmptyState
          icon={Icons.circleCheck}
          title={`Tidak ada stok ${balanceLabel}`}
          description={
            fromGood
              ? "Belum ada barang dengan saldo layak jual. Catat penerimaan barang terlebih dahulu."
              : "Stok karantina kosong. Barang rusak masuk dari penerimaan retur, temuan QC, atau dari pemindahan stok layak jual di sini."
          }
          action={
            <Button asChild variant="secondary">
              <Link href="/disposals">Kembali</Link>
            </Button>
          }
        />
      </Card>
    );
  }

  const save = (process: boolean) => {
    form.setErrors({});
    const v = form.values;
    action.mutate({
      method: "POST",
      path: "/admin/disposals",
      body: {
        bucket: data.bucket,
        date: v.date,
        warehouse_id: warehouseId || null,
        action: v.action,
        supplier_id: v.action === "dikembalikan" ? v.supplier_id || null : null,
        note: v.note || null,
        quantities: Object.fromEntries(rows.map((r) => [r.id, r.quantity === "" ? null : r.quantity])),
        ...(lot && rows.some((r) => r.id === lot.product_id) ? { lot_id: lot.id } : {}),
        ...(v.action === "dirakit_ulang" ? { outputs: Object.fromEntries(outputs.map((r) => [r.id, r.quantity === "" ? null : r.quantity])) } : {}),
        process,
      },
    });
  };

  return (
    <form
      className="space-y-5"
      noValidate
      onSubmit={(e) => {
        e.preventDefault();
        save(processAllowed);
      }}
    >
      {lot ? (
        <p className="flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-xs leading-relaxed text-amber-900 ring-1 ring-inset ring-amber-200">
          <Icons.tag className="mt-px size-3.5 shrink-0" aria-hidden="true" />
          <span>
            Unit dikeluarkan dari batch <b className="font-mono">{lot.lot_code}</b>
            {lot.expiry_date ? ` (kedaluwarsa ${formatDate(lot.expiry_date)})` : ""}
            {lot.warehouse ? ` di ${lot.warehouse.name}` : ""}, bukan menurut urutan FIFO/FEFO.
          </span>
        </p>
      ) : null}
      <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <div className="min-w-0 space-y-2 lg:col-span-2">
          <Card>
            <div className="border-b border-line px-4 py-4 sm:px-6">
              <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-sm font-semibold text-ink">{rework ? "Bahan dari Karantina" : "Barang yang Dikeluarkan"}</h2>
                <p className="text-xs text-stone-500">
                  <span className="font-medium text-ink">{rows.length}</span> barang · <span className="font-medium text-ink">{formatNumber(totalUnits)}</span> unit
                </p>
              </div>
              <div ref={wrapper} className="relative mt-3">
                <Icons.search className="pointer-events-none absolute left-3.5 top-1/2 size-4 -translate-y-1/2 text-stone-400" aria-hidden="true" />
                <input
                  ref={search}
                  type="search"
                  role="combobox"
                  aria-expanded={open}
                  aria-controls={listId}
                  aria-autocomplete="list"
                  aria-label="Cari barang"
                  aria-activedescendant={open && matches[highlight] ? `${listId}-${matches[highlight].id}` : undefined}
                  autoComplete="off"
                  value={term}
                  placeholder="Cari SKU, barcode, atau nama barang…"
                  onChange={(e) => {
                    setTerm(e.target.value);
                    setOpen(true);
                    setHighlight(0);
                  }}
                  onFocus={() => setOpen(true)}
                  onKeyDown={(e) => {
                    if (e.key === "ArrowDown" || e.key === "ArrowUp") {
                      e.preventDefault();
                      if (!matches.length) return;
                      setOpen(true);
                      setHighlight((h) => (h + (e.key === "ArrowDown" ? 1 : -1) + matches.length) % matches.length);
                    } else if (e.key === "Enter") {
                      e.preventDefault();
                      const match = matches[highlight] ?? matches[0];
                      if (match) choose(match);
                    } else if (e.key === "Escape") {
                      e.preventDefault();
                      setOpen(false);
                    }
                  }}
                  className="h-12 w-full rounded-lg border border-line bg-white pl-10 pr-4 text-sm text-ink outline-none focus:border-ink focus:ring-2 focus:ring-ink/10"
                />
                {open ? (
                  <div className="absolute z-20 mt-1.5 w-full overflow-hidden rounded-xl border border-line bg-white shadow-lg">
                    {term.trim() && !matches.length ? <p className="px-4 py-3.5 text-sm text-stone-400">Tidak ada barang bersaldo {balanceLabel} yang cocok.</p> : null}
                    <ul id={listId} role="listbox" className="max-h-72 divide-y divide-stone-50 overflow-y-auto">
                      {matches.map((p, index) => (
                        <li key={p.id} id={`${listId}-${p.id}`} role="option" aria-selected={index === highlight}>
                          <button
                            type="button"
                            tabIndex={-1}
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => choose(p)}
                            onMouseEnter={() => setHighlight(index)}
                            className={cn("flex w-full items-center gap-3 px-4 py-2.5 text-left", index === highlight ? "bg-stone-50" : "hover:bg-stone-50/60")}
                          >
                            <div className="min-w-0 flex-1">
                              <p className="truncate text-sm font-medium text-ink">{p.name}</p>
                              <p className="mt-0.5 flex items-center gap-2">
                                <span className="inline-flex items-center gap-1 rounded-md bg-stone-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-stone-800 ring-1 ring-inset ring-stone-200">
                                  <span className="opacity-50">SKU</span> {p.sku}
                                </span>
                                {rows.some((r) => r.id === p.id) ? <span className="text-[11px] font-medium text-stone-400">sudah dipilih</span> : null}
                              </p>
                            </div>
                            <div className="shrink-0 text-right">
                              <p className="text-sm font-semibold text-ink tabular">{formatNumber(available(p))}</p>
                              <p className="text-[11px] text-stone-400">{p.unit}</p>
                            </div>
                          </button>
                        </li>
                      ))}
                    </ul>
                  </div>
                ) : null}
              </div>
              <p className="mt-2 text-[11px] text-stone-400">Ketik lalu tekan Enter untuk menambahkan. Pemindai barcode juga bisa langsung dipakai di kotak ini.</p>
            </div>

            {!rows.length ? (
              <div className="px-5 py-12 text-center sm:px-6">
                <span className="mx-auto inline-flex size-11 items-center justify-center rounded-xl bg-stone-50 text-stone-400">
                  <Icons.package className="size-5" aria-hidden="true" />
                </span>
                <p className="mt-3 text-sm font-medium text-ink">Belum ada barang dipilih</p>
                <p className="mt-1 text-xs text-stone-500">Cari barangnya di kotak di atas, lalu isi jumlah yang dikeluarkan.</p>
              </div>
            ) : (
              <ul className="divide-y divide-stone-50">
                {rows.map((row) => {
                  const p = byId.get(row.id);
                  if (!p) return null;
                  const bad = over(row);
                  return (
                    <li key={row.id} className={cn("flex flex-col gap-3 px-4 py-3.5 transition sm:flex-row sm:items-center sm:gap-4 sm:px-6", flashed === row.id && "bg-stone-50")}>
                      <div className="min-w-0 flex-1">
                        <p className="truncate text-sm font-medium text-ink">{p.name}</p>
                        <p className="mt-1 flex flex-wrap items-center gap-2">
                          <span className="inline-flex items-center gap-1 rounded-md bg-stone-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-stone-800 ring-1 ring-inset ring-stone-200">
                            <span className="opacity-50">SKU</span> {p.sku}
                          </span>
                          <span className="text-[11px] text-stone-400">
                            Tersedia {formatNumber(available(p))} {p.unit} {balanceLabel}
                          </span>
                        </p>
                      </div>
                      <div className="flex items-center gap-2">
                        <div className={cn("flex items-center rounded-xl border", bad ? "border-red-300" : "border-line")}>
                          <button type="button" tabIndex={-1} onClick={() => step(row, -1)} className="inline-flex h-11 w-10 items-center justify-center rounded-l-xl text-stone-500 hover:bg-stone-50 hover:text-ink">
                            <Icons.minus className="size-4" aria-hidden="true" />
                            <span className="sr-only">Kurangi</span>
                          </button>
                          <input
                            ref={(el) => {
                              if (el) quantityRefs.current.set(row.id, el);
                              else quantityRefs.current.delete(row.id);
                            }}
                            type="number"
                            min={0}
                            max={available(p)}
                            inputMode="numeric"
                            aria-label={`Jumlah ${p.name}`}
                            aria-invalid={bad || undefined}
                            value={row.quantity}
                            onChange={(e) => setRows((current) => current.map((r) => (r.id === row.id ? { ...r, quantity: e.target.value === "" ? "" : Number(e.target.value) } : r)))}
                            onKeyDown={(e) => {
                              if (e.key === "Enter") {
                                e.preventDefault();
                                search.current?.focus();
                              }
                            }}
                            className={cn("h-11 w-20 border-0 bg-transparent p-0 text-center text-base font-semibold text-ink outline-none tabular sm:text-sm", bad && "text-red-600")}
                          />
                          <button type="button" tabIndex={-1} onClick={() => step(row, 1)} className="inline-flex h-11 w-10 items-center justify-center rounded-r-xl text-stone-500 hover:bg-stone-50 hover:text-ink">
                            <Icons.plus className="size-4" aria-hidden="true" />
                            <span className="sr-only">Tambah</span>
                          </button>
                        </div>
                        <Button
                          type="button"
                          variant="ghost"
                          size="icon"
                          aria-label={`Hapus ${p.name} dari daftar`}
                          className="hover:text-red-600"
                          onClick={() => setRows((current) => current.filter((r) => r.id !== row.id))}
                        >
                          <Icons.trash />
                        </Button>
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}

            {overCount > 0 ? (
              <div className="flex items-start gap-2.5 rounded-b-2xl border-t border-red-100 bg-red-50 px-4 py-3.5 text-sm text-red-700 sm:px-6" role="alert">
                <Icons.warning className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <span>
                  {overCount} baris melebihi saldo {balanceLabel} yang tercatat. Perbaiki jumlahnya sebelum menyimpan.
                </span>
              </div>
            ) : blankCount > 0 ? (
              <div className="flex items-start gap-2.5 rounded-b-2xl border-t border-amber-100 bg-amber-50 px-4 py-3.5 text-sm text-amber-700 sm:px-6">
                <Icons.info className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <span>{blankCount} baris belum diisi jumlahnya dan tidak akan ikut tersimpan.</span>
              </div>
            ) : null}
          </Card>
          {form.error("quantities") ? <p className="text-sm font-medium text-red-600">{form.error("quantities")}</p> : null}
          {rework ? <OutputPicker products={data.outputProducts ?? []} rows={outputs} setRows={setOutputs} error={form.error("outputs")} /> : null}
        </div>

        <div className="space-y-5">
          <Card>
            <CardHeader
              title="Tindakan"
              description={fromGood ? "Menentukan ke mana barangnya pergi: keluar dari gudang, atau sekadar pindah ke stok karantina." : "Menentukan ke mana barangnya pergi."}
            />
            <CardBody className="space-y-4">
              <Field label="Tanggal" error={form.error("date")} required>
                <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} />
              </Field>
              <WarehouseField warehouses={data.warehouses} value={warehouseId} onChange={setWarehouseId} error={form.error("warehouse_id")} hint="Gudang asal barang. Saldo di daftar mengikuti gudang ini; hasil rakit ulang masuk ke gudang yang sama." />
              <fieldset className="space-y-2">
                <legend className="sr-only">Tindakan</legend>
                {actions.map((option) => (
                  <label
                    key={option.value}
                    className={cn(
                      "flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition",
                      form.values.action === option.value ? "border-ink bg-stone-50/70" : "border-line hover:bg-stone-50",
                    )}
                  >
                    <input
                      type="radio"
                      name="action"
                      value={option.value}
                      checked={form.values.action === option.value}
                      onChange={() => form.set("action", option.value)}
                      className="mt-0.5 size-4 shrink-0 accent-stone-900"
                    />
                    <span className="min-w-0">
                      <span className="block text-sm font-medium text-ink">{option.label}</span>
                      <span className="block text-[11px] leading-relaxed text-stone-500">{actionDescription(option.value)}</span>
                    </span>
                  </label>
                ))}
                {form.error("action") ? <p className="text-xs font-medium text-red-600">{form.error("action")}</p> : null}
              </fieldset>
              {form.values.action === "dikembalikan" ? (
                <Field label="Pemasok tujuan" error={form.error("supplier_id")} required>
                  <Select
                    value={form.values.supplier_id}
                    onChange={(e) => form.set("supplier_id", e.target.value)}
                    placeholder="Pilih pemasok…"
                    options={data.suppliers.map((s) => ({ value: String(s.id), label: s.name }))}
                  />
                </Field>
              ) : null}
              <Field label="Catatan (opsional)" error={form.error("note")}>
                <Textarea rows={2} value={form.values.note} placeholder="Misal: nomor berita acara pemusnahan." onChange={(e) => form.set("note", e.target.value)} />
              </Field>
            </CardBody>
          </Card>
          <div className="flex flex-col gap-2">
            {processAllowed ? (
              <Button type="submit" variant="primary" loading={action.isPending}>
                <Icons.check /> {data.canProcess ? "Simpan & Proses Sekarang" : "Simpan & Ajukan"}
              </Button>
            ) : null}
            <div className="flex flex-col gap-2 sm:flex-row">
              <Button type="button" variant={processAllowed ? "secondary" : "primary"} className="flex-1" loading={!processAllowed && action.isPending} disabled={action.isPending} onClick={() => save(false)}>
                {processAllowed ? "Simpan sebagai Draft" : (
                  <>
                    <Icons.check /> Simpan Dokumen
                  </>
                )}
              </Button>
              <Button asChild variant="secondary" className="flex-1">
                <Link href="/disposals">Batal</Link>
              </Button>
            </div>
          </div>
        </div>
      </div>
    </form>
  );
}

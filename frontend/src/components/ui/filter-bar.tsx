"use client";

import { Popover } from "radix-ui";
import { useState, type ReactNode } from "react";
import { Icons } from "@/components/icons";
import { useQueryState } from "@/hooks/use-query-state";
import { todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";
import { Button } from "./button";
import { DateRangePicker, formatMonth, formatRange, MonthInput, standardPresets } from "./date-picker";
import { FilterChips, SearchInput, type Chip } from "./filters";
import type { Option } from "./select";
import { Select } from "./select";

/**
 * Saringan halaman daftar yang seragam di seluruh aplikasi.
 *
 *   <FilterBar
 *     search="Cari nomor PO atau pemasok…"
 *     chips={{ key: "status", chips: [...] }}
 *     filters={[
 *       { kind: "date", label: "Tanggal", primary: true },
 *       { kind: "select", key: "supplier", label: "Pemasok", options },
 *     ]}
 *   />
 *
 * - Semua nilai disimpan di alamat (?status=..&from=..) lewat useQueryState,
 *   jadi bisa dibagikan, tombol kembali tetap jalan, dan pencarian dilakukan
 *   di server.
 * - Saringan `primary` tampil langsung di baris alat; sisanya dikumpulkan di
 *   tombol "Filter" supaya baris alat tetap satu baris dan tabel langsung
 *   terlihat tanpa menggulir.
 * - Saringan yang aktif tampil sebagai pil yang bisa dihapus satu per satu,
 *   dengan tombol "Reset" untuk menghapus semuanya.
 */

export type FilterDef =
  | {
      kind: "select";
      key: string;
      label: string;
      options: Option[];
      /** Teks pilihan kosong; bawaan "Semua <label kecil>". */
      placeholder?: string;
      primary?: boolean;
      /** Disembunyikan (mis. gudang bila hanya satu gudang). */
      hidden?: boolean;
    }
  | {
      kind: "date";
      label: string;
      /** Nama parameter; bawaan from/to/range. */
      from?: string;
      to?: string;
      range?: string;
      /**
       * true bila Laravel memakai hari ini saat tanggal kosong
       * (App\Support\DateRange::fromRequest). "Semua tanggal" lalu dikirim
       * sebagai range=semua. false: kosong berarti semua tanggal.
       */
      defaultToday?: boolean;
      primary?: boolean;
      hidden?: boolean;
    }
  | {
      kind: "month";
      key: string;
      label: string;
      /** Bulan yang dipakai server saat kosong (mis. bulan ini); ditampilkan, tapi tidak dihitung sebagai saringan. */
      fallback?: string;
      primary?: boolean;
      hidden?: boolean;
    };

export interface ChipsDef {
  key: string;
  label?: string;
  chips: Chip[];
  /** Pilihan "Semua" di depan; bawaan true. */
  all?: boolean;
}

/** Nama parameter alamat yang dipakai satu saringan. */
function keysOf(def: FilterDef): string[] {
  if (def.kind === "date") return [def.from ?? "from", def.to ?? "to", def.range ?? "range"];
  return [def.key];
}

export function filterKeys(defs: FilterDef[], extra: string[] = []): string[] {
  return [...defs.flatMap(keysOf), ...extra];
}

interface ActivePill {
  id: string;
  label: string;
  clear: Record<string, null>;
}

function activePills(defs: FilterDef[], get: (key: string) => string): ActivePill[] {
  const pills: ActivePill[] = [];
  for (const def of defs) {
    if (def.hidden) continue;
    if (def.kind === "select") {
      const value = get(def.key);
      if (!value) continue;
      const option = def.options.find((o) => String(o.value) === value);
      pills.push({ id: def.key, label: `${def.label}: ${option?.label ?? value}`, clear: { [def.key]: null } });
    } else if (def.kind === "month") {
      const value = get(def.key);
      if (value && value !== def.fallback) pills.push({ id: def.key, label: `${def.label}: ${formatMonth(value)}`, clear: { [def.key]: null } });
    } else {
      const [fromKey, toKey, rangeKey] = keysOf(def);
      const from = get(fromKey);
      const to = get(toKey);
      const all = get(rangeKey) === "semua";
      const clear = { [fromKey]: null, [toKey]: null, [rangeKey]: null };
      if (def.defaultToday) {
        // Bawaan hari ini tidak dihitung sebagai saringan tambahan.
        if (all) pills.push({ id: rangeKey, label: `${def.label}: semua`, clear });
        else if (from || to) {
          const today = todayIso();
          if (!(from === today && to === today)) pills.push({ id: fromKey, label: `${def.label}: ${formatRange(from, to)}`, clear });
        }
      } else if (from || to) {
        pills.push({ id: fromKey, label: `${def.label}: ${formatRange(from, to)}`, clear });
      }
    }
  }
  return pills;
}

function FilterControl({ def, get, update }: { def: FilterDef; get: (key: string) => string; update: ReturnType<typeof useQueryState>["update"] }) {
  if (def.kind === "select") {
    return (
      <Select
        className="w-full sm:w-48"
        value={get(def.key)}
        onChange={(e) => update({ [def.key]: e.target.value })}
        placeholder={def.placeholder ?? `Semua ${def.label.toLowerCase()}`}
        options={def.options}
        aria-label={def.label}
      />
    );
  }
  if (def.kind === "month") {
    return <MonthInput className="w-full sm:w-44" value={get(def.key) || def.fallback || ""} onChange={(e) => update({ [def.key]: e.target.value || null })} aria-label={def.label} />;
  }
  const [fromKey, toKey, rangeKey] = keysOf(def);
  const all = get(rangeKey) === "semua";
  const today = todayIso();
  const rawFrom = get(fromKey);
  const rawTo = get(toKey);
  const empty = !rawFrom && !rawTo;
  const from = all ? "" : def.defaultToday && empty ? today : rawFrom;
  const to = all ? "" : def.defaultToday && empty ? today : rawTo;
  return (
    <DateRangePicker
      label={def.label}
      placeholder={def.defaultToday ? "Pilih rentang" : "Semua tanggal"}
      from={from}
      to={to}
      all={def.defaultToday ? all : empty}
      presets={standardPresets()}
      onChange={(next) =>
        update(
          def.defaultToday
            ? { [fromKey]: next.all ? null : next.from, [toKey]: next.all ? null : next.to, [rangeKey]: next.all ? "semua" : null }
            : { [fromKey]: next.all ? null : next.from, [toKey]: next.all ? null : next.to, [rangeKey]: null },
        )
      }
    />
  );
}

export function FilterBar({
  search,
  searchKey = "search",
  searchAutoFocus,
  chips,
  filters = [],
  children,
  actions,
  className,
}: {
  /** Teks petunjuk kotak cari; tanpa ini kotak cari tidak tampil. */
  search?: string;
  searchKey?: string;
  /** Fokus otomatis ke kotak cari (halaman yang dipakai dengan pemindai). */
  searchAutoFocus?: boolean;
  chips?: ChipsDef;
  filters?: FilterDef[];
  /** Kontrol khusus halaman, tampil di baris alat sebelum tombol Filter. */
  children?: ReactNode;
  /** Tombol di ujung kanan baris alat (mis. pilih kolom, unduh). */
  actions?: ReactNode;
  className?: string;
}) {
  const { get, update } = useQueryState();
  const [open, setOpen] = useState(false);
  const visible = filters.filter((f) => !f.hidden);
  const primary = visible.filter((f) => f.primary);
  const secondary = visible.filter((f) => !f.primary);
  const pills = activePills(visible, get);
  const secondaryActive = activePills(secondary, get).length;
  const resetKeys = [...filterKeys(filters), ...(search ? [searchKey] : []), ...(chips ? [chips.key] : [])];
  const anyActive = pills.length > 0 || (search && get(searchKey)) || (chips && get(chips.key));

  const reset = () => update(Object.fromEntries(resetKeys.map((k) => [k, null])));

  return (
    <div className={cn("space-y-3", className)}>
      {chips ? (
        <FilterChips
          label={chips.label ?? "Saring"}
          value={get(chips.key)}
          onChange={(value) => update({ [chips.key]: value })}
          chips={chips.all === false ? chips.chips : [{ value: "", label: "Semua" }, ...chips.chips]}
        />
      ) : null}
      <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">
        {search ? <SearchInput value={get(searchKey)} onChange={(value) => update({ [searchKey]: value })} placeholder={search} className="min-w-0 sm:min-w-56 sm:flex-1" autoFocus={searchAutoFocus} /> : null}
        {primary.map((def) => (
          <FilterControl key={keysOf(def)[0]} def={def} get={get} update={update} />
        ))}
        {children}
        {secondary.length ? (
          <Popover.Root open={open} onOpenChange={setOpen}>
            <Popover.Trigger asChild>
              <Button variant="secondary" aria-label={`Filter lainnya${secondaryActive ? ` (${secondaryActive} aktif)` : ""}`}>
                <Icons.filter /> Filter
                {secondaryActive ? <span className="rounded bg-brand-100 px-1.5 text-[11px] font-semibold tabular text-brand-700">{secondaryActive}</span> : null}
              </Button>
            </Popover.Trigger>
            <Popover.Portal>
              <Popover.Content
                align="end"
                sideOffset={6}
                collisionPadding={12}
                className="z-[60] w-[min(22rem,calc(100vw-1.5rem))] space-y-3 rounded-xl border border-line bg-white p-4 shadow-lg outline-none animate-fade-in"
              >
                <p className="text-sm font-semibold text-ink">Filter</p>
                {secondary.map((def) => (
                  <div key={keysOf(def)[0]} className="space-y-1.5">
                    <p className="text-xs font-medium text-stone-600">{def.label}</p>
                    <FilterControl def={def} get={get} update={update} />
                  </div>
                ))}
                <div className="flex justify-end gap-2 border-t border-line pt-3">
                  {secondaryActive ? (
                    <Button variant="ghost" size="sm" onClick={() => update(Object.fromEntries(filterKeys(secondary).map((k) => [k, null])))}>
                      Kosongkan
                    </Button>
                  ) : null}
                  <Button variant="primary" size="sm" onClick={() => setOpen(false)}>
                    Selesai
                  </Button>
                </div>
              </Popover.Content>
            </Popover.Portal>
          </Popover.Root>
        ) : null}
        {actions ? <div className="flex items-center gap-2 sm:ml-auto">{actions}</div> : null}
      </div>
      {pills.length || anyActive ? (
        <div className="flex flex-wrap items-center gap-1.5" aria-label="Filter aktif">
          {pills.map((pill) => (
            <button
              key={pill.id}
              type="button"
              onClick={() => update(pill.clear)}
              className="inline-flex h-7 items-center gap-1 rounded-full border border-line bg-stone-50 pr-1.5 pl-2.5 text-xs text-stone-700 hover:border-stone-300 hover:text-ink"
              aria-label={`Hapus filter ${pill.label}`}
            >
              {pill.label}
              <Icons.close className="size-3" aria-hidden="true" />
            </button>
          ))}
          {anyActive ? (
            <button type="button" onClick={reset} className="h-7 px-2 text-xs font-medium text-stone-500 underline-offset-4 hover:text-ink hover:underline">
              Reset semua
            </button>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}

/** Pilihan dari daftar {id, name} yang dikirim Laravel. */
export function toOptions<T extends { id: number | string }>(rows: T[] | undefined | null, label: (row: T) => string = (row) => String((row as { name?: string }).name ?? row.id)): Option[] {
  return (rows ?? []).map((row) => ({ value: String(row.id), label: label(row) }));
}

/** Pilihan dari peta {nilai: label} yang dikirim Laravel. */
export function mapOptions(map: Record<string, string> | unknown[] | undefined | null): Option[] {
  if (!map || Array.isArray(map)) return [];
  return Object.entries(map).map(([value, label]) => ({ value, label: String(label) }));
}

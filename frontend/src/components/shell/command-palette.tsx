"use client";

import { keepPreviousData, useQuery } from "@tanstack/react-query";
import { Command } from "cmdk";
import { Dialog } from "radix-ui";
import { useRouter } from "next/navigation";
import { useEffect, useMemo, useState } from "react";
import { Icons, NavIcon } from "@/components/icons";
import { getJson } from "@/lib/api";
import { samePage, type NavRef } from "@/lib/nav-prefs";
import { linkHref } from "@/lib/routes";
import type { NavSection } from "@/lib/types";

/** Jawaban GET /admin/frontend/search (App\Http\Controllers\Frontend\GlobalSearchController). */
export interface SearchResults {
  query: string;
  groups: { key: string; label: string; items: { id: string; title: string; subtitle: string; href: string; icon: string }[] }[];
}

function useDebounced(value: string, delay: number): string {
  const [debounced, setDebounced] = useState(value);
  useEffect(() => {
    const timer = setTimeout(() => setDebounced(value), delay);
    return () => clearTimeout(timer);
  }, [value, delay]);
  return debounced;
}

interface Entry {
  id: string;
  label: string;
  group: string;
  href: string;
  icon: string;
  keywords: string;
  create?: boolean;
}

function entries(sections: NavSection[]): Entry[] {
  const out: Entry[] = [];
  for (const section of sections) {
    const group = section.label ?? "Umum";
    for (const item of section.items) {
      // Tab memakai kata kuncinya sendiri (mis. "lembur" hanya di tab Lembur).
      // Kata kunci menu induk adalah gabungan semua tab, jadi hanya dipakai
      // bila server lama belum mengirim kata kunci per tab.
      const pages = item.tabs.length ? item.tabs.map((t) => ({ ...t, keywords: t.keywords ?? item.keywords })) : [item];
      for (const page of pages) {
        out.push({ id: `p:${page.href}`, label: page.label, group, href: page.href, icon: page.icon, keywords: `${page.keywords ?? ""} ${item.label}` });
        if (page.create) {
          out.push({ id: `c:${page.create}`, label: `Buat ${page.label.toLowerCase()} baru`, group: "Buat baru", href: page.create, icon: "plus", keywords: `tambah baru ${page.label}`, create: true });
        }
      }
    }
  }
  return out;
}

function normalize(text: string): string {
  return ` ${text.toLowerCase().replace(/[^a-z0-9]+/g, " ").trim()} `;
}

/**
 * Penyaring Ctrl K. Bawaan cmdk mencocokkan huruf berurutan di mana saja
 * ("lembur" → "Daftar Pesanan Penjualan" karena kata kuncinya panjang),
 * sehingga halaman yang tidak terkait naik ke atas. Di sini setiap kata yang
 * diketik harus muncul utuh di nama atau kata kunci; awal kata dan nama
 * halaman diberi nilai lebih tinggi. keywords[0] = nama halaman.
 */
export function paletteFilter(value: string, search: string, keywords: string[] = []): number {
  const words = normalize(search).trim().split(" ").filter(Boolean);
  if (!words.length) return 1;
  const label = normalize(keywords[0] ?? value);
  const rest = normalize(`${keywords.slice(1).join(" ")} ${value}`);
  let total = 0;
  for (const word of words) {
    if (label.includes(` ${word}`)) total += 4;
    else if (label.includes(word)) total += 3;
    else if (rest.includes(` ${word}`)) total += 2;
    else if (rest.includes(word)) total += 1;
    else return 0;
  }
  return total / (words.length * 4);
}

const groupClass =
  "[&_[cmdk-group-heading]]:px-2 [&_[cmdk-group-heading]]:pt-2 [&_[cmdk-group-heading]]:pb-1 [&_[cmdk-group-heading]]:text-xs [&_[cmdk-group-heading]]:font-medium [&_[cmdk-group-heading]]:text-stone-500";
const itemClass = "flex cursor-pointer items-center gap-3 rounded-lg px-2.5 py-2 text-sm text-ink data-[selected=true]:bg-stone-100";

/**
 * Pencarian cepat Ctrl/⌘ K: halaman yang terakhir dibuka, semua halaman yang
 * boleh dibuka, pintasan buat baru, dan data (pesanan, barang, dokumen,
 * pemasok, karyawan) langsung dari server.
 */
export function CommandPalette({
  open,
  onOpenChange,
  sections,
  recent = [],
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  sections: NavSection[];
  recent?: NavRef[];
}) {
  const router = useRouter();
  const [search, setSearch] = useState("");
  const term = useDebounced(search.trim(), 250);
  const list = useMemo(() => entries(sections), [sections]);
  // Halaman terakhir yang masih boleh dibuka (modul mati → hilang).
  const recentPages = useMemo(() => recent.filter((r) => list.some((e) => !e.create && samePage(e.href, r.href))), [recent, list]);
  const data = useQuery({
    queryKey: ["global-search", term],
    queryFn: () => getJson<SearchResults>("/admin/frontend/search", { q: term }),
    enabled: open && term.length >= 2,
    placeholderData: keepPreviousData,
    staleTime: 30_000,
  });
  const results = term.length >= 2 ? (data.data?.groups ?? []) : [];
  const groups = useMemo(() => {
    const map = new Map<string, Entry[]>();
    for (const entry of list) {
      map.set(entry.group, [...(map.get(entry.group) ?? []), entry]);
    }
    const created = map.get("Buat baru");
    map.delete("Buat baru");
    if (created) map.set("Buat baru", created);
    return [...map.entries()];
  }, [list]);

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === "k") {
        event.preventDefault();
        onOpenChange(!open);
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open, onOpenChange]);

  const go = (href: string) => {
    onOpenChange(false);
    setSearch("");
    router.push(linkHref(href));
  };

  return (
    <Dialog.Root
      open={open}
      onOpenChange={(next) => {
        if (!next) setSearch("");
        onOpenChange(next);
      }}
    >
      <Dialog.Portal>
        <Dialog.Overlay className="fixed inset-0 z-50 bg-stone-900/30 animate-fade-in" />
        <Dialog.Content aria-describedby={undefined} className="fixed inset-x-3 top-[10dvh] z-50 mx-auto max-w-xl overflow-hidden rounded-2xl border border-line bg-white shadow-2xl animate-fade-in">
          <Dialog.Title className="sr-only">Cari halaman</Dialog.Title>
          <Command label="Cari halaman" loop filter={paletteFilter}>
            <div className="flex items-center gap-2 border-b border-line px-4">
              <Icons.search className="size-4 text-stone-400" aria-hidden="true" />
              <Command.Input
                autoFocus
                value={search}
                onValueChange={setSearch}
                placeholder="Cari menu, nomor resi, SKU, dokumen, karyawan…"
                className="h-12 flex-1 bg-transparent text-[15px] outline-none placeholder:text-stone-400" />
              <kbd className="rounded-md border border-line px-1.5 py-0.5 text-[11px] text-stone-400">Esc</kbd>
            </div>
            <Command.List className="max-h-[60dvh] overflow-y-auto p-2 scrollbar-thin">
              <Command.Empty className="px-3 py-8 text-center text-sm text-stone-500">
                {data.isFetching ? "Mencari…" : search.trim().length >= 2 ? "Tidak ada menu atau data yang cocok." : "Tidak ada menu yang cocok."}
              </Command.Empty>
              {!search && recentPages.length ? (
                <Command.Group heading="Terakhir dibuka" className={groupClass}>
                  {recentPages.map((page) => (
                    <Command.Item key={`r:${page.href}`} value={`terakhir ${page.label} ${page.href}`} onSelect={() => go(page.href)} className={itemClass}>
                      <Icons.history className="size-4 text-stone-400" aria-hidden="true" />
                      <span className="flex-1 truncate">{page.label}</span>
                      {page.group ? <span className="text-xs text-stone-400">{page.group}</span> : null}
                    </Command.Item>
                  ))}
                </Command.Group>
              ) : null}
              {results.map((group) => (
                <Command.Group key={`d:${group.key}`} heading={group.label} className={groupClass}>
                  {group.items.map((item) => (
                    // Hasil server sudah tersaring; kata kunci pencarian ikut
                    // sebagai keywords supaya cmdk tidak menyembunyikannya.
                    <Command.Item key={item.id} value={`data ${item.id}`} keywords={[item.title, search]} onSelect={() => go(item.href)} className={itemClass}>
                      <NavIcon name={item.icon} className="size-4 text-stone-500" />
                      <span className="min-w-0 flex-1">
                        <span className="block truncate font-medium">{item.title}</span>
                        {item.subtitle ? <span className="block truncate text-xs text-stone-500">{item.subtitle}</span> : null}
                      </span>
                    </Command.Item>
                  ))}
                </Command.Group>
              ))}
              {groups.map(([group, items]) => (
                <Command.Group key={group} heading={group} className={groupClass}>
                  {items.map((entry) => (
                    <Command.Item
                      key={entry.id}
                      value={entry.id}
                      keywords={[entry.label, entry.group, entry.keywords]}
                      onSelect={() => go(entry.href)}
                      className={itemClass}
                    >
                      <NavIcon name={entry.icon} className="size-4 text-stone-500" />
                      <span className="flex-1 truncate">{entry.label}</span>
                      {entry.create ? null : <span className="text-xs text-stone-400">{entry.group}</span>}
                    </Command.Item>
                  ))}
                </Command.Group>
              ))}
            </Command.List>
          </Command>
        </Dialog.Content>
      </Dialog.Portal>
    </Dialog.Root>
  );
}

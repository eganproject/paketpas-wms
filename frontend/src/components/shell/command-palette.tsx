"use client";

import { Command } from "cmdk";
import { Dialog } from "radix-ui";
import { useRouter } from "next/navigation";
import { useEffect, useMemo } from "react";
import { Icons, NavIcon } from "@/components/icons";
import { linkHref } from "@/lib/routes";
import type { NavSection } from "@/lib/types";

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
      const pages = item.tabs.length ? item.tabs.map((t) => ({ ...t, keywords: item.keywords })) : [item];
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

/** Pencarian cepat Ctrl/⌘ K: semua halaman yang boleh dibuka + pintasan buat baru. */
export function CommandPalette({ open, onOpenChange, sections }: { open: boolean; onOpenChange: (open: boolean) => void; sections: NavSection[] }) {
  const router = useRouter();
  const list = useMemo(() => entries(sections), [sections]);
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

  const go = (entry: Entry) => {
    onOpenChange(false);
    router.push(linkHref(entry.href));
  };

  return (
    <Dialog.Root open={open} onOpenChange={onOpenChange}>
      <Dialog.Portal>
        <Dialog.Overlay className="fixed inset-0 z-50 bg-stone-900/30 animate-fade-in" />
        <Dialog.Content aria-describedby={undefined} className="fixed inset-x-3 top-[10dvh] z-50 mx-auto max-w-xl overflow-hidden rounded-2xl border border-line bg-white shadow-2xl animate-fade-in">
          <Dialog.Title className="sr-only">Cari halaman</Dialog.Title>
          <Command label="Cari halaman" loop>
            <div className="flex items-center gap-2 border-b border-line px-4">
              <Icons.search className="size-4 text-stone-400" aria-hidden="true" />
              <Command.Input autoFocus placeholder="Cari halaman atau perintah…" className="h-12 flex-1 bg-transparent text-[15px] outline-none placeholder:text-stone-400" />
              <kbd className="rounded-md border border-line px-1.5 py-0.5 text-[11px] text-stone-400">Esc</kbd>
            </div>
            <Command.List className="max-h-[60dvh] overflow-y-auto p-2 scrollbar-thin">
              <Command.Empty className="px-3 py-8 text-center text-sm text-stone-500">Tidak ada halaman yang cocok.</Command.Empty>
              {groups.map(([group, items]) => (
                <Command.Group key={group} heading={group} className="[&_[cmdk-group-heading]]:px-2 [&_[cmdk-group-heading]]:pt-2 [&_[cmdk-group-heading]]:pb-1 [&_[cmdk-group-heading]]:text-xs [&_[cmdk-group-heading]]:font-medium [&_[cmdk-group-heading]]:text-stone-500">
                  {items.map((entry) => (
                    <Command.Item
                      key={entry.id}
                      value={`${entry.label} ${entry.group} ${entry.keywords}`}
                      onSelect={() => go(entry)}
                      className="flex cursor-pointer items-center gap-3 rounded-lg px-2.5 py-2 text-sm text-ink data-[selected=true]:bg-stone-100"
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

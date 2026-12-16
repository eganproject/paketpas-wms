"use client";

import Link from "next/link";
import { useMemo, useState } from "react";
import { Icons, NavIcon } from "@/components/icons";
import { useNavPrefs, samePage, type NavRef } from "@/lib/nav-prefs";
import { linkHref } from "@/lib/routes";
import type { NavItem, NavSection, SessionData } from "@/lib/types";
import { cn } from "@/lib/utils";
import type { ActiveNav } from "./nav-utils";
import { UserMenu } from "./user-menu";

export function Sidebar({
  session,
  active,
  onSearch,
  onNavigate,
}: {
  session: SessionData | undefined;
  active: ActiveNav;
  onSearch: () => void;
  onNavigate?: () => void;
}) {
  // Menu lipat (akordeon): bawaannya hanya kelompok halaman yang sedang
  // dibuka yang terbuka, supaya menu samping pendek dan tidak perlu digulir.
  // Membuka kelompok lain menutup kelompok lain yang dibuka manual; pilihan
  // ini kembali ke bawaan setiap pindah kelompok.
  const activeKey = active.section?.key ?? null;
  const [opened, setOpened] = useState<{ for: string | null; map: Record<string, boolean> }>({ for: activeKey, map: {} });
  const map = opened.for === activeKey ? opened.map : {};
  const prefs = useNavPrefs(session?.user.id);

  const toggle = (key: string, isOpen: boolean) => {
    setOpened({ for: activeKey, map: isOpen ? { ...map, [key]: false } : { ...(activeKey && map[activeKey] === false ? { [activeKey]: false } : {}), [key]: true } });
  };

  // Sematan hanya tampil bila halamannya masih boleh dibuka (modul yang
  // dimatikan atau izin yang dicabut otomatis menghilangkan sematannya).
  const allowed = useMemo(() => {
    const out: NavRef[] = [];
    for (const section of session?.navigation ?? []) {
      for (const item of section.items) {
        for (const page of item.tabs.length ? item.tabs : [item]) {
          out.push({ href: page.href, label: page.label, icon: page.icon, group: section.label });
        }
      }
    }
    return out;
  }, [session?.navigation]);
  const pins = prefs.pins.map((pin) => allowed.find((a) => samePage(a.href, pin.href))).filter((p): p is NavRef => Boolean(p));

  return (
    <div className="flex h-full flex-col bg-canvas">
      {/* Tenant */}
      <div className="flex items-center gap-3 px-4 pt-4 pb-3">
        <img src="/app/paketpas-ikon.svg" alt="" className="size-9 shrink-0 rounded-[10px] border border-line bg-white" />
        <div className="min-w-0">
          <p className="truncate text-[15px] font-semibold leading-tight text-ink">{session?.tenant?.name ?? "Paketpas"}</p>
          <p className="truncate text-xs text-stone-500">Paketpas WMS</p>
        </div>
      </div>

      {/* Cari */}
      <div className="px-3 pb-2">
        <button
          type="button"
          onClick={onSearch}
          className="flex h-10 w-full items-center gap-2 rounded-xl border border-line bg-white px-3 text-sm text-stone-400 shadow-xs transition-colors hover:border-stone-300"
        >
          <Icons.search className="size-4" aria-hidden="true" />
          <span className="flex-1 text-left">Cari atau perintah</span>
          <kbd className="hidden rounded-md border border-line px-1.5 py-0.5 font-sans text-[11px] text-stone-400 sm:inline">Ctrl K</kbd>
        </button>
      </div>

      <nav className="min-h-0 flex-1 overflow-y-auto px-3 pb-3 scrollbar-thin" aria-label="Menu utama">
        {session ? (
          <>
            {pins.length ? <Pinned pins={pins} active={active} onUnpin={prefs.togglePin} onNavigate={onNavigate} /> : null}
            <Sections sections={session.navigation} active={active} opened={map} onToggle={toggle} onNavigate={onNavigate} isPinned={prefs.isPinned} onTogglePin={prefs.togglePin} />
          </>
        ) : (
          <div className="space-y-2 pt-2">
            {Array.from({ length: 9 }).map((_, i) => (
              <div key={i} className="h-8 animate-pulse rounded-lg bg-stone-200/60" />
            ))}
          </div>
        )}
      </nav>

      <div className="border-t border-line p-2">
        <UserMenu session={session} />
      </div>
    </div>
  );
}

function Pinned({ pins, active, onUnpin, onNavigate }: { pins: NavRef[]; active: ActiveNav; onUnpin: (ref: NavRef) => void; onNavigate?: () => void }) {
  const current = active.tab?.href ?? active.item?.href;
  return (
    <div className="mb-4">
      <p className="mb-1 flex items-center gap-1.5 px-2 py-1 text-xs font-medium text-stone-500">
        <Icons.pin className="size-3.5" aria-hidden="true" /> Disematkan
      </p>
      <ul className="space-y-0.5">
        {pins.map((pin) => {
          const isActive = current !== undefined && samePage(current, pin.href);
          return (
            <li key={pin.href} className="group/pin relative">
              <Link
                href={linkHref(pin.href)}
                onClick={onNavigate}
                aria-current={isActive ? "page" : undefined}
                className={cn(
                  "flex h-9 items-center gap-3 rounded-lg px-2.5 pr-9 text-[14px] transition-colors",
                  isActive ? "bg-white font-medium text-ink shadow-[0_1px_2px_rgba(0,0,0,0.06)] ring-1 ring-line" : "text-stone-700 hover:bg-stone-200/50 hover:text-ink",
                )}
              >
                <NavIcon name={pin.icon} className="size-[18px] shrink-0 text-stone-500" />
                <span className="min-w-0 flex-1 truncate">{pin.label}</span>
              </Link>
              <PinButton pinned label={pin.label} onClick={() => onUnpin(pin)} />
            </li>
          );
        })}
      </ul>
    </div>
  );
}

function PinButton({ pinned, label, onClick }: { pinned: boolean; label: string; onClick: () => void }) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-label={pinned ? `Lepas sematan ${label}` : `Sematkan ${label}`}
      title={pinned ? "Lepas sematan" : "Sematkan di atas"}
      className="absolute top-1/2 right-1.5 hidden size-7 -translate-y-1/2 items-center justify-center rounded-md text-stone-400 hover:bg-stone-200 hover:text-ink focus-visible:flex group-hover/pin:flex"
    >
      {pinned ? <Icons.unpin className="size-3.5" /> : <Icons.pin className="size-3.5" />}
    </button>
  );
}

function Sections({
  sections,
  active,
  opened,
  onToggle,
  onNavigate,
  isPinned,
  onTogglePin,
}: {
  sections: NavSection[];
  active: ActiveNav;
  opened: Record<string, boolean>;
  onToggle: (key: string, isOpen: boolean) => void;
  onNavigate?: () => void;
  isPinned: (href: string) => boolean;
  onTogglePin: (ref: NavRef) => void;
}) {
  return (
    <div className="space-y-1">
      {sections.map((section) => {
        const isActiveSection = active.section?.key === section.key;
        // Tanpa pilihan pengguna: hanya kelompok yang sedang dibuka yang terbuka.
        const isOpen = !section.label || (opened[section.key] ?? isActiveSection);
        const listId = `nav-${section.key}`;
        return (
          <div key={section.key}>
            {section.label ? (
              <button
                type="button"
                onClick={() => onToggle(section.key, isOpen)}
                aria-expanded={isOpen}
                aria-controls={listId}
                className={cn(
                  "flex h-9 w-full items-center gap-3 rounded-lg px-2.5 text-[13px] font-semibold transition-colors hover:bg-stone-200/50",
                  isActiveSection ? "text-ink" : "text-stone-600 hover:text-ink",
                )}
              >
                <NavIcon name={section.icon ?? undefined} className="size-[18px] shrink-0 text-stone-500" />
                <span className="flex-1 text-left">{section.label}</span>
                {!isOpen && sectionBadge(section.items) ? (
                  <span className="rounded-md bg-brand-100 px-1.5 py-0.5 text-[11px] font-semibold tabular text-brand-700">{sectionBadge(section.items)}</span>
                ) : null}
                <Icons.chevronDown className={cn("size-3.5 text-stone-400 transition-transform", !isOpen && "-rotate-90")} aria-hidden="true" />
              </button>
            ) : null}
            {isOpen ? (
              <ul id={listId} className={cn("space-y-0.5", section.label && "mb-2 ml-3 border-l border-line pl-2")}>
                {section.items.map((item) => {
                  const isActive = active.item === item;
                  return (
                    <li key={`${item.label}-${item.href}`} className="group/pin relative">
                      <Link
                        href={linkHref(item.href)}
                        onClick={onNavigate}
                        aria-current={isActive ? "page" : undefined}
                        className={cn(
                          "group flex h-9 items-center gap-3 rounded-lg px-2.5 pr-9 text-[14px] transition-colors",
                          isActive ? "bg-white font-medium text-ink shadow-[0_1px_2px_rgba(0,0,0,0.06)] ring-1 ring-line" : "text-stone-700 hover:bg-stone-200/50 hover:text-ink",
                        )}
                      >
                        <NavIcon name={item.icon} className={cn("size-[18px] shrink-0", isActive ? "text-ink" : "text-stone-500 group-hover:text-ink")} />
                        <span className="min-w-0 flex-1 truncate">{item.label}</span>
                        {item.badge ? (
                          <span className="rounded-md bg-brand-100 px-1.5 py-0.5 text-[11px] font-semibold tabular text-brand-700">{item.badge > 999 ? "999+" : item.badge}</span>
                        ) : null}
                      </Link>
                      {section.label ? (
                        <PinButton
                          pinned={isPinned(item.href)}
                          label={item.label}
                          onClick={() => onTogglePin({ href: item.href, label: item.label, icon: item.icon, group: section.label ?? undefined })}
                        />
                      ) : null}
                    </li>
                  );
                })}
              </ul>
            ) : null}
          </div>
        );
      })}
    </div>
  );
}

function sectionBadge(items: NavItem[]): string | null {
  const total = items.reduce((sum, item) => sum + (item.badge ?? 0), 0);
  return total ? (total > 999 ? "999+" : String(total)) : null;
}

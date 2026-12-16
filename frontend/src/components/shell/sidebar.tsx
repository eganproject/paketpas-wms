"use client";

import Link from "next/link";
import { useState } from "react";
import { Icons, NavIcon } from "@/components/icons";
import { linkHref } from "@/lib/routes";
import type { NavSection, SessionData } from "@/lib/types";
import { cn } from "@/lib/utils";
import type { ActiveNav } from "./nav-utils";
import { UserMenu } from "./user-menu";

const STORAGE_KEY = "paketpas.nav.collapsed";

function readCollapsed(): Record<string, boolean> {
  if (typeof window === "undefined") return {};
  try {
    return JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? "{}");
  } catch {
    return {};
  }
}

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
  const [collapsed, setCollapsed] = useState<Record<string, boolean>>(readCollapsed);

  const toggle = (key: string) => {
    setCollapsed((prev) => {
      const next = { ...prev, [key]: !prev[key] };
      window.localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
      return next;
    });
  };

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
          <Sections sections={session.navigation} active={active} collapsed={collapsed} onToggle={toggle} onNavigate={onNavigate} />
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

function Sections({
  sections,
  active,
  collapsed,
  onToggle,
  onNavigate,
}: {
  sections: NavSection[];
  active: ActiveNav;
  collapsed: Record<string, boolean>;
  onToggle: (key: string) => void;
  onNavigate?: () => void;
}) {
  return (
    <div className="space-y-4">
      {sections.map((section) => {
        const isOpen = !section.label || !collapsed[section.key] || active.section?.key === section.key;
        const listId = `nav-${section.key}`;
        return (
          <div key={section.key}>
            {section.label ? (
              <button
                type="button"
                onClick={() => onToggle(section.key)}
                aria-expanded={isOpen}
                aria-controls={listId}
                className="mb-1 flex w-full items-center gap-1 px-2 py-1 text-xs font-medium text-stone-500 hover:text-ink"
              >
                {section.label}
                <Icons.chevronDown className={cn("size-3.5 transition-transform", !isOpen && "-rotate-90")} aria-hidden="true" />
              </button>
            ) : null}
            {isOpen ? (
              <ul id={listId} className="space-y-0.5">
                {section.items.map((item) => {
                  const isActive = active.item === item;
                  return (
                    <li key={`${item.label}-${item.href}`}>
                      <Link
                        href={linkHref(item.href)}
                        onClick={onNavigate}
                        aria-current={isActive ? "page" : undefined}
                        className={cn(
                          "group flex h-9 items-center gap-3 rounded-lg px-2.5 text-[14px] transition-colors",
                          isActive ? "bg-white font-medium text-ink shadow-[0_1px_2px_rgba(0,0,0,0.06)] ring-1 ring-line" : "text-stone-700 hover:bg-stone-200/50 hover:text-ink",
                        )}
                      >
                        <NavIcon name={item.icon} className={cn("size-[18px] shrink-0", isActive ? "text-ink" : "text-stone-500 group-hover:text-ink")} />
                        <span className="min-w-0 flex-1 truncate">{item.label}</span>
                        {item.badge ? (
                          <span className="rounded-md bg-brand-100 px-1.5 py-0.5 text-[11px] font-semibold tabular text-brand-700">{item.badge > 999 ? "999+" : item.badge}</span>
                        ) : null}
                      </Link>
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

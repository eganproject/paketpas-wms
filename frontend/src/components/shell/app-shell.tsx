"use client";

import { Dialog } from "radix-ui";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { Suspense, useEffect, useState, type ReactNode } from "react";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { ConfirmProvider } from "@/components/ui/confirm";
import { onApiError } from "@/lib/api";
import { useNavPrefs } from "@/lib/nav-prefs";
import { APP_BASE } from "@/lib/routes";
import { BillingBanner } from "./billing-banner";
import { CommandPalette } from "./command-palette";
import { findActive } from "./nav-utils";
import { PageTabs } from "./page-tabs";
import { Sidebar } from "./sidebar";

/**
 * Sesi habis: buka ulang alamat yang sama. Laravel (middleware auth di /app)
 * mengarahkan ke halaman masuk lalu kembali ke sini setelah masuk.
 */
function goToLogin() {
  if (process.env.NODE_ENV === "development") {
    window.location.assign("/login");
  } else {
    window.location.assign(`${window.location.pathname}${window.location.search}`);
  }
}

/**
 * Kerangka semua halaman: sidebar terang di kiri (laci di HP), pencarian
 * Ctrl K, banner langganan, tab halaman, lalu isi halaman.
 */
export function AppShell({ children }: { children: ReactNode }) {
  const { session, error } = useSession();
  const pathname = usePathname();
  const currentAppPath = pathname === "/" ? APP_BASE : `${APP_BASE}${pathname}`;
  const [searchOpen, setSearchOpen] = useState(false);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [forcedReadOnly, setForcedReadOnly] = useState(false);

  const active = findActive(session?.navigation ?? [], currentAppPath);
  const prefs = useNavPrefs(session?.user.id);
  const { remember } = prefs;

  useEffect(
    () =>
      onApiError((apiError) => {
        if (apiError.status === 401) goToLogin();
        if (apiError.status === 423) setForcedReadOnly(true);
      }),
    [],
  );

  useEffect(() => {
    if ((error as { status?: number } | null)?.status === 401) goToLogin();
  }, [error]);

  // Judul tab browser mengikuti menu yang terbuka.
  useEffect(() => {
    const label = active.tab?.label ?? active.item?.label;
    document.title = label ? `${label} · Paketpas` : "Paketpas";
  }, [active.item, active.tab]);

  // Riwayat halaman untuk "Terakhir dibuka" di pencarian cepat.
  const page = active.tab ?? active.item;
  const sectionLabel = active.section?.label ?? null;
  useEffect(() => {
    if (page && page.href) remember({ href: page.href, label: page.label, icon: page.icon, group: sectionLabel });
  }, [page, sectionLabel, remember]);

  return (
    <ConfirmProvider>
      <a href="#isi" className="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-50 focus:rounded-lg focus:bg-ink focus:px-3 focus:py-2 focus:text-white">
        Lompat ke isi
      </a>
      <div className="min-h-dvh bg-white">
        {/* Sidebar desktop */}
        <aside className="fixed inset-y-0 left-0 z-30 hidden w-[272px] border-r border-line lg:block">
          <Suspense>
            <Sidebar session={session} active={active} onSearch={() => setSearchOpen(true)} />
          </Suspense>
        </aside>

        {/* Bilah atas HP & tablet */}
        <header className="sticky top-0 z-30 flex h-14 items-center gap-2 border-b border-line bg-white/90 px-3 backdrop-blur lg:hidden">
          <button type="button" onClick={() => setDrawerOpen(true)} className="inline-flex size-10 items-center justify-center rounded-lg hover:bg-stone-100" aria-label="Buka menu">
            <Icons.menu className="size-5" />
          </button>
          <Link href="/" className="flex min-w-0 flex-1 items-center gap-2">
            <img src="/app/paketpas-ikon.svg" alt="" className="size-7 rounded-lg border border-line" />
            <span className="truncate text-sm font-semibold">{active.tab?.label ?? active.item?.label ?? session?.tenant?.name ?? "Paketpas"}</span>
          </Link>
          <button type="button" onClick={() => setSearchOpen(true)} className="inline-flex size-10 items-center justify-center rounded-lg hover:bg-stone-100" aria-label="Cari halaman">
            <Icons.search className="size-5" />
          </button>
        </header>

        <Dialog.Root open={drawerOpen} onOpenChange={setDrawerOpen}>
          <Dialog.Portal>
            <Dialog.Overlay className="fixed inset-0 z-40 bg-stone-900/30 animate-fade-in lg:hidden" />
            <Dialog.Content aria-describedby={undefined} className="fixed inset-y-0 left-0 z-50 w-[min(300px,86vw)] shadow-2xl outline-none animate-fade-in lg:hidden">
              <Dialog.Title className="sr-only">Menu</Dialog.Title>
              <Suspense>
                <Sidebar
                  session={session}
                  active={active}
                  onSearch={() => {
                    setDrawerOpen(false);
                    setSearchOpen(true);
                  }}
                  onNavigate={() => setDrawerOpen(false)}
                />
              </Suspense>
            </Dialog.Content>
          </Dialog.Portal>
        </Dialog.Root>

        <main id="isi" className="lg:pl-[272px]">
          <div className="mx-auto w-full max-w-[1400px] px-4 py-5 sm:px-6 lg:px-10 lg:py-8">
            <BillingBanner session={session} forcedReadOnly={forcedReadOnly} />
            <PageTabs active={active} currentAppPath={currentAppPath} />
            <Suspense>{children}</Suspense>
          </div>
        </main>
      </div>
      <CommandPalette open={searchOpen} onOpenChange={setSearchOpen} sections={session?.navigation ?? []} recent={prefs.recent} />
    </ConfirmProvider>
  );
}

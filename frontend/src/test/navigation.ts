/**
 * Pengganti next/navigation untuk tes (vitest.setup.ts memasangnya).
 * Alamat bisa diatur per tes dengan setLocation("/products?buka=5").
 */
import { useSyncExternalStore } from "react";
import { vi } from "vitest";

let pathname = "/";
let search = new URLSearchParams();
let version = 0;
const listeners = new Set<() => void>();

export const router = {
  push: vi.fn((href: string) => setLocation(href)),
  replace: vi.fn((href: string) => setLocation(href)),
  back: vi.fn(),
  forward: vi.fn(),
  refresh: vi.fn(),
  prefetch: vi.fn(),
};

export function setLocation(href: string) {
  const url = new URL(href, "http://paketpas.local");
  pathname = url.pathname.replace(/^\/app(?=\/|$)/, "") || "/";
  search = url.searchParams;
  version += 1;
  listeners.forEach((l) => l());
}

export function resetNavigation() {
  setLocation("/");
  Object.values(router).forEach((fn) => fn.mockClear());
}

export function currentLocation() {
  const qs = search.toString();
  return `${pathname}${qs ? `?${qs}` : ""}`;
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

/** Komponen ikut dirender ulang saat alamat berubah, seperti di Next.js. */
function useLocationVersion() {
  return useSyncExternalStore(subscribe, () => version, () => version);
}

const cache = new Map<number, URLSearchParams>();

export const navigationMock = {
  useRouter: () => router,
  usePathname: () => {
    useLocationVersion();
    return pathname;
  },
  useSearchParams: () => {
    const v = useLocationVersion();
    if (!cache.has(v)) cache.set(v, new URLSearchParams(search));
    return cache.get(v) as URLSearchParams;
  },
  useParams: () => ({}),
  redirect: vi.fn(),
  notFound: vi.fn(),
};

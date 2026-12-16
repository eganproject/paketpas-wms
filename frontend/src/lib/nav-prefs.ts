"use client";

import { useCallback, useSyncExternalStore } from "react";

/**
 * Preferensi menu per pengguna, disimpan di peramban (localStorage):
 *  - pins: halaman yang disematkan di atas menu samping.
 *  - recent: halaman yang terakhir dibuka, untuk pencarian cepat (Ctrl K).
 *
 * Disimpan per id pengguna supaya dua akun di satu komputer gudang tidak
 * saling bercampur. Tidak ada data bisnis di sini, hanya alamat dan judul.
 */

export interface NavRef {
  href: string;
  label: string;
  icon: string;
  group?: string | null;
}

interface Prefs {
  pins: NavRef[];
  recent: NavRef[];
}

const EMPTY: Prefs = { pins: [], recent: [] };
const MAX_PINS = 8;
const MAX_RECENT = 6;
const listeners = new Set<() => void>();
const cache = new Map<string, Prefs>();

function key(userId: number | string | undefined): string {
  return `paketpas.nav.prefs.${userId ?? "anon"}`;
}

function read(userId: number | string | undefined): Prefs {
  const k = key(userId);
  const cached = cache.get(k);
  if (cached) return cached;
  let value = EMPTY;
  if (typeof window !== "undefined") {
    try {
      const parsed = JSON.parse(window.localStorage.getItem(k) ?? "null") as Partial<Prefs> | null;
      if (parsed) value = { pins: Array.isArray(parsed.pins) ? parsed.pins : [], recent: Array.isArray(parsed.recent) ? parsed.recent : [] };
    } catch {
      value = EMPTY;
    }
  }
  cache.set(k, value);
  return value;
}

function write(userId: number | string | undefined, next: Prefs) {
  const k = key(userId);
  cache.set(k, next);
  try {
    window.localStorage.setItem(k, JSON.stringify(next));
  } catch {
    // Penyimpanan penuh atau mode privat: tetap berlaku sampai halaman ditutup.
  }
  listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  const onStorage = (event: StorageEvent) => {
    if (event.key?.startsWith("paketpas.nav.prefs.")) {
      cache.delete(event.key);
      listener();
    }
  };
  window.addEventListener("storage", onStorage);
  return () => {
    listeners.delete(listener);
    window.removeEventListener("storage", onStorage);
  };
}

/** Alamat tanpa ?query, untuk membandingkan dua halaman. */
export function samePage(a: string, b: string): boolean {
  return a.split("?")[0] === b.split("?")[0];
}

export function useNavPrefs(userId: number | string | undefined) {
  const prefs = useSyncExternalStore(
    subscribe,
    () => read(userId),
    () => EMPTY,
  );

  const isPinned = useCallback((href: string) => prefs.pins.some((p) => samePage(p.href, href)), [prefs.pins]);

  const togglePin = useCallback(
    (ref: NavRef) => {
      const current = read(userId);
      const pinned = current.pins.some((p) => samePage(p.href, ref.href));
      const pins = pinned ? current.pins.filter((p) => !samePage(p.href, ref.href)) : [...current.pins, ref].slice(-MAX_PINS);
      write(userId, { ...current, pins });
    },
    [userId],
  );

  const remember = useCallback(
    (ref: NavRef) => {
      const current = read(userId);
      if (current.recent[0] && samePage(current.recent[0].href, ref.href)) return;
      const recent = [ref, ...current.recent.filter((r) => !samePage(r.href, ref.href))].slice(0, MAX_RECENT);
      write(userId, { ...current, recent });
    },
    [userId],
  );

  return { pins: prefs.pins, recent: prefs.recent, isPinned, togglePin, remember };
}

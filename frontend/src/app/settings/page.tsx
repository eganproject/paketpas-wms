"use client";

import { useMemo, useState } from "react";
import { Icons } from "@/components/icons";
import { ModuleSettingsCard, SettingChanges, type ModuleData, type SettingChange } from "@/components/settings/module-settings";
import { Card } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { SearchInput } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Select } from "@/components/ui/select";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { cn } from "@/lib/utils";

interface SettingsIndex {
  modules: ModuleData[];
  changes: SettingChange[];
}

/** Penanda tab Riwayat Perubahan di ?modul=. */
const HISTORY = "riwayat";

/**
 * Pengaturan Modul: daftar modul di kiri, satu modul tampil di kanan
 * (?modul=<kunci>). Dulu semua modul bertumpuk dalam satu halaman sehingga
 * harus digulir jauh; sekarang setiap modul bisa dibuka langsung, dan kotak
 * cari menemukan setelan di modul mana pun.
 */
export default function ModuleSettingsPage() {
  const { data, error, refetch, isLoading } = useAdminPage<SettingsIndex>("/admin/settings");
  const { get, update } = useQueryState();
  const [search, setSearch] = useState("");
  const term = search.trim().toLowerCase();

  const modules = useMemo(() => data?.modules ?? [], [data?.modules]);
  // Pencarian menyaring setelan di semua modul, bukan hanya yang terbuka.
  const matches = useMemo(() => {
    if (!term) return null;
    return modules
      .map((module) => ({
        ...module,
        settings: module.settings.filter((s) => [s.label, s.help, s.section, module.label].some((text) => text?.toLowerCase().includes(term))),
      }))
      .filter((module) => module.settings.length > 0);
  }, [modules, term]);

  const requested = get("modul");
  const current = requested === HISTORY ? null : (modules.find((m) => m.key === requested) ?? modules[0]);
  const showHistory = requested === HISTORY;
  const changeCount = (key: string) => (data?.changes ?? []).filter((c) => c.module === key).length;

  return (
    <div className="space-y-5">
      <PageHeader
        title="Pengaturan Modul"
        summary="Atur sendiri cara kerja setiap modul yang aktif di paket Anda. Perubahan langsung berlaku untuk semua pengguna."
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : !modules.length ? (
        <Card>
          <EmptyState title="Belum ada pengaturan" description="Tidak ada modul yang bisa diatur untuk akun Anda." />
        </Card>
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[240px_minmax(0,1fr)]">
          <aside className="space-y-3 lg:sticky lg:top-6 lg:self-start">
            <SearchInput value={search} onChange={setSearch} placeholder="Cari setelan…" />
            {/* HP: pilihan modul berupa daftar pilih supaya isi langsung terlihat. */}
            <div className="lg:hidden">
              <Select
                aria-label="Modul"
                value={showHistory ? HISTORY : (current?.key ?? "")}
                onChange={(e) => update({ modul: e.target.value }, { resetPage: false })}
                options={[...modules.map((m) => ({ value: m.key, label: `${m.label} (${m.settings.length})` })), { value: HISTORY, label: "Riwayat perubahan" }]}
              />
            </div>
            <nav aria-label="Modul" className="hidden lg:block">
              <ul className="space-y-0.5">
                {modules.map((module) => {
                  const active = !term && !showHistory && current?.key === module.key;
                  return (
                    <li key={module.key}>
                      <button
                        type="button"
                        onClick={() => {
                          setSearch("");
                          update({ modul: module.key }, { resetPage: false });
                        }}
                        aria-current={active ? "page" : undefined}
                        className={cn(
                          "flex h-9 w-full items-center gap-2 rounded-lg px-3 text-left text-sm transition-colors",
                          active ? "bg-stone-100 font-medium text-ink" : "text-stone-600 hover:bg-stone-50 hover:text-ink",
                        )}
                      >
                        <span className="min-w-0 flex-1 truncate">{module.label}</span>
                        <span className="text-xs tabular text-stone-400">{module.settings.length}</span>
                      </button>
                    </li>
                  );
                })}
                <li className="mt-2 border-t border-line pt-2">
                  <button
                    type="button"
                    onClick={() => update({ modul: HISTORY }, { resetPage: false })}
                    aria-current={showHistory ? "page" : undefined}
                    className={cn(
                      "flex h-9 w-full items-center gap-2 rounded-lg px-3 text-left text-sm transition-colors",
                      showHistory ? "bg-stone-100 font-medium text-ink" : "text-stone-600 hover:bg-stone-50 hover:text-ink",
                    )}
                  >
                    <Icons.history className="size-4" aria-hidden="true" />
                    <span className="flex-1">Riwayat perubahan</span>
                    <span className="text-xs tabular text-stone-400">{data.changes.length}</span>
                  </button>
                </li>
              </ul>
            </nav>
          </aside>

          <div className="min-w-0 space-y-5">
            {matches ? (
              matches.length ? (
                matches.map((module) => (
                  // Hasil cari: hanya setelan yang cocok; simpan tetap per modul.
                  <ModuleSettingsCard key={`cari-${module.key}-${term}`} module={module} />
                ))
              ) : (
                <Card>
                  <EmptyState title="Setelan tidak ditemukan" description="Coba kata lain, misalnya batas kirim, selfie, atau persetujuan." />
                </Card>
              )
            ) : showHistory ? (
              data.changes.length ? (
                <SettingChanges changes={data.changes} />
              ) : (
                <Card>
                  <EmptyState title="Belum ada perubahan" description="Setiap perubahan setelan tercatat di sini beserta siapa yang mengubahnya." />
                </Card>
              )
            ) : current ? (
              <>
                <ModuleSettingsCard key={`${current.key}-${JSON.stringify(current.settings.map((s) => s.value))}`} module={current} />
                {changeCount(current.key) ? (
                  <button type="button" onClick={() => update({ modul: HISTORY }, { resetPage: false })} className="text-xs font-medium text-stone-500 underline-offset-4 hover:text-ink hover:underline">
                    {changeCount(current.key)} perubahan terakhir di modul ini · lihat riwayat
                  </button>
                ) : null}
              </>
            ) : null}
          </div>
        </div>
      )}
    </div>
  );
}

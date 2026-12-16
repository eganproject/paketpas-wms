"use client";

import { useMemo, useState } from "react";
import { Icons } from "@/components/icons";
import type { PermissionData } from "@/components/users/shared";
import { Badge, type BadgeTone } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { SearchInput } from "@/components/ui/filters";
import { useAdminAction } from "@/hooks/use-admin-action";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

export const ACTION_LABELS: Record<string, [string, BadgeTone]> = {
  view: ["Lihat", "neutral"],
  create: ["Tambah", "info"],
  update: ["Ubah", "info"],
  delete: ["Hapus", "danger"],
  approve: ["Setujui", "success"],
  post: ["Posting", "success"],
  cancel: ["Batalkan", "danger"],
  export: ["Unduh", "neutral"],
  import: ["Impor", "info"],
  scan: ["Scan", "info"],
};

export function actionLabel(slug: string): [string, BadgeTone] {
  return ACTION_LABELS[slug.split(".").pop() ?? ""] ?? ["Akses", "neutral"];
}

interface Props {
  role: { id: number; name: string; job_positions?: { id: number; name: string }[] };
  groups: Record<string, PermissionData[]>;
  assigned: number[];
  grantable: number[] | null;
  canEdit: boolean;
}

function joinNames(names: string[]): string {
  if (names.length <= 1) return names.join("");
  return `${names.slice(0, -1).join(", ")} dan ${names[names.length - 1]}`;
}

export function PermissionEditor({ role, groups, assigned, grantable, canEdit }: Props) {
  const original = useMemo(() => assigned.map(Number), [assigned]);
  const [selected, setSelected] = useState<number[]>(original);
  const [search, setSearch] = useState("");
  const [open, setOpen] = useState<Record<string, boolean>>({});
  const action = useAdminAction({ followRedirect: false });
  const entries = Object.entries(groups);
  const total = entries.reduce((sum, [, permissions]) => sum + permissions.length, 0);
  const term = search.trim().toLowerCase();
  const matches = (text: string) => term === "" || text.toLowerCase().includes(term);
  const allowed = (id: number) => grantable === null || grantable.includes(id);
  const has = (id: number) => selected.includes(id);
  const toggle = (id: number) => {
    if (!canEdit || !allowed(id)) return;
    setSelected((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]));
  };
  const toggleGroup = (ids: number[]) => {
    const editable = ids.filter(allowed);
    const all = editable.every(has);
    setSelected((current) => (all ? current.filter((id) => !editable.includes(id)) : [...new Set([...current, ...editable])]));
  };
  const isOpen = (name: string) => term !== "" || (open[name] ?? false);
  const setAll = (value: boolean) => setOpen(Object.fromEntries(entries.map(([name]) => [name, value])));
  const changes = selected.filter((id) => !original.includes(id)).length + original.filter((id) => !selected.includes(id)).length;
  const positions = (role.job_positions ?? []).map((p) => p.name);

  const save = () => action.mutate({ method: "PUT", path: "/admin/permissions", body: { role_id: role.id, permissions: selected } });

  return (
    <div>
      <div className="rounded-2xl border border-line bg-white">
        <div className="border-b border-line px-5 py-4 sm:px-6">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div>
              <h2 className="text-base font-semibold text-ink">{role.name}</h2>
              <p className="mt-0.5 text-sm text-stone-500">
                {formatNumber(selected.length)} dari {formatNumber(total)} akses aktif
                {positions.length ? ` · dipakai jabatan ${joinNames(positions)}` : ""}
              </p>
              <div className="mt-2 h-1.5 w-48 max-w-full overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
                <div className="h-full rounded-full bg-ink" style={{ width: `${total ? (selected.length / total) * 100 : 0}%` }} />
              </div>
            </div>
            <div className="flex gap-1">
              <Button type="button" variant="ghost" size="sm" onClick={() => setAll(true)}>
                Buka semua
              </Button>
              <Button type="button" variant="ghost" size="sm" onClick={() => setAll(false)}>
                Tutup semua
              </Button>
            </div>
          </div>
          <SearchInput value={search} onChange={setSearch} placeholder="Cari menu atau aksi, misalnya: barang, hapus, laporan..." className="mt-3" />
          {grantable !== null ? (
            <p className="mt-2 flex items-start gap-1.5 text-xs text-stone-500">
              <Icons.info className="mt-px size-3.5 shrink-0" aria-hidden="true" />
              Akses yang abu-abu tidak Anda miliki sendiri, jadi tidak bisa Anda berikan.
            </p>
          ) : null}
        </div>

        <div className="divide-y divide-line">
          {entries.map(([group, permissions]) => {
            if (!matches(`${group} ${permissions.map((p) => p.name).join(" ")}`)) return null;
            const ids = permissions.map((p) => p.id);
            const count = ids.filter(has).length;
            const expanded = isOpen(group);
            const editable = ids.filter(allowed);
            const panelId = `group-${group.replace(/\W+/g, "-")}`;
            return (
              <section key={group}>
                <div className="flex items-center gap-3 px-5 py-3 sm:px-6">
                  <button
                    type="button"
                    aria-expanded={expanded}
                    aria-controls={panelId}
                    onClick={() => setOpen((o) => ({ ...o, [group]: !expanded }))}
                    className="flex min-w-0 flex-1 items-center gap-2 text-left"
                  >
                    <Icons.chevronRight className={cn("size-4 shrink-0 text-stone-400 transition", expanded && "rotate-90")} aria-hidden="true" />
                    <span className="truncate text-sm font-semibold text-ink">{group}</span>
                    <span
                      className={cn(
                        "shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold",
                        count === 0 ? "bg-stone-100 text-stone-500" : count === ids.length ? "bg-emerald-50 text-emerald-700" : "bg-amber-50 text-amber-700",
                      )}
                    >
                      {count}/{ids.length}
                    </span>
                  </button>
                  {canEdit ? (
                    <Button type="button" variant="ghost" size="sm" onClick={() => toggleGroup(ids)}>
                      {editable.length > 0 && editable.every(has) ? "Kosongkan" : "Pilih semua"}
                    </Button>
                  ) : null}
                </div>
                {expanded ? (
                  <div id={panelId} className="grid grid-cols-1 gap-2 px-5 pb-4 sm:grid-cols-2 sm:px-6">
                    {permissions.map((permission) => {
                      const [label, tone] = actionLabel(permission.slug);
                      if (!matches(`${group} ${permission.name} ${label}`)) return null;
                      const enabled = canEdit && allowed(permission.id);
                      return (
                        <label
                          key={permission.id}
                          title={permission.slug}
                          className={cn(
                            "flex items-center gap-3 rounded-xl border p-3 transition",
                            has(permission.id) ? "border-ink bg-stone-50/70" : "border-line",
                            enabled ? "cursor-pointer hover:bg-stone-50" : "cursor-not-allowed opacity-50",
                          )}
                        >
                          <input
                            type="checkbox"
                            className="size-4 shrink-0 accent-ink"
                            checked={has(permission.id)}
                            disabled={!enabled}
                            onChange={() => toggle(permission.id)}
                          />
                          <span className="min-w-0 flex-1 text-sm text-ink">{permission.name}</span>
                          <Badge tone={tone}>{label}</Badge>
                        </label>
                      );
                    })}
                  </div>
                ) : null}
              </section>
            );
          })}
        </div>
      </div>

      {canEdit ? (
        <div className="sticky bottom-4 z-20 mt-4 flex flex-col gap-3 rounded-2xl border border-line bg-white/95 px-5 py-3 shadow-lg backdrop-blur sm:flex-row sm:items-center sm:justify-between">
          <p className={cn("text-sm", changes ? "font-medium text-amber-700" : "text-stone-500")} aria-live="polite">
            {changes ? `${changes} perubahan belum disimpan` : "Tidak ada perubahan"}
          </p>
          <div className="flex gap-2">
            <Button type="button" variant="secondary" disabled={!changes} onClick={() => setSelected(original)}>
              Batal
            </Button>
            <Button type="button" disabled={!changes} loading={action.isPending} onClick={save}>
              <Icons.check /> Simpan hak akses {role.name}
            </Button>
          </div>
        </div>
      ) : null}
    </div>
  );
}

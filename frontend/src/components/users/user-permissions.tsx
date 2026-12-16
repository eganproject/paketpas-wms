"use client";

import { useMemo, useState } from "react";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { PermissionData } from "./shared";

export interface PermissionOverrideData {
  permissionGroups: Record<string, PermissionData[]>;
  rolePermissionIds: number[];
  overrides: Array<{ permission_id: number; allowed: boolean }>;
  canManagePermissions: boolean;
  /** null = super admin, boleh semua. */
  grantablePermissionIds: number[] | null;
}

type Choice = "role" | "allow" | "deny";

const CHOICES: Array<{ value: Choice; label: string }> = [
  { value: "role", label: "Ikut peran" },
  { value: "allow", label: "Izinkan" },
  { value: "deny", label: "Cabut" },
];

/**
 * Hak akses khusus satu pengguna di atas perannya: menambah izin yang
 * perannya tidak punya, atau mencabut izin perannya. Contoh: staf A boleh
 * mengatur harga, staf B tidak boleh melihat HPP walau perannya boleh.
 */
export function UserPermissionOverrides({ userId, data }: { userId: number; data: PermissionOverrideData }) {
  const initial = useMemo(
    () => Object.fromEntries(data.overrides.map((o) => [o.permission_id, o.allowed ? "allow" : "deny"])) as Record<number, Choice>,
    [data.overrides],
  );
  const [choices, setChoices] = useState<Record<number, Choice>>(initial);
  const [search, setSearch] = useState("");
  const action = useAdminAction({ followRedirect: false });
  const fromRole = new Set(data.rolePermissionIds.map(Number));
  const grantable = data.grantablePermissionIds ? new Set(data.grantablePermissionIds.map(Number)) : null;
  const term = search.trim().toLowerCase();

  const choiceOf = (id: number): Choice => choices[id] ?? "role";
  const effective = (id: number) => (choiceOf(id) === "allow" ? true : choiceOf(id) === "deny" ? false : fromRole.has(id));
  const overrideCount = Object.values(choices).filter((c) => c !== "role").length;
  const dirty = JSON.stringify(Object.entries(choices).filter(([, c]) => c !== "role").sort()) !== JSON.stringify(Object.entries(initial).sort());

  const save = () => {
    const overrides = Object.entries(choices)
      .filter(([, choice]) => choice !== "role")
      .map(([id, choice]) => ({ permission_id: Number(id), allowed: choice === "allow" }));
    action.mutate({ method: "PUT", path: `/admin/users/${userId}/permissions`, body: { overrides } });
  };

  const groups = Object.entries(data.permissionGroups)
    .map(([group, permissions]) => [
      group,
      permissions.filter((p) => !term || `${p.name} ${p.slug} ${group}`.toLowerCase().includes(term)),
    ] as const)
    .filter(([, permissions]) => permissions.length);

  return (
    <Card>
      <CardHeader
        title="Hak Akses Khusus Pengguna Ini"
        description={`Tambah atau cabut izin di luar perannya. ${formatNumber(overrideCount)} pengecualian aktif.`}
        action={
          <Button type="button" onClick={save} loading={action.isPending} disabled={!dirty}>
            <Icons.check /> Simpan Hak Akses
          </Button>
        }
      />
      <CardBody className="space-y-4">
        <Input value={search} placeholder="Cari izin, mis. harga, HPP, hapus…" onChange={(e) => setSearch(e.target.value)} aria-label="Cari izin" />
        <div className="divide-y divide-line rounded-xl border border-line">
          {groups.map(([group, permissions]) => {
            const changed = permissions.filter((p) => choiceOf(p.id) !== "role").length;
            return (
              <details key={group} open={Boolean(term) || changed > 0} className="group">
                <summary className="flex cursor-pointer items-center gap-2 px-4 py-3 text-sm font-semibold text-ink">
                  <Icons.chevronRight className="size-4 text-stone-400 transition group-open:rotate-90" aria-hidden="true" />
                  {group}
                  {changed ? <Badge tone="warning">{formatNumber(changed)} khusus</Badge> : null}
                </summary>
                <ul className="space-y-2 px-4 pb-4">
                  {permissions.map((permission) => {
                    const locked = grantable !== null && !grantable.has(permission.id);
                    return (
                      <li key={permission.id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-line p-2.5">
                        <span className="min-w-0">
                          <span className="block text-sm font-medium text-ink">{permission.name}</span>
                          <span className="block text-[11px] text-stone-400">
                            <span className="font-mono">{permission.slug}</span> · Peran: {fromRole.has(permission.id) ? "ya" : "tidak"} · Hasil:{" "}
                            <span className={cn("font-semibold", effective(permission.id) ? "text-emerald-700" : "text-red-600")}>
                              {effective(permission.id) ? "boleh" : "tidak boleh"}
                            </span>
                          </span>
                        </span>
                        <div role="radiogroup" aria-label={`Hak akses ${permission.name}`} className="flex rounded-lg bg-stone-100 p-0.5">
                          {CHOICES.map((choice) => (
                            <button
                              key={choice.value}
                              type="button"
                              role="radio"
                              aria-checked={choiceOf(permission.id) === choice.value}
                              disabled={locked || action.isPending}
                              title={locked ? "Anda tidak memiliki izin ini, jadi tidak bisa mengaturnya." : undefined}
                              onClick={() => setChoices((current) => ({ ...current, [permission.id]: choice.value }))}
                              className={cn(
                                "rounded-md px-2.5 py-1 text-xs font-medium text-stone-600 transition disabled:cursor-not-allowed disabled:opacity-50",
                                choiceOf(permission.id) === choice.value && "bg-white text-ink shadow-sm",
                              )}
                            >
                              {choice.label}
                            </button>
                          ))}
                        </div>
                      </li>
                    );
                  })}
                </ul>
              </details>
            );
          })}
        </div>
      </CardBody>
    </Card>
  );
}

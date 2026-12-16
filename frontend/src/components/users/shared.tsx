"use client";

import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { cn } from "@/lib/utils";

export interface PermissionData {
  id: number;
  name: string;
  slug: string;
  group: string | null;
  description?: string | null;
}

export interface RoleData {
  id: number;
  name: string;
  slug: string;
  description: string | null;
  is_super_admin: boolean;
  permissions?: PermissionData[];
  users_count?: number;
  permissions_count?: number;
}

export interface UserData {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  role_id: number | null;
  is_active: boolean;
  last_login_at: string | null;
  created_at: string;
  updated_at?: string;
  initials: string | null;
  role?: RoleData | null;
}

export function Avatar({ initials, size = "sm", className }: { initials: string | null | undefined; size?: "sm" | "md" | "xl"; className?: string }) {
  return (
    <span
      aria-hidden="true"
      className={cn(
        "inline-flex shrink-0 items-center justify-center rounded-full bg-stone-100 font-semibold text-stone-700",
        { sm: "size-8 text-xs", md: "size-10 text-sm", xl: "size-20 text-2xl" }[size],
        className,
      )}
    >
      {initials || "?"}
    </span>
  );
}

export function RoleBadge({ role }: { role: Pick<RoleData, "name" | "is_super_admin"> | null | undefined }) {
  if (!role) return <span className="text-xs text-stone-300">—</span>;
  return (
    <Badge tone={role.is_super_admin ? "dark" : "neutral"}>
      <Icons.shield className="size-3" aria-hidden="true" />
      {role.name}
    </Badge>
  );
}

export function ActiveBadge({ active }: { active: boolean }) {
  return (
    <Badge tone={active ? "success" : "danger"}>
      {active ? <Icons.circleCheck className="size-3" aria-hidden="true" /> : <Icons.circleX className="size-3" aria-hidden="true" />}
      {active ? "Aktif" : "Nonaktif"}
    </Badge>
  );
}

/** Kemampuan peran dalam bahasa manusia, sama seperti kartu peran di Blade. */
export function roleAbilities(role: RoleData): string[] {
  const slugs = (role.permissions ?? []).map((p) => p.slug);
  return [
    role.is_super_admin || slugs.some((s) => s.endsWith(".create")) ? "Input data" : null,
    role.is_super_admin || slugs.some((s) => s.endsWith(".approve")) ? "Menyetujui" : null,
    role.is_super_admin || slugs.includes("users.create") ? "Kelola pengguna" : null,
  ].filter((x): x is string => x !== null);
}

/** Kelompokkan izin per grup, urutan pertama kali muncul. */
export function groupPermissions(permissions: PermissionData[]): Array<[string, PermissionData[]]> {
  const groups = new Map<string, PermissionData[]>();
  for (const permission of permissions) {
    const key = permission.group ?? "";
    groups.set(key, [...(groups.get(key) ?? []), permission]);
  }
  return [...groups.entries()];
}

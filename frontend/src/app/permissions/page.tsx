"use client";

import Link from "next/link";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { PermissionEditor } from "@/components/permissions/permission-editor";
import type { PermissionData } from "@/components/users/shared";
import { Badge } from "@/components/ui/badge";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

interface PermissionRole {
  id: number;
  name: string;
  is_super_admin: boolean;
  users_count: number;
  permissions: { id: number }[];
  job_positions: { id: number; name: string }[];
}

interface PermissionsIndex {
  roles: PermissionRole[];
  role: PermissionRole | null;
  permissionGroups: Record<string, PermissionData[]>;
  assigned: number[];
  grantable: number[] | null;
}

export default function PermissionsPage() {
  const { query, update } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<PermissionsIndex>("/admin/permissions", query);
  const role = data?.role ?? null;
  const canEdit = can("permissions.update") && Boolean(role) && !role?.is_super_admin;

  return (
    <div className="space-y-5">
      <PageHeader title="Hak Akses" summary="Pilih peran di kiri, lalu centang menu dan aksi yang boleh dipakai. Jabatan mengikuti peran bawaannya." />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : (
        <div className="grid grid-cols-1 gap-5 lg:grid-cols-[300px_minmax(0,1fr)]">
          <nav aria-label="Pilih peran" className="lg:sticky lg:top-4 lg:self-start">
            <p className="mb-2 px-1 text-xs font-semibold tracking-wide text-stone-400 uppercase">Pilih peran</p>
            <ul className="flex gap-2 overflow-x-auto pb-1 lg:flex-col lg:overflow-visible lg:pb-0">
              {data.roles.map((item) => {
                const active = role?.id === item.id;
                return (
                  <li key={item.id} className="w-60 shrink-0 lg:w-auto">
                    <button
                      type="button"
                      aria-current={active ? "true" : undefined}
                      onClick={() => update({ role: item.id }, { resetPage: false })}
                      className={cn(
                        "block w-full rounded-xl border bg-white p-3.5 text-left transition",
                        active ? "border-ink ring-1 ring-ink" : "border-line hover:border-stone-300",
                      )}
                    >
                      <span className="flex items-center justify-between gap-2">
                        <span className="text-sm font-semibold text-ink">{item.name}</span>
                        {item.is_super_admin ? (
                          <Badge tone="purple">Semua akses</Badge>
                        ) : (
                          <span className="text-xs text-stone-500">{formatNumber(item.permissions.length)} akses</span>
                        )}
                      </span>
                      <span className="mt-1 block text-xs text-stone-500">{formatNumber(item.users_count)} pengguna</span>
                      {item.job_positions.length ? (
                        <span className="mt-2 flex flex-wrap gap-1">
                          {item.job_positions.map((position) => (
                            <span key={position.id} className="rounded-md bg-stone-100 px-1.5 py-0.5 text-[11px] font-medium text-stone-600">
                              {position.name}
                            </span>
                          ))}
                        </span>
                      ) : null}
                    </button>
                  </li>
                );
              })}
              <Can ability="roles.create">
                <li className="w-60 shrink-0 lg:w-auto">
                  <Link href="/roles/create" className="flex items-center gap-2 rounded-xl border border-dashed border-stone-300 p-3 text-sm text-stone-600 hover:bg-stone-50">
                    <Icons.plus className="size-4" aria-hidden="true" /> Tambah role
                  </Link>
                </li>
              </Can>
            </ul>
          </nav>

          {!role ? (
            <Card>
              <EmptyState icon={Icons.key} title="Belum ada peran" description="Tambahkan peran dulu di tab Peran." />
            </Card>
          ) : role.is_super_admin ? (
            <Card>
              <CardHeader title={role.name} />
              <CardBody>
                <div className="flex items-start gap-3 rounded-xl bg-stone-50 p-4 text-sm text-stone-700">
                  <Icons.shield className="mt-0.5 size-5 shrink-0 text-stone-500" aria-hidden="true" />
                  <p>Peran ini selalu boleh membuka semua menu dan melakukan semua aksi, jadi tidak perlu diatur. Pilih peran lain di kiri untuk mengatur hak aksesnya.</p>
                </div>
              </CardBody>
            </Card>
          ) : (
            <PermissionEditor
              key={`${role.id}:${data.assigned.join(",")}`}
              role={role}
              groups={data.permissionGroups}
              assigned={data.assigned}
              grantable={data.grantable}
              canEdit={canEdit}
            />
          )}
        </div>
      )}
    </div>
  );
}

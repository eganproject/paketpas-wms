"use client";

import Link from "next/link";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import type { RoleData } from "@/components/users/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";

interface RolesIndex {
  roles: Paginated<RoleData & { users_count: number; permissions_count: number }>;
}

const PER_PAGE = ["12", "24", "48", "96"];

export default function RolesPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<RolesIndex>("/admin/roles", query);
  const confirm = useConfirm();
  const action = useAdminAction({ followRedirect: false });
  const roles = data?.roles.data ?? [];

  const remove = async (role: RoleData) => {
    const ok = await confirm({ title: "Hapus peran ini?", description: `Peran ${role.name} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (ok) action.mutate({ method: "DELETE", path: `/admin/roles/${role.id}` });
  };

  const addButton = (
    <Can ability="roles.create">
      <Button asChild>
        <Link href="/roles/create">
          <Icons.plus /> Tambah Peran
        </Link>
      </Button>
    </Can>
  );

  return (
    <div className="space-y-5">
      <PageHeader title="Peran" summary="Kelompokkan hak akses pengguna ke dalam peran yang jelas." actions={addButton} />

      <Card className="p-3 sm:p-4">
        <Toolbar>
          <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama peran atau slug..." className="min-w-0 flex-1" />
          {get("search") ? (
            <Button variant="ghost" onClick={() => update({ search: null })}>
              <Icons.refresh /> Reset
            </Button>
          ) : null}
        </Toolbar>
      </Card>

      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
          {Array.from({ length: 6 }, (_, i) => (
            <Skeleton key={i} className="h-52 rounded-2xl" />
          ))}
        </div>
      ) : roles.length === 0 ? (
        <Card>
          <EmptyState icon={Icons.shield} title="Peran tidak ditemukan" description="Buat peran baru untuk mengelompokkan hak akses pengguna." action={can("roles.create") ? addButton : null} />
        </Card>
      ) : (
        <>
          <ul className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3" aria-label="Daftar peran">
            {roles.map((role) => (
              <li key={role.id} className="flex flex-col rounded-2xl border border-line bg-white p-5 transition hover:shadow-sm">
                <div className="flex items-start justify-between gap-3">
                  <div className="flex min-w-0 items-start gap-3">
                    <span
                      aria-hidden="true"
                      className={cn("inline-flex size-11 shrink-0 items-center justify-center rounded-xl", role.is_super_admin ? "bg-blue-100 text-blue-700" : "bg-stone-100 text-stone-700")}
                    >
                      <Icons.shield className="size-5" />
                    </span>
                    <div className="min-w-0">
                      <p className="truncate text-sm font-semibold text-ink">{role.name}</p>
                      <p className="truncate font-mono text-xs text-stone-400">{role.slug}</p>
                    </div>
                  </div>
                  {role.is_super_admin ? <Badge tone="dark">Super</Badge> : null}
                </div>
                <p className="mt-4 line-clamp-2 min-h-[2.5rem] text-sm text-stone-500">{role.description || "Tidak ada deskripsi."}</p>
                <div className="mt-4 flex flex-wrap items-center gap-2">
                  <Badge tone="neutral">
                    <Icons.users className="size-3" aria-hidden="true" /> {formatNumber(role.users_count)} pengguna
                  </Badge>
                  <Badge tone="neutral">
                    <Icons.key className="size-3" aria-hidden="true" /> {role.is_super_admin ? "Semua" : formatNumber(role.permissions_count)} akses
                  </Badge>
                </div>
                {can("roles.update") || (can("roles.delete") && !role.is_super_admin) ? (
                  <div className="mt-auto flex items-center justify-end gap-1 border-t border-line pt-4 [&:not(:first-child)]:mt-5">
                    <Can ability="roles.update">
                      <Button asChild variant="secondary" size="sm">
                        <Link href={`/roles/detail/edit?id=${role.id}`} aria-label={`Ubah ${role.name}`}>
                          <Icons.pencil /> Ubah
                        </Link>
                      </Button>
                    </Can>
                    {can("roles.delete") && !role.is_super_admin ? (
                      <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${role.name}`} title="Hapus" loading={action.isPending} onClick={() => remove(role)}>
                        <Icons.trash />
                      </Button>
                    ) : null}
                  </div>
                ) : null}
              </li>
            ))}
          </ul>
          <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <label className="flex items-center gap-2 text-sm text-stone-500">
              Tampilkan
              <Select
                aria-label="Jumlah peran per halaman"
                value={get("per_page") || "12"}
                onChange={(e) => update({ per_page: e.target.value === "12" ? null : e.target.value })}
                options={PER_PAGE.map((value) => ({ value, label: value }))}
                className="w-20"
              />
            </label>
            <div className="flex-1">
              <Pagination meta={data.roles.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="peran" />
            </div>
          </div>
        </>
      )}
    </div>
  );
}

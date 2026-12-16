"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { ActiveBadge, Avatar, RoleBadge, type RoleData, type UserData } from "@/components/users/shared";
import { useDeleteUser } from "@/components/users/use-delete-user";
import { UserDetail } from "@/components/users/user-detail";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatRelative } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface UsersIndex {
  users: Paginated<UserData>;
  roles: RoleData[];
}

export default function UsersPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can, session } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<UsersIndex>("/admin/users", query);
  const setOpen = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });
  const { remove, isPending } = useDeleteUser(() => setOpen(null));

  const users = data?.users.data ?? [];
  const filtered = Boolean(get("search") || get("role") || get("status"));
  const isSelf = (id: number | string) => String(session?.user.id) === String(id);

  const columns: Column<UserData>[] = [
    {
      key: "name",
      header: "Pengguna",
      sortKey: "name",
      primary: true,
      cell: (u) => (
        <div className="flex min-w-0 items-center gap-3">
          <Avatar initials={u.initials} />
          <div className="min-w-0">
            <p className="truncate font-medium text-ink">{u.name}</p>
            <p className="truncate text-xs text-stone-400">{u.email}</p>
          </div>
        </div>
      ),
    },
    {
      key: "role",
      header: <span title="Peran yang menentukan menu dan aksi apa saja yang boleh dibuka pengguna.">Peran</span>,
      mobileLabel: "Peran",
      sortKey: "role",
      cell: (u) => <RoleBadge role={u.role} />,
    },
    { key: "phone", header: "Kontak", sortKey: "phone", hideOnMobile: true, cell: (u) => <span className="text-stone-600">{u.phone || "—"}</span> },
    {
      key: "status",
      header: <span title="Nonaktif = pengguna tidak bisa masuk ke aplikasi.">Status</span>,
      mobileLabel: "Status",
      sortKey: "status",
      cell: (u) => <ActiveBadge active={u.is_active} />,
    },
    {
      key: "last_login",
      header: "Terakhir Masuk",
      sortKey: "last_login",
      hideOnMobile: true,
      cell: (u) => <span className="text-stone-500">{u.last_login_at ? formatRelative(u.last_login_at) : "Belum pernah"}</span>,
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (u) => (
        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          <Button asChild variant="ghost" size="icon-sm">
            <Link href={`/users/detail?id=${u.id}`} aria-label={`Detail ${u.name}`} title="Detail">
              <Icons.eye />
            </Link>
          </Button>
          <Can ability="users.update">
            <Button asChild variant="ghost" size="icon-sm">
              <Link href={`/users/detail/edit?id=${u.id}`} aria-label={`Ubah ${u.name}`} title="Ubah">
                <Icons.pencil />
              </Link>
            </Button>
          </Can>
          {can("users.delete") && !isSelf(u.id) ? (
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${u.name}`} title="Hapus" onClick={() => remove(u)}>
              <Icons.trash />
            </Button>
          ) : null}
        </div>
      ),
    },
  ];

  const openUser = users.find((u) => String(u.id) === open);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Pengguna"
        summary="Kelola akun, peran, dan status akses pengguna sistem."
        actions={
          <Can ability="users.create">
            <Button asChild>
              <Link href="/users/create">
                <Icons.plus /> Tambah Pengguna
              </Link>
            </Button>
          </Can>
        }
      />

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status"
            value={get("status")}
            onChange={(status) => update({ status })}
            chips={[
              { value: "", label: "Semua status" },
              { value: "active", label: "Aktif" },
              { value: "inactive", label: "Nonaktif" },
            ]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama, email, atau telepon..." className="min-w-0 flex-1" />
            <Select
              aria-label="Peran"
              value={get("role")}
              onChange={(e) => update({ role: e.target.value })}
              placeholder="Semua peran"
              options={(data?.roles ?? []).map((r) => ({ value: String(r.id), label: r.name }))}
              className="sm:w-44"
            />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, role: null, status: null })}>
                <Icons.refresh /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={users}
            columns={columns}
            rowKey={(u) => u.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(u) => setOpen(u.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar pengguna"
            empty={
              <EmptyState
                icon={Icons.users}
                title="Pengguna tidak ditemukan"
                description="Coba ubah kata kunci pencarian atau tambahkan pengguna baru."
                action={
                  can("users.create") ? (
                    <Button asChild>
                      <Link href="/users/create">
                        <Icons.plus /> Tambah Pengguna
                      </Link>
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={data?.users.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="pengguna" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? setOpen(null) : undefined)}
        title={openUser?.name ?? "Detail Pengguna"}
        breadcrumb={<>Pengguna</>}
        onExpand={open ? () => router.push(`/users/detail?id=${open}`) : undefined}
        footer={
          open && (can("users.update") || (can("users.delete") && !isSelf(open))) ? (
            <div className="flex flex-wrap justify-end gap-2">
              {can("users.delete") && !isSelf(open) ? (
                <Button variant="danger-outline" loading={isPending} onClick={() => remove({ id: Number(open), name: openUser?.name ?? "ini" })}>
                  <Icons.trash /> Hapus
                </Button>
              ) : null}
              <Can ability="users.update">
                <Button onClick={() => router.push(`/users/detail/edit?id=${open}`)}>
                  <Icons.pencil /> Ubah
                </Button>
              </Can>
            </div>
          ) : null
        }
      >
        {open ? <UserDetail id={open} /> : null}
      </Sheet>
    </div>
  );
}

"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface JobPositionRow {
  id: number;
  name: string;
  description: string | null;
  role_id: number | null;
  is_active: boolean;
  employees_count: number;
  mismatched_count?: number;
  role: { id: number; name: string } | null;
}

export default function JobPositionsPage() {
  const router = useRouter();
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<{ positions: Paginated<JobPositionRow> }>("/admin/job-positions", query);
  const action = useAdminAction({ followRedirect: false });
  const canEdit = can("employees.update");
  const positions = data?.positions.data ?? [];
  const maxEmployees = Math.max(1, ...positions.map((p) => p.employees_count));

  const remove = async (position: JobPositionRow) => {
    const ok = await confirm({
      title: "Hapus jabatan ini?",
      description: `Jabatan ${position.name} akan dihapus. Jabatan yang masih dipakai karyawan tidak bisa dihapus.`,
      confirmLabel: "Hapus",
      danger: true,
    });
    if (ok) action.mutate({ method: "DELETE", path: `/admin/job-positions/${position.id}` });
  };

  const columns: Column<JobPositionRow>[] = [
    {
      key: "name",
      header: "Jabatan",
      sortKey: "name",
      primary: true,
      cell: (p) => (
        <div className="min-w-0">
          <p className="font-medium text-ink">{p.name}</p>
          {p.description ? <p className="text-[11px] text-stone-400">{p.description}</p> : null}
        </div>
      ),
    },
    {
      key: "role",
      header: <span title="Peran yang diberikan ke akun login karyawan dengan jabatan ini. Hak akses tiap peran diatur di Pengguna & Akses.">Peran bawaan</span>,
      mobileLabel: "Peran bawaan",
      sortKey: "role",
      cell: (p) =>
        p.role ? (
          <div>
            <Badge tone="info">{p.role.name}</Badge>
            {p.mismatched_count ? <p className="mt-1 text-[11px] text-amber-700">{p.mismatched_count} akun memakai peran lain</p> : null}
          </div>
        ) : (
          <span className="text-stone-400">Belum diatur</span>
        ),
    },
    {
      key: "employees",
      header: "Karyawan aktif",
      sortKey: "employees",
      align: "right",
      cell: (p) => (
        <Link href={`/employees?position=${p.id}`} className="inline-flex flex-col items-end hover:underline" onClick={(e) => e.stopPropagation()}>
          <span className="font-semibold tabular text-ink">{formatNumber(p.employees_count)}</span>
          <span className="mt-1 block h-1 w-16 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
            <span className="block h-full rounded-full bg-stone-400" style={{ width: `${(p.employees_count / maxEmployees) * 100}%` }} />
          </span>
        </Link>
      ),
    },
    { key: "status", header: "Status", sortKey: "status", cell: (p) => <Badge tone={p.is_active ? "success" : "danger"}>{p.is_active ? "Aktif" : "Nonaktif"}</Badge> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (p) =>
        canEdit ? (
          <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
            <Button asChild variant="ghost" size="icon-sm">
              <Link href={`/job-positions/detail/edit?id=${p.id}`} aria-label={`Ubah jabatan ${p.name}`} title="Ubah">
                <Icons.pencil />
              </Link>
            </Button>
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus jabatan ${p.name}`} title="Hapus" onClick={() => remove(p)}>
              <Icons.trash />
            </Button>
          </div>
        ) : null,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Jabatan"
        summary="Daftar jabatan karyawan dan peran bawaannya. Akun login karyawan otomatis memakai peran sesuai jabatannya."
        actions={
          <Can ability="employees.update">
            <Button asChild>
              <Link href="/job-positions/create">
                <Icons.plus /> Tambah Jabatan
              </Link>
            </Button>
          </Can>
        }
      />
      <Card className="overflow-hidden">
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={positions}
            columns={columns}
            rowKey={(p) => p.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={canEdit ? (p) => router.push(`/job-positions/detail/edit?id=${p.id}`) : undefined}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar jabatan"
            empty={
              <EmptyState
                icon={Icons.shield}
                title="Belum ada jabatan"
                description="Buat jabatan seperti Packer, Admin Gudang, atau Supervisor, lalu pilih peran bawaannya."
                action={
                  canEdit ? (
                    <Button asChild>
                      <Link href="/job-positions/create">
                        <Icons.plus /> Tambah Jabatan
                      </Link>
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={data?.positions.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="jabatan" />
      </Card>
    </div>
  );
}

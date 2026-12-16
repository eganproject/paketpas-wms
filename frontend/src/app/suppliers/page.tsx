"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { SupplierDetail, SupplierStatusBadge } from "@/components/suppliers/supplier-detail";
import type { SupplierRow, SuppliersIndex } from "@/components/suppliers/types";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { DropdownMenu } from "@/components/ui/dropdown";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import { linkHref } from "@/lib/routes";

export default function SuppliersPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<SuppliersIndex>("/admin/suppliers", query);
  const action = useAdminAction({ followRedirect: false });

  const rows = data?.suppliers.data ?? [];
  const meta = data?.suppliers.meta;
  const filtered = !!(get("search") || get("status"));
  const openSupplier = (id: number | string | null) => update({ buka: id }, { resetPage: false, replace: false });

  const remove = async (supplier: SupplierRow) => {
    const ok = await confirm({ title: "Hapus pemasok ini?", description: `${supplier.name} akan dihapus dari master data.`, confirmLabel: "Hapus", danger: true });
    if (!ok) return;
    // Pemasok yang sudah dipakai dijawab back() dengan pesan galat: tetap di sini.
    action.mutate({ method: "DELETE", path: `/admin/suppliers/${supplier.id}` }, { onSuccess: (result) => (result.flash?.success && open === String(supplier.id) ? openSupplier(null) : undefined) });
  };

  const columns: Column<SupplierRow>[] = [
    {
      key: "name",
      header: "Pemasok",
      sortKey: "name",
      primary: true,
      cell: (s) => (
        <div className="min-w-0">
          <p className="font-mono text-[11px] text-stone-400">{s.code}</p>
          <p className="truncate font-medium text-ink">{s.name}</p>
          {s.address ? <p className="max-w-xs truncate text-xs text-stone-500">{s.address}</p> : null}
        </div>
      ),
    },
    {
      key: "contact",
      header: "Kontak",
      sortKey: "contact",
      mobileLabel: "Kontak",
      cell: (s) => (
        <div className="min-w-0">
          <p className="text-sm text-stone-800">{s.contact_name || "—"}</p>
          <p className="truncate text-xs text-stone-500">
            {s.phone || "tanpa telepon"}
            {s.email ? ` · ${s.email}` : ""}
          </p>
        </div>
      ),
    },
    {
      key: "inbounds",
      header: <span title="Jumlah dokumen penerimaan barang dari pemasok ini.">Dokumen</span>,
      sortKey: "inbounds",
      align: "right",
      mobileLabel: "Dokumen",
      cell: (s) => <span className="tabular text-stone-700">{formatNumber(s.inbounds_count)}</span>,
    },
    { key: "status", header: "Status", sortKey: "status", cell: (s) => <SupplierStatusBadge supplier={s} /> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (s) => (
        <div onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          <DropdownMenu
            trigger={
              <Button variant="ghost" size="icon-sm" aria-label={`Aksi untuk ${s.name}`}>
                <Icons.more />
              </Button>
            }
            items={[
              { label: "Lihat detail", icon: <Icons.eye />, onSelect: () => router.push(linkHref(`/admin/suppliers/${s.id}`)) },
              { label: "Ubah", icon: <Icons.pencil />, onSelect: () => router.push(linkHref(`/admin/suppliers/${s.id}/edit`)), hidden: !can("suppliers.update") },
              { label: "Hapus", icon: <Icons.trash />, danger: true, separatorBefore: true, onSelect: () => remove(s), hidden: !can("suppliers.delete") },
            ]}
          />
        </div>
      ),
    },
  ];

  const openRow = rows.find((s) => String(s.id) === open);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Pemasok"
        summary="Master data pemasok yang dipakai pada dokumen penerimaan barang."
        actions={
          <Can ability="suppliers.create">
            <Button asChild variant="primary">
              <Link href="/suppliers/create">
                <Icons.plus /> Tambah Pemasok
              </Link>
            </Button>
          </Can>
        }
      />

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Status pemasok"
            value={get("status")}
            onChange={(status) => update({ status })}
            chips={[
              { value: "", label: "Semua" },
              { value: "active", label: "Aktif" },
              { value: "inactive", label: "Nonaktif" },
            ]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama, kode, kontak, atau telepon..." className="min-w-0 flex-1" />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null })}>
                <Icons.close /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>

        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(s) => s.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(s) => openSupplier(s.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar pemasok"
            empty={
              <EmptyState
                icon={Icons.users}
                title={filtered ? "Pemasok tidak ditemukan" : "Belum ada pemasok"}
                description={filtered ? "Coba kata kunci atau status lain." : "Tambahkan pemasok agar bisa dipilih saat membuat dokumen penerimaan barang."}
                action={
                  !filtered && can("suppliers.create") ? (
                    <Button asChild variant="primary">
                      <Link href="/suppliers/create">
                        <Icons.plus /> Tambah Pemasok
                      </Link>
                    </Button>
                  ) : null
                }
              />
            }
          />
        )}
        <Pagination meta={meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="pemasok" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? openSupplier(null) : undefined)}
        title={openRow?.name ?? "Detail pemasok"}
        description={openRow ? `Kode ${openRow.code}` : undefined}
        breadcrumb={
          <>
            Pemasok <span className="text-stone-300">/</span> <span className="text-ink">{openRow?.code ?? `#${open}`}</span>
          </>
        }
        actions={
          open && can("suppliers.update") ? (
            <Button asChild size="sm" variant="secondary">
              <Link href={linkHref(`/admin/suppliers/${open}/edit`)}>
                <Icons.pencil /> Ubah
              </Link>
            </Button>
          ) : null
        }
        onExpand={open ? () => router.push(linkHref(`/admin/suppliers/${open}`)) : undefined}
      >
        {open ? <SupplierDetail id={open} /> : null}
      </Sheet>
    </div>
  );
}

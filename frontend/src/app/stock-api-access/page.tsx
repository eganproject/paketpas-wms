"use client";

import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { CreateIpForm, EditIpForm, type AllowedIp } from "@/components/stock-api-access/ip-form";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface StockApiIndex {
  ips: Paginated<AllowedIp>;
}

export default function StockApiAccessPage() {
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<StockApiIndex>("/admin/stock-api-access", query);
  const confirm = useConfirm();
  const remove = useAdminAction({ followRedirect: false });
  const setOpen = (id: number | null) => update({ buka: id }, { resetPage: false, replace: false });
  const ips = data?.ips.data ?? [];
  const current = ips.find((ip) => String(ip.id) === open);
  const filtered = Boolean(get("search") || get("status"));

  const destroy = async (ip: AllowedIp) => {
    const ok = await confirm({
      title: "Hapus akses IP ini?",
      description: `${ip.ip_address} tidak akan dapat mengakses API stok lagi.`,
      confirmLabel: "Hapus",
      danger: true,
    });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/stock-api-access/${ip.id}` }, { onSuccess: () => (open === String(ip.id) ? setOpen(null) : undefined) });
  };

  const columns: Column<AllowedIp>[] = [
    {
      key: "ip",
      header: <span title="Hanya alamat IP di daftar ini yang boleh membaca API stok.">Alamat IP</span>,
      mobileLabel: "Alamat IP",
      sortKey: "ip",
      primary: true,
      cell: (ip) => <span className="font-mono text-sm font-semibold text-ink">{ip.ip_address}</span>,
    },
    { key: "label", header: "Keterangan", sortKey: "label", cell: (ip) => <span className="text-sm text-stone-600">{ip.label || "—"}</span> },
    {
      key: "status",
      header: "Status",
      sortKey: "status",
      cell: (ip) => <Badge tone={ip.is_active ? "success" : "danger"}>{ip.is_active ? "Aktif" : "Nonaktif"}</Badge>,
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (ip) => (
        <div className="flex justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          <Can ability="stock-api-access.update">
            <Button variant="ghost" size="icon-sm" aria-label={`Ubah ${ip.ip_address}`} title="Ubah" onClick={() => setOpen(ip.id)}>
              <Icons.pencil />
            </Button>
          </Can>
          <Can ability="stock-api-access.delete">
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${ip.ip_address}`} title="Hapus" onClick={() => destroy(ip)}>
              <Icons.trash />
            </Button>
          </Can>
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader title="Akses API Stok" summary="Batasi server yang boleh membaca endpoint stok berdasarkan alamat IP sumber." />

      <Can ability="stock-api-access.update">
        <Card>
          <CardHeader title="Izinkan IP baru" description="Gunakan IP publik server pemanggil, bukan domain atau URL." />
          <CardBody>
            <CreateIpForm />
          </CardBody>
        </Card>
      </Can>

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
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari IP atau keterangan..." className="min-w-0 flex-1" />
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, status: null })}>
                <Icons.refresh /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : !data ? (
          <div className="space-y-3" aria-busy="true">
            <Skeleton className="h-6 w-1/2" />
            <Skeleton className="h-24" />
          </div>
        ) : (
          <DataTable
            rows={ips}
            columns={columns}
            rowKey={(ip) => ip.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(ip) => setOpen(ip.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar IP yang diizinkan"
            empty={<EmptyState icon={Icons.key} title="Belum ada IP yang diizinkan" description="API akan menolak semua sumber sampai setidaknya satu IP aktif ditambahkan." />}
          />
        )}
        <Pagination meta={data?.ips.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="IP" />
      </Card>

      <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
        <p className="font-semibold">Perhatian</p>
        <p className="mt-1 text-xs leading-5 text-amber-800">
          Bearer token tetap wajib. Perubahan status IP berlaku pada request berikutnya; menonaktifkan IP lebih aman daripada menghapusnya bila akses hanya dihentikan
          sementara.
        </p>
      </div>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? setOpen(null) : undefined)}
        title={current?.ip_address ?? "Akses IP"}
        breadcrumb={<>Akses API Stok</>}
        footer={
          current && can("stock-api-access.delete") ? (
            <div className="flex justify-end">
              <Button variant="danger-outline" loading={remove.isPending} onClick={() => destroy(current)}>
                <Icons.trash /> Hapus
              </Button>
            </div>
          ) : null
        }
      >
        {!current ? (
          <EmptyState title="IP tidak ditemukan di halaman ini" />
        ) : can("stock-api-access.update") ? (
          <EditIpForm key={`${current.id}:${current.updated_at ?? ""}`} ip={current} />
        ) : (
          <dl className="space-y-3 text-sm">
            <div className="flex justify-between gap-3">
              <dt className="text-stone-500">Alamat IP</dt>
              <dd className="font-mono font-semibold text-ink">{current.ip_address}</dd>
            </div>
            <div className="flex justify-between gap-3">
              <dt className="text-stone-500">Keterangan</dt>
              <dd className="text-ink">{current.label || "—"}</dd>
            </div>
            <div className="flex justify-between gap-3">
              <dt className="text-stone-500">Status</dt>
              <dd>
                <Badge tone={current.is_active ? "success" : "danger"}>{current.is_active ? "Aktif" : "Nonaktif"}</Badge>
              </dd>
            </div>
            {current.updated_at ? (
              <div className="flex justify-between gap-3">
                <dt className="text-stone-500">Diperbarui</dt>
                <dd className="text-ink">{formatDateTime(current.updated_at)}</dd>
              </div>
            ) : null}
          </dl>
        )}
      </Sheet>
    </div>
  );
}

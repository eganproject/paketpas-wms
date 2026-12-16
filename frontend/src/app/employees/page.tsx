"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { ATTENDANCE_METHODS, type EmployeeData } from "@/components/attendance/shared";
import { METHOD_TONES } from "@/components/employees/employee-form";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, DescriptionList } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface EmployeesIndex {
  employees: Paginated<EmployeeData>;
  positions: Array<{ id: number; name: string }>;
  employmentStatuses?: Record<string, string>;
}

export default function EmployeesPage() {
  const router = useRouter();
  const { query, get, update, open } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<EmployeesIndex>("/admin/employees", query);
  const action = useAdminAction({ followRedirect: false });

  const employees = data?.employees.data ?? [];
  const positions = data?.positions ?? [];
  const filtered = Boolean(get("search") || get("position") || get("method") || get("status") || get("employment") || get("contract"));
  const setOpen = (id: number | null) => update({ buka: id }, { resetPage: false, replace: false });

  const remove = async (employee: EmployeeData) => {
    const ok = await confirm({
      title: "Hapus karyawan ini?",
      description: `${employee.name} akan dihapus. Karyawan yang sudah punya riwayat absensi hanya bisa dinonaktifkan.`,
      confirmLabel: "Hapus",
      danger: true,
    });
    if (!ok) return;
    action.mutate({ method: "DELETE", path: `/admin/employees/${employee.id}` }, { onSuccess: (result) => (result.flash?.error ? null : setOpen(null)) });
  };

  const columns: Column<EmployeeData>[] = [
    {
      key: "name",
      header: "Karyawan",
      sortKey: "name",
      primary: true,
      cell: (e) => (
        <div className="flex min-w-0 items-center gap-2">
          <span className="inline-flex items-center rounded-md bg-stone-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-stone-800 ring-1 ring-inset ring-stone-200">
            {e.code}
          </span>
          <div className="min-w-0">
            <p className="truncate font-medium text-ink">{e.name}</p>
            <p className="text-[11px] text-stone-400">{e.position || "—"}</p>
          </div>
        </div>
      ),
    },
    {
      key: "user",
      header: <span title="Akun WMS yang terhubung. Wajib untuk absen lewat HP; boleh kosong untuk staf yang hanya tap di mesin.">Akun login</span>,
      mobileLabel: "Akun login",
      hideOnMobile: true,
      cell: (e) => (e.user ? <span className="text-stone-700">{e.user.email}</span> : <span className="text-stone-400">Tanpa akun</span>),
    },
    {
      key: "method",
      header: <span title="Mesin = tap jari di mesin fingerprint. HP = absen dari aplikasi Android dengan selfie dan lokasi.">Metode absen</span>,
      mobileLabel: "Metode absen",
      sortKey: "method",
      cell: (e) => <Badge tone={METHOD_TONES[e.attendance_method] ?? "neutral"}>{e.method_label}</Badge>,
    },
    {
      key: "shift",
      header: "Jam kerja",
      sortKey: "shift",
      cell: (e) =>
        e.work_shift ? (
          <span className="text-stone-700">
            {e.work_shift.name} <span className="text-stone-400">· {e.work_shift.time_range}</span>
          </span>
        ) : (
          <span className="text-amber-700">Belum diatur</span>
        ),
    },
    {
      key: "pin",
      header: <span title="Nomor ID karyawan yang didaftarkan di mesin fingerprint.">PIN mesin</span>,
      mobileLabel: "PIN mesin",
      sortKey: "pin",
      hideOnMobile: true,
      cell: (e) => <span className="font-mono text-stone-700">{e.machine_pin || "—"}</span>,
    },
    {
      key: "status",
      header: "Status",
      sortKey: "status",
      cell: (e) => <Badge tone={e.is_active ? "success" : "danger"}>{e.is_active ? "Aktif" : "Nonaktif"}</Badge>,
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (e) => (
        <div className="flex items-center justify-end gap-1" onClick={(ev) => ev.stopPropagation()} onKeyDown={(ev) => ev.stopPropagation()}>
          <Can ability="attendance.view">
            <Button asChild variant="ghost" size="icon-sm">
              <Link href={`/attendance/employees/detail?id=${e.id}`} aria-label={`Riwayat absensi ${e.name}`} title="Riwayat absensi">
                <Icons.eye />
              </Link>
            </Button>
          </Can>
          <Can ability="employees.update">
            <Button asChild variant="ghost" size="icon-sm">
              <Link href={`/employees/detail/edit?id=${e.id}`} aria-label={`Ubah ${e.name}`} title="Ubah">
                <Icons.pencil />
              </Link>
            </Button>
          </Can>
          <Can ability="employees.delete">
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${e.name}`} title="Hapus" onClick={() => remove(e)}>
              <Icons.trash />
            </Button>
          </Can>
        </div>
      ),
    },
  ];

  const openEmployee = employees.find((e) => String(e.id) === open);

  return (
    <div className="space-y-5">
      <PageHeader
        title="Karyawan"
        summary="Data karyawan gudang, cara absennya, dan jam kerjanya."
        actions={
          <Can ability="employees.create">
            <Button asChild>
              <Link href="/employees/create">
                <Icons.plus /> Tambah Karyawan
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
          <FilterChips
            label="Kontrak"
            value={get("contract")}
            onChange={(contract) => update({ contract })}
            chips={[
              { value: "", label: "Semua" },
              { value: "ending", label: "Kontrak berakhir ≤ 30 hari" },
            ]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama, kode, atau jabatan..." className="min-w-0 flex-1" />
            <div className="grid grid-cols-2 gap-2 sm:flex">
              {positions.length ? (
                <Select
                  aria-label="Jabatan"
                  value={get("position")}
                  onChange={(e) => update({ position: e.target.value })}
                  placeholder="Semua jabatan"
                  options={positions.map((p) => ({ value: String(p.id), label: p.name }))}
                  className="sm:w-48"
                />
              ) : null}
              <Select
                aria-label="Metode absen"
                value={get("method")}
                onChange={(e) => update({ method: e.target.value })}
                placeholder="Semua metode absen"
                options={ATTENDANCE_METHODS}
                className="sm:w-48"
              />
              <Select
                aria-label="Status karyawan"
                value={get("employment")}
                onChange={(e) => update({ employment: e.target.value })}
                placeholder="Semua status karyawan"
                options={[{ value: "", label: "Semua status karyawan" }, ...Object.entries(data?.employmentStatuses ?? {}).map(([value, label]) => ({ value, label }))]}
                className="sm:w-48"
              />
            </div>
            {filtered ? (
              <Button variant="ghost" onClick={() => update({ search: null, position: null, method: null, status: null, employment: null, contract: null })}>
                <Icons.refresh /> Reset
              </Button>
            ) : null}
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={employees}
            columns={columns}
            rowKey={(e) => e.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(e) => setOpen(e.id)}
            activeKey={open ? Number(open) : null}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Daftar karyawan"
            empty={
              filtered ? (
                <EmptyState icon={Icons.users} title="Karyawan tidak ditemukan" description="Coba kata kunci atau saringan lain." />
              ) : (
                <EmptyState
                  icon={Icons.users}
                  title="Belum ada karyawan"
                  description="Tambahkan karyawan, pilih cara absennya (mesin, HP, atau keduanya), dan jam kerjanya."
                  action={
                    can("employees.create") ? (
                      <Button asChild>
                        <Link href="/employees/create">
                          <Icons.plus /> Tambah Karyawan
                        </Link>
                      </Button>
                    ) : null
                  }
                />
              )
            }
          />
        )}
        <Pagination meta={data?.employees.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="karyawan" />
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? setOpen(null) : undefined)}
        title={openEmployee?.name ?? "Karyawan"}
        breadcrumb={
          <>
            Karyawan <span className="text-stone-300">/</span> <span className="text-ink">{openEmployee?.code ?? `#${open}`}</span>
          </>
        }
        footer={
          openEmployee ? (
            <div className="flex flex-wrap justify-end gap-2">
              <Can ability="employees.delete">
                <Button variant="danger-outline" onClick={() => remove(openEmployee)} loading={action.isPending}>
                  <Icons.trash /> Hapus
                </Button>
              </Can>
              <Can ability="attendance.view">
                <Button variant="secondary" onClick={() => router.push(`/attendance/employees/detail?id=${openEmployee.id}`)}>
                  <Icons.history /> Riwayat absensi
                </Button>
              </Can>
              <Can ability="employees.update">
                <Button onClick={() => router.push(`/employees/detail/edit?id=${openEmployee.id}`)}>
                  <Icons.pencil /> Ubah
                </Button>
              </Can>
            </div>
          ) : null
        }
      >
        {openEmployee ? (
          <DescriptionList
            items={[
              { label: "Kode", value: <span className="font-mono">{openEmployee.code}</span> },
              { label: "Jabatan", value: openEmployee.position || "—" },
              { label: "Nomor HP", value: openEmployee.phone || "—" },
              { label: "Status", value: <Badge tone={openEmployee.is_active ? "success" : "danger"}>{openEmployee.is_active ? "Aktif" : "Nonaktif"}</Badge> },
              { label: "Metode absen", value: <Badge tone={METHOD_TONES[openEmployee.attendance_method] ?? "neutral"}>{openEmployee.method_label}</Badge> },
              { label: "PIN mesin", value: <span className="font-mono">{openEmployee.machine_pin || "—"}</span> },
              { label: "Akun login", value: openEmployee.user?.email ?? "Tanpa akun" },
              {
                label: "Jam kerja",
                value: openEmployee.work_shift ? `${openEmployee.work_shift.name} · ${openEmployee.work_shift.time_range} · ${openEmployee.work_shift.days_label}` : "Belum diatur",
              },
              { label: "Mulai kerja", value: formatDate(openEmployee.joined_at) },
            ]}
          />
        ) : !data ? (
          <div className="space-y-3" aria-busy="true">
            <Skeleton className="h-6 w-1/2" />
            <Skeleton className="h-24" />
          </div>
        ) : (
          <EmptyState icon={Icons.users} title="Karyawan tidak ada di halaman ini" description="Tutup panel lalu pilih karyawan dari daftar." />
        )}
      </Sheet>
    </div>
  );
}

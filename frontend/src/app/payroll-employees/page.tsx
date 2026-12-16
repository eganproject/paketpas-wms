"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import type { EmployeeData } from "@/components/attendance/shared";
import { money, type EmployeePayrollData } from "@/components/payroll/shared";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import type { Paginated } from "@/lib/types";

type Row = EmployeeData & {
  payroll: EmployeePayrollData | null;
  payroll_components: Array<{ id: number; payroll_component_id: number; component_amount?: number; component: { id: number; name: string; kind: string } | null }>;
};

interface PayrollEmployeesIndex {
  employees: Paginated<Row>;
  counts: { active: number; missing: number };
}

function bpjsLabel(p: EmployeePayrollData) {
  const parts = [p.bpjs_kesehatan ? "Kesehatan" : null, p.bpjs_ketenagakerjaan ? (p.bpjs_pension ? "TK + JP" : "TK") : null].filter(Boolean);
  return parts.length ? parts.join(", ") : "Tidak ikut";
}

export default function PayrollEmployeesPage() {
  const router = useRouter();
  const { query, get, update } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<PayrollEmployeesIndex>("/admin/payroll-employees", query);
  const rows = data?.employees.data ?? [];

  const columns: Column<Row>[] = [
    {
      key: "name",
      header: "Karyawan",
      sortKey: "name",
      primary: true,
      cell: (e) => (
        <div className="min-w-0">
          <p className="truncate font-medium text-ink">{e.name}</p>
          <p className="text-[11px] text-stone-400">
            <span className="font-mono">{e.code}</span> · {e.position || "—"}
          </p>
        </div>
      ),
    },
    {
      key: "salary",
      header: "Gaji",
      sortKey: "salary",
      align: "right",
      cell: (e) =>
        e.payroll ? (
          <span className="tabular">
            {e.payroll.pay_basis === "daily" ? `${money(e.payroll.daily_wage)} / hari` : money(e.payroll.base_salary)}
          </span>
        ) : (
          <Badge tone="warning">Belum diatur</Badge>
        ),
    },
    { key: "ptkp", header: "PTKP", hideOnMobile: true, cell: (e) => (e.payroll ? `${e.payroll.ptkp_status} · TER ${e.payroll.ter_category ?? "-"}` : "—") },
    { key: "bpjs", header: "BPJS", hideOnMobile: true, cell: (e) => (e.payroll ? bpjsLabel(e.payroll) : "—") },
    {
      key: "components",
      header: "Komponen",
      hideOnMobile: true,
      cell: (e) =>
        e.payroll_components.length ? (
          <span className="text-stone-700">{e.payroll_components.map((c) => c.component?.name).filter(Boolean).join(", ")}</span>
        ) : (
          <span className="text-stone-400">—</span>
        ),
    },
    {
      key: "bank",
      header: "Rekening",
      hideOnMobile: true,
      cell: (e) => (e.payroll?.bank_account_number ? `${e.payroll.bank_name ?? ""} ${e.payroll.bank_account_number}` : <span className="text-amber-700">Belum ada</span>),
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (e) => (
        <Can ability="payroll.manage">
          <Button asChild variant="ghost" size="icon-sm">
            <Link href={`/payroll-employees/detail/edit?id=${e.id}`} aria-label={`Atur gaji ${e.name}`} title="Atur gaji" onClick={(ev) => ev.stopPropagation()}>
              <Icons.pencil />
            </Link>
          </Button>
        </Can>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader title="Profil Gaji" summary="Gaji pokok atau upah harian, status PTKP, kepesertaan BPJS, komponen gaji, dan rekening tiap karyawan." />

      <StatGrid className="lg:grid-cols-2">
        <StatCard label="Karyawan aktif" value={data?.counts.active ?? "—"} />
        <StatCard
          label="Belum punya profil gaji"
          value={data?.counts.missing ?? "—"}
          tone={data?.counts.missing ? "warning" : "neutral"}
          hint="Tidak ikut dihitung di proses gaji."
        />
      </StatGrid>

      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Profil"
            value={get("profile")}
            onChange={(profile) => update({ profile })}
            chips={[
              { value: "", label: "Semua" },
              { value: "missing", label: "Belum diatur" },
              { value: "set", label: "Sudah diatur" },
            ]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama, kode, atau jabatan..." className="min-w-0 flex-1" />
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={rows}
            columns={columns}
            rowKey={(e) => e.id}
            loading={isLoading || (isFetching && !data)}
            onRowClick={(e) => router.push(`/payroll-employees/detail/edit?id=${e.id}`)}
            sort={get("sort") ? { key: get("sort"), direction: get("dir") === "desc" ? "desc" : "asc" } : null}
            onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
            caption="Profil gaji karyawan"
            empty={<EmptyState icon={Icons.users} title="Tidak ada karyawan" description="Tambahkan karyawan di menu Karyawan terlebih dahulu." />}
          />
        )}
        <Pagination meta={data?.employees.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="karyawan" />
      </Card>
    </div>
  );
}

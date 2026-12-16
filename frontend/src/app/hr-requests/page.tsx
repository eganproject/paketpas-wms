"use client";

import { useState } from "react";
import { Icons } from "@/components/icons";
import { RequestActions, RequestDetail, STATUS_OPTIONS, requestColumns, type HrRequest, type RequestType } from "@/components/hr/shared";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { DateRangePicker, standardPresets } from "@/components/ui/date-picker";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { Tabs } from "@/components/ui/tabs";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import type { PaginationMeta } from "@/lib/types";

interface HrRequestsIndex {
  requests: { data: HrRequest[]; meta: PaginationMeta | null };
  tab: "waiting" | "all";
  types: Array<{ value: RequestType; label: string; waiting: number }>;
  waitingTotal: number;
  canApprove: boolean;
}

/** Persetujuan HR: kotak masuk semua pengajuan karyawan. */
export default function HrRequestsPage() {
  const { query, get, update, open } = useQueryState();
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<HrRequestsIndex>("/admin/hr-requests", query);
  const action = useAdminAction({ followRedirect: false });
  const [selected, setSelected] = useState<Array<string | number>>([]);

  const tab = get("tab") === "all" ? "all" : "waiting";
  const rows = data?.requests.data ?? [];
  const decidable = rows.filter((r) => r.can_decide);
  const filtered = Boolean(get("search") || get("type") || get("status") || get("from") || get("to"));
  const setOpen = (key: string | null) => update({ buka: key }, { resetPage: false, replace: false });
  const openRow = rows.find((r) => r.key === open);

  const bulkApprove = () => {
    action.mutate({ method: "POST", path: "/admin/hr-requests/bulk-approve", body: { items: selected } }, { onSuccess: () => setSelected([]) });
  };

  const table = (
    <Card className="overflow-hidden">
      <div className="space-y-3 border-b border-line p-3 sm:p-4">
        <FilterChips
          label="Jenis pengajuan"
          value={get("type")}
          onChange={(type) => update({ type })}
          chips={[
            { value: "", label: "Semua jenis", count: tab === "waiting" ? data?.waitingTotal : undefined },
            ...(data?.types ?? []).map((t) => ({ value: t.value, label: t.label, count: tab === "waiting" ? t.waiting : undefined })),
          ]}
        />
        <Toolbar>
          <SearchInput value={get("search")} onChange={(search) => update({ search })} placeholder="Cari nama atau NIK karyawan..." className="min-w-0 flex-1" />
          {tab === "all" ? (
            <>
              <Select
                aria-label="Status"
                value={get("status")}
                onChange={(e) => update({ status: e.target.value })}
                placeholder="Semua status"
                options={[{ value: "", label: "Semua status" }, ...STATUS_OPTIONS, { value: "paid_off", label: "Lunas (kasbon)" }]}
                className="sm:w-44"
              />
              <DateRangePicker
                label="Tanggal diajukan"
                placeholder="Tanggal diajukan"
                from={get("from")}
                to={get("to")}
                all={!get("from") && !get("to")}
                presets={standardPresets()}
                onChange={(r) => update({ from: r.all ? null : r.from, to: r.all ? null : r.to })}
                className="sm:w-64"
              />
            </>
          ) : null}
          {filtered ? (
            <Button variant="ghost" onClick={() => update({ search: null, type: null, status: null, from: null, to: null })}>
              <Icons.refresh /> Reset
            </Button>
          ) : null}
        </Toolbar>
        {tab === "waiting" && selected.length > 0 ? (
          <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-stone-50 px-3 py-2 text-sm">
            <span>{selected.length} pengajuan dipilih</span>
            <div className="flex gap-2">
              <Button variant="ghost" size="sm" onClick={() => setSelected([])}>
                Batal pilih
              </Button>
              <Button size="sm" onClick={bulkApprove} loading={action.isPending}>
                <Icons.check /> Setujui terpilih
              </Button>
            </div>
          </div>
        ) : null}
      </div>
      {error ? (
        <ErrorState error={error} onRetry={() => refetch()} />
      ) : (
        <DataTable
          rows={rows}
          columns={requestColumns({ withType: true })}
          rowKey={(r) => r.key}
          loading={isLoading || (isFetching && !data)}
          onRowClick={(r) => setOpen(r.key)}
          activeKey={open}
          selectable={tab === "waiting" && decidable.length > 0}
          selected={selected}
          onSelectedChange={setSelected}
          caption="Pengajuan karyawan"
          empty={
            tab === "waiting" ? (
              <EmptyState icon={Icons.circleCheck} title="Tidak ada yang menunggu keputusanmu" description="Pengajuan baru dari karyawan atau bawahanmu akan muncul di sini." />
            ) : (
              <EmptyState icon={Icons.clipboard} title="Belum ada pengajuan" description="Ubah saringan atau rentang tanggal." />
            )
          }
        />
      )}
      {data?.requests.meta ? <Pagination meta={data.requests.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="pengajuan" /> : null}
    </Card>
  );

  return (
    <div className="space-y-5">
      <PageHeader
        title="Persetujuan HR"
        summary="Cuti, lembur, koreksi absen, tukar shift, reimbursement, dan kasbon dalam satu kotak. Alurnya diatur di Pengaturan Modul › Pengajuan & Persetujuan."
      />
      <Tabs
        value={tab}
        onValueChange={(value) => {
          setSelected([]);
          update({ tab: value === "all" ? "all" : null, status: null, from: null, to: null });
        }}
        tabs={[
          { value: "waiting", label: `Menunggu saya${data ? ` (${data.waitingTotal})` : ""}`, content: tab === "waiting" ? table : null },
          { value: "all", label: "Semua pengajuan", content: tab === "all" ? table : null },
        ]}
      />

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? setOpen(null) : undefined)}
        title={openRow ? `${openRow.type_label} · ${openRow.employee?.name ?? ""}` : "Pengajuan"}
        breadcrumb={<>Persetujuan HR</>}
        footer={openRow ? <RequestActions request={openRow} onDone={() => setOpen(null)} /> : null}
      >
        {openRow ? (
          <RequestDetail request={openRow} />
        ) : (
          <EmptyState icon={Icons.clipboard} title="Pengajuan tidak ada di halaman ini" description="Tutup panel lalu pilih dari daftar." />
        )}
      </Sheet>
    </div>
  );
}

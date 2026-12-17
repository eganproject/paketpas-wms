"use client";

import { useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { FilterChips, SearchInput, Toolbar } from "@/components/ui/filters";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";

interface LeaveType {
  id: number;
  code: string;
  name: string;
  category: "cuti" | "sakit" | "izin";
  uses_balance: boolean;
  annual_quota: number | string | null;
  requires_attachment: boolean;
  allow_half_day: boolean;
  max_days_per_request: number | null;
  min_notice_days: number | null;
  system_key: string | null;
  is_active: boolean;
  leaves_count: number;
}

interface LeaveTypesIndex {
  types: LeaveType[];
  categories: Record<string, string>;
}

/** Jenis Cuti: cuti tahunan, sakit, izin, cuti khusus (menikah, melahirkan, ...). */
export default function LeaveTypesPage() {
  const { get, update } = useQueryState();
  const { can } = useSession();
  const confirm = useConfirm();
  const { data, isLoading, error, refetch } = useAdminPage<LeaveTypesIndex>("/admin/leave-types");
  const action = useAdminAction({ followRedirect: false });
  const [editing, setEditing] = useState<LeaveType | "new" | null>(null);

  const category = get("category");
  const status = get("status");
  const search = get("search").toLowerCase();
  const types = (data?.types ?? []).filter(
    (t) =>
      (!category || t.category === category) &&
      (status === "active" ? t.is_active : status === "inactive" ? !t.is_active : true) &&
      (!search || `${t.code} ${t.name}`.toLowerCase().includes(search)),
  );

  const remove = async (t: LeaveType) => {
    if (await confirm({ title: `Hapus jenis ${t.name}?`, description: "Jenis yang sudah dipakai tidak bisa dihapus; nonaktifkan saja.", confirmLabel: "Hapus", danger: true })) {
      action.mutate({ method: "DELETE", path: `/admin/leave-types/${t.id}` });
    }
  };

  const columns: Column<LeaveType>[] = [
    {
      key: "name",
      header: "Jenis",
      primary: true,
      cell: (t) => (
        <div className="min-w-0">
          <p className="font-medium text-ink">
            {t.name} {!t.is_active ? <Badge tone="neutral">Nonaktif</Badge> : null}
          </p>
          <p className="text-[11px] text-stone-400">
            {t.code}
            {t.system_key ? " · bawaan" : ""}
          </p>
        </div>
      ),
    },
    { key: "category", header: "Dihitung sebagai", cell: (t) => <Badge tone={t.category === "sakit" ? "warning" : t.category === "izin" ? "info" : "success"}>{data?.categories[t.category] ?? t.category}</Badge> },
    { key: "quota", header: "Jatah/tahun", align: "right", cell: (t) => (t.uses_balance ? <span className="tabular">{formatNumber(t.annual_quota)} hari</span> : <span className="text-stone-400">Tanpa saldo</span>) },
    {
      key: "rules",
      header: "Aturan",
      hideOnMobile: true,
      cell: (t) => (
        <span className="text-xs text-stone-600">
          {[t.requires_attachment ? "wajib lampiran" : null, t.allow_half_day ? "boleh ½ hari" : null, t.max_days_per_request ? `maks ${t.max_days_per_request} hari` : null, t.min_notice_days ? `H-${t.min_notice_days}` : null].filter(Boolean).join(" · ") || "—"}
        </span>
      ),
    },
    { key: "used", header: "Dipakai", align: "right", hideOnMobile: true, cell: (t) => <span className="tabular text-stone-600">{formatNumber(t.leaves_count)}×</span> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (t) =>
        can("leaves.types") ? (
          <div className="flex justify-end gap-1">
            <Button variant="ghost" size="icon-sm" aria-label={`Ubah ${t.name}`} onClick={() => setEditing(t)}>
              <Icons.pencil />
            </Button>
            {!t.system_key ? (
              <Button variant="ghost" size="icon-sm" aria-label={`Hapus ${t.name}`} onClick={() => remove(t)}>
                <Icons.trash />
              </Button>
            ) : null}
          </div>
        ) : null,
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader
        title="Jenis Cuti"
        summary="Daftar jenis cuti, izin, dan sakit beserta jatah dan aturannya. Kebijakan saldo umum ada di Pengaturan Modul › Cuti & Lembur."
        actions={
          <Can ability="leaves.types">
            <Button onClick={() => setEditing("new")}>
              <Icons.plus /> Jenis baru
            </Button>
          </Can>
        }
      />
      <Card className="overflow-hidden">
        <div className="space-y-3 border-b border-line p-3 sm:p-4">
          <FilterChips
            label="Kategori"
            value={category}
            onChange={(value) => update({ category: value })}
            chips={[{ value: "", label: "Semua", count: data?.types.length }, ...Object.entries(data?.categories ?? {}).map(([value, label]) => ({ value, label, count: data?.types.filter((t) => t.category === value).length }))]}
          />
          <Toolbar>
            <SearchInput value={get("search")} onChange={(value) => update({ search: value })} placeholder="Cari kode atau nama..." className="min-w-0 flex-1" />
            <Select
              aria-label="Status"
              value={status}
              onChange={(e) => update({ status: e.target.value })}
              options={[
                { value: "", label: "Semua status" },
                { value: "active", label: "Aktif" },
                { value: "inactive", label: "Nonaktif" },
              ]}
              className="sm:w-40"
            />
          </Toolbar>
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable rows={types} columns={columns} rowKey={(t) => t.id} loading={isLoading} caption="Jenis cuti" empty={<EmptyState icon={Icons.calendar} title="Tidak ada jenis yang cocok" />} />
        )}
      </Card>
      {editing && data ? <LeaveTypeForm type={editing === "new" ? null : editing} categories={data.categories} onClose={() => setEditing(null)} /> : null}
    </div>
  );
}

function LeaveTypeForm({ type, categories, onClose }: { type: LeaveType | null; categories: Record<string, string>; onClose: () => void }) {
  const action = useAdminAction({ followRedirect: false });
  const [v, setV] = useState({
    code: type?.code ?? "",
    name: type?.name ?? "",
    category: type?.category ?? "cuti",
    uses_balance: type?.uses_balance ?? false,
    annual_quota: type?.annual_quota != null ? String(Number(type.annual_quota)) : "",
    requires_attachment: type?.requires_attachment ?? false,
    allow_half_day: type?.allow_half_day ?? true,
    max_days_per_request: type?.max_days_per_request != null ? String(type.max_days_per_request) : "",
    min_notice_days: type?.min_notice_days != null ? String(type.min_notice_days) : "",
    is_active: type?.is_active ?? true,
  });
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const set = <K extends keyof typeof v>(key: K, value: (typeof v)[K]) => setV((prev) => ({ ...prev, [key]: value }));
  const system = Boolean(type?.system_key);

  const submit = () => {
    action.mutate(
      {
        method: type ? "PUT" : "POST",
        path: type ? `/admin/leave-types/${type.id}` : "/admin/leave-types",
        body: { ...v, annual_quota: v.annual_quota || null, max_days_per_request: v.max_days_per_request || null, min_notice_days: v.min_notice_days || null },
      },
      { onSuccess: onClose, onError: (e) => setErrors(e.errors ?? {}) },
    );
  };

  return (
    <Modal
      open
      size="lg"
      onOpenChange={(open) => (!open ? onClose() : undefined)}
      title={type ? `Ubah ${type.name}` : "Jenis cuti baru"}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Batal
          </Button>
          <Button onClick={submit} loading={action.isPending}>
            <Icons.check /> Simpan
          </Button>
        </>
      }
    >
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Field label="Kode" hint="Singkat, mis. CM untuk cuti menikah." error={errors.code?.[0]} required>
          <Input maxLength={20} value={v.code} onChange={(e) => set("code", e.target.value.toUpperCase())} />
        </Field>
        <Field label="Nama" error={errors.name?.[0]} required>
          <Input maxLength={80} value={v.name} onChange={(e) => set("name", e.target.value)} />
        </Field>
        <Field label="Dihitung sebagai" hint={system ? "Jenis bawaan: tidak bisa diubah." : "Menentukan kolom di rekap absensi."} error={errors.category?.[0]} required>
          <Select value={v.category} disabled={system} onChange={(e) => set("category", e.target.value as LeaveType["category"])} options={Object.entries(categories).map(([value, label]) => ({ value, label }))} />
        </Field>
        <Field label="Jatah per tahun (hari)" hint="Isi bila memakai saldo." error={errors.annual_quota?.[0]}>
          <Input type="number" inputMode="decimal" min={0} step="0.5" placeholder="mis. 12" value={v.annual_quota} disabled={!v.uses_balance} onChange={(e) => set("annual_quota", e.target.value)} />
        </Field>
        <Field label="Maks hari sekali ajukan" error={errors.max_days_per_request?.[0]}>
          <Input type="number" inputMode="numeric" min={1} placeholder="tanpa batas" value={v.max_days_per_request} onChange={(e) => set("max_days_per_request", e.target.value)} />
        </Field>
        <Field label="Ajukan paling lambat H-" hint="Berlaku untuk pengajuan karyawan." error={errors.min_notice_days?.[0]}>
          <Input type="number" inputMode="numeric" min={0} placeholder="0" value={v.min_notice_days} onChange={(e) => set("min_notice_days", e.target.value)} />
        </Field>
        <div className="space-y-2 sm:col-span-2">
          <Checkbox checked={v.uses_balance} disabled={system} onChange={(e) => set("uses_balance", e.target.checked)} label="Memotong saldo cuti" description="Saldo = jatah (+ sisa tahun lalu + penyesuaian) − cuti bersama − cuti disetujui." />
          <Checkbox checked={v.requires_attachment} onChange={(e) => set("requires_attachment", e.target.checked)} label="Wajib lampiran" description="Mis. surat dokter untuk sakit." />
          <Checkbox checked={v.allow_half_day} onChange={(e) => set("allow_half_day", e.target.checked)} label="Boleh setengah hari" />
          <Checkbox checked={v.is_active} onChange={(e) => set("is_active", e.target.checked)} label="Aktif" />
        </div>
      </div>
    </Modal>
  );
}

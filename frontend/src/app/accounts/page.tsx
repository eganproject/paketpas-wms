"use client";

import Link from "next/link";
import { useState } from "react";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { Modal } from "@/components/ui/dialog";
import { ErrorState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { FilterBar } from "@/components/ui/filter-bar";
import { useQueryState } from "@/hooks/use-query-state";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import type { OptionRow } from "@/components/manufacturing/kit";
import type { AccountBalanceRow } from "@/components/manufacturing/types";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatRupiah } from "@/lib/format";

interface Data {
  accounts: AccountBalanceRow[];
  types: OptionRow[];
}

function AccountModal({ account, types, onClose }: { account: AccountBalanceRow | null; types: OptionRow[]; onClose: () => void }) {
  const action = useAdminAction();
  const form = useForm({
    code: account?.code ?? "",
    name: account?.name ?? "",
    type: account?.type ?? "expense",
    description: account?.description ?? "",
    is_active: account?.is_active ?? true,
  });
  const system = !!account?.system_key;
  const submit = () =>
    action.mutate(
      { method: account ? "PUT" : "POST", path: account ? `/admin/accounts/${account.id}` : "/admin/accounts", body: form.values },
      { onError: (error) => form.setErrors(error.errors), onSuccess: onClose },
    );

  return (
    <Modal
      open
      onOpenChange={(open) => (!open ? onClose() : null)}
      title={account ? `Ubah Akun ${account.code}` : "Tambah Akun"}
      description={system ? "Akun sistem dipakai jurnal otomatis: tipenya dikunci dan selalu aktif." : undefined}
      footer={
        <>
          <Button variant="secondary" onClick={onClose}>
            Batal
          </Button>
          <Button variant="primary" onClick={submit} loading={action.isPending}>
            <Icons.check /> Simpan
          </Button>
        </>
      }
    >
      <form
        noValidate
        className="grid grid-cols-1 gap-4 sm:grid-cols-2"
        onSubmit={(e) => {
          e.preventDefault();
          submit();
        }}
      >
        <Field label="Kode" required hint="Mis. 6-1500" error={form.error("code")}>
          <Input value={form.values.code} onChange={(e) => form.set("code", e.target.value)} className="font-mono" maxLength={20} />
        </Field>
        <Field label="Tipe" required error={form.error("type")}>
          <Select value={form.values.type} onChange={(e) => form.set("type", e.target.value as AccountBalanceRow["type"])} options={types} disabled={system} />
        </Field>
        <Field label="Nama akun" required className="sm:col-span-2" error={form.error("name")}>
          <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} maxLength={255} />
        </Field>
        <Field label="Keterangan" className="sm:col-span-2" error={form.error("description")}>
          <Input value={form.values.description} onChange={(e) => form.set("description", e.target.value)} maxLength={255} />
        </Field>
        {!system ? <Checkbox checked={form.values.is_active} onChange={(e) => form.set("is_active", e.target.checked)} label="Akun aktif" description="Akun nonaktif tidak muncul di form jurnal umum." /> : null}
      </form>
    </Modal>
  );
}

export default function AccountsPage() {
  const { get } = useQueryState();
  const type = get("type");
  const term = get("search").trim().toLowerCase();
  const status = get("status");
  const [editing, setEditing] = useState<AccountBalanceRow | null | undefined>(undefined);
  const { data, isLoading, error, refetch } = useAdminPage<Data>("/admin/accounts");
  // Bagan akun kecil dan tidak berhalaman, jadi disaring di peramban.
  const rows = (data?.accounts ?? []).filter(
    (a) =>
      (!type || a.type === type) &&
      (!term || a.code.toLowerCase().includes(term) || a.name.toLowerCase().includes(term)) &&
      (!status || (status === "active" && a.is_active) || (status === "inactive" && !a.is_active) || (status === "system" && Boolean(a.system_key))),
  );
  const typeLabel = (value: string) => data?.types.find((t) => t.value === value)?.label ?? value;

  return (
    <div className="space-y-5">
      <PageHeader
        title="Bagan Akun"
        summary="Daftar akun dan saldonya hari ini. Akun bertanda Sistem dipakai jurnal otomatis."
        actions={
          <Can ability="accounts.update">
            <Button variant="primary" onClick={() => setEditing(null)}>
              <Icons.plus /> Tambah Akun
            </Button>
          </Can>
        }
      />
      <Card className="overflow-hidden">
        <div className="border-b border-line p-3 sm:p-4">
          <FilterBar
            search="Cari kode atau nama akun…"
            chips={{ key: "type", label: "Tipe", chips: data?.types ?? [] }}
            filters={[
              {
                kind: "select",
                key: "status",
                label: "Status",
                primary: true,
                options: [
                  { value: "active", label: "Aktif" },
                  { value: "inactive", label: "Nonaktif" },
                  { value: "system", label: "Akun sistem" },
                ],
              },
            ]}
          />
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable<AccountBalanceRow>
            rows={rows}
            rowKey={(a) => a.id}
            loading={isLoading}
            caption="Bagan akun"
            columns={[
              { key: "code", header: "Kode", primary: true, cell: (a) => <span className="font-mono text-sm">{a.code}</span> },
              {
                key: "name",
                header: "Nama",
                cell: (a) => (
                  <Link href={`/accounts/detail?id=${a.id}`} className="font-medium text-ink hover:underline">
                    {a.name}
                    {a.system_key ? <Badge tone="neutral" className="ml-2">Sistem</Badge> : null}
                    {!a.is_active ? <Badge tone="warning" className="ml-2">Nonaktif</Badge> : null}
                  </Link>
                ),
              },
              { key: "type", header: "Tipe", cell: (a) => typeLabel(a.type), hideOnMobile: true },
              { key: "balance", header: "Saldo", align: "right", cell: (a) => <span className={a.balance < 0 ? "text-red-600" : undefined}>{formatRupiah(a.balance)}</span> },
              {
                key: "edit",
                header: "",
                align: "right",
                cell: (a) => (
                  <Can ability="accounts.update">
                    <Button variant="ghost" size="sm" onClick={() => setEditing(a)} aria-label={`Ubah ${a.name}`}>
                      <Icons.pencil />
                    </Button>
                  </Can>
                ),
              },
            ]}
          />
        )}
      </Card>
      {editing !== undefined && data ? <AccountModal key={editing?.id ?? "new"} account={editing} types={data.types} onClose={() => setEditing(undefined)} /> : null}
    </div>
  );
}

"use client";

import { useState, type FormEvent } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { PageHeader } from "@/components/ui/page-header";
import { Tabs } from "@/components/ui/tabs";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatRupiah } from "@/lib/format";

interface TaxRow {
  upper_limit: number | null;
  rate: number;
}

interface TaxTable {
  code: string;
  label: string;
  is_custom: boolean;
  rows: TaxRow[];
}

interface TaxIndex {
  tables: TaxTable[];
  ptkp: Record<string, string>;
  source: string;
}

export default function PayrollTaxPage() {
  const { data, isLoading, error, refetch } = useAdminPage<TaxIndex>("/admin/payroll-tax");

  if (error) {
    return (
      <Card>
        <ErrorState error={error} onRetry={() => refetch()} />
      </Card>
    );
  }
  if (isLoading || !data) return <PageSkeleton />;

  const byCategory = Object.entries(data.ptkp).reduce<Record<string, string[]>>((acc, [status, cat]) => {
    (acc[cat] ??= []).push(status);
    return acc;
  }, {});

  return (
    <div className="space-y-5">
      <PageHeader
        title="Tabel Pajak"
        summary={`Tarif efektif rata-rata (TER) PPh 21 bulanan dan tarif Pasal 17 untuk masa pajak terakhir. Bawaan: ${data.source}`}
      />
      <p className="text-sm text-stone-600">
        Kategori TER: {Object.entries(byCategory).map(([cat, statuses]) => `${cat} = ${statuses.join(", ")}`).join(" · ")}. Bila pemerintah mengubah tarif, perbarui
        tabelnya di sini tanpa menunggu pembaruan aplikasi.
      </p>
      <Card className="p-3 sm:p-4">
        <Tabs
          tabs={data.tables.map((table) => ({
            value: table.code,
            label: (
              <span className="inline-flex items-center gap-1.5">
                {table.label.split(" (")[0]}
                {table.is_custom ? <Badge tone="info">Diubah</Badge> : null}
              </span>
            ),
            content: <TaxTableEditor key={`${table.code}-${table.is_custom}-${table.rows.length}`} table={table} />,
          }))}
        />
      </Card>
    </div>
  );
}

function TaxTableEditor({ table }: { table: TaxTable }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const [editing, setEditing] = useState(false);
  const form = useForm({ rows: table.rows.map((r) => ({ upper_limit: r.upper_limit === null ? "" : String(Number(r.upper_limit)), rate: String(Number(r.rate)) })) });
  const action = useAdminAction({ followRedirect: false });
  const reset = useAdminAction({ followRedirect: false });
  const rows = form.values.rows;
  const unit = table.code === "pasal17" ? "PKP setahun" : "Bruto sebulan";

  const setRow = (index: number, patch: Partial<{ upper_limit: string; rate: string }>) =>
    form.set(
      "rows",
      rows.map((r, i) => (i === index ? { ...r, ...patch } : r)),
    );

  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "PUT", path: `/admin/payroll-tax/${table.code}`, body: { rows: rows.map((r, i) => ({ upper_limit: r.upper_limit === "" || i === rows.length - 1 ? null : r.upper_limit, rate: r.rate })) } },
      { onError: (e) => form.setErrors(e.errors), onSuccess: (r) => (r.flash?.error ? null : setEditing(false)) },
    );
  };

  const restore = async () => {
    const ok = await confirm({ title: "Kembalikan ke tabel bawaan?", description: `${table.label} kembali sesuai aturan bawaan Paketpas.`, confirmLabel: "Kembalikan" });
    if (ok) reset.mutate({ method: "POST", path: "/admin/payroll-tax/reset", body: { table: table.code } });
  };

  return (
    <form onSubmit={submit} noValidate className="space-y-3">
      <CardHeader
        className="border-none px-0 sm:px-0"
        title={table.label}
        description={table.is_custom ? "Memakai tabel yang diubah perusahaan ini." : "Memakai tabel bawaan."}
        action={
          can("payroll.settings") ? (
            editing ? (
              <>
                {/* key berbeda: tanpa itu React memakai ulang tombol "Ubah" sebagai tombol submit
                    di tengah klik, sehingga klik "Ubah" langsung menyimpan tabel. */}
                <Button key="cancel" variant="secondary" size="sm" onClick={() => { form.reset(); setEditing(false); }}>
                  Batal
                </Button>
                <Button key="save" variant="primary" size="sm" type="submit" loading={action.isPending}>
                  Simpan tabel
                </Button>
              </>
            ) : (
              <>
                {table.is_custom ? (
                  <Button key="restore" variant="secondary" size="sm" onClick={restore} loading={reset.isPending}>
                    <Icons.refresh /> Kembalikan bawaan
                  </Button>
                ) : null}
                <Button key="edit" variant="secondary" size="sm" onClick={() => setEditing(true)}>
                  <Icons.pencil /> Ubah
                </Button>
              </>
            )
          ) : null
        }
      />
      <div className="overflow-x-auto">
        <table className="w-full text-sm">
          <caption className="sr-only">{table.label}</caption>
          <thead className="text-left text-xs text-stone-500">
            <tr>
              <th className="py-2 pr-3 font-medium">{unit} lebih dari</th>
              <th className="py-2 pr-3 font-medium">sampai dengan</th>
              <th className="py-2 pr-3 text-right font-medium">Tarif</th>
              {editing ? <th className="py-2" /> : null}
            </tr>
          </thead>
          <tbody>
            {rows.map((row, index) => {
              const lower = index === 0 ? 0 : Number(rows[index - 1].upper_limit || 0);
              const last = index === rows.length - 1;
              return (
                <tr key={index} className="border-t border-line">
                  <td className="py-1.5 pr-3 tabular text-stone-600">{formatRupiah(lower)}</td>
                  <td className="py-1.5 pr-3">
                    {editing && !last ? (
                      <Field error={form.error(`rows.${index}.upper_limit`)}>
                        <MoneyInput aria-label={`Batas atas baris ${index + 1}`} size="sm" className="min-w-36" value={row.upper_limit} onValueChange={(raw) => setRow(index, { upper_limit: raw })} />
                      </Field>
                    ) : last ? (
                      <span className="text-stone-500">tak terbatas</span>
                    ) : (
                      <span className="tabular">{formatRupiah(row.upper_limit)}</span>
                    )}
                  </td>
                  <td className="py-1.5 pr-3 text-right">
                    {editing ? (
                      <Field error={form.error(`rows.${index}.rate`)}>
                        <Input aria-label={`Tarif baris ${index + 1}`} type="number" inputMode="decimal" min={0} max={100} step="0.01" value={row.rate} onChange={(e) => setRow(index, { rate: e.target.value })} className="text-right" />
                      </Field>
                    ) : (
                      <span className="tabular">{Number(row.rate).toLocaleString("id-ID", { maximumFractionDigits: 2 })}%</span>
                    )}
                  </td>
                  {editing ? (
                    <td className="py-1.5">
                      <Button
                        variant="ghost"
                        size="icon-sm"
                        aria-label={`Hapus baris ${index + 1}`}
                        disabled={rows.length <= 1}
                        onClick={() =>
                          form.set(
                            "rows",
                            rows.filter((_, i) => i !== index),
                          )
                        }
                      >
                        <Icons.trash />
                      </Button>
                    </td>
                  ) : null}
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      {editing ? (
        <Button
          variant="secondary"
          size="sm"
          onClick={() => form.set("rows", [...rows.slice(0, -1), { upper_limit: "", rate: rows[rows.length - 1]?.rate ?? "0" }, rows[rows.length - 1]])}
        >
          <Icons.plus /> Tambah lapisan sebelum baris terakhir
        </Button>
      ) : null}
      {form.error("rows") ? <p className="text-sm text-red-600">{form.error("rows")}</p> : null}
    </form>
  );
}

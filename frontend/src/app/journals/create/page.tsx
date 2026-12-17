"use client";

import Link from "next/link";
import { useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { DateInput, Input } from "@/components/ui/input";
import { ItemPicker } from "@/components/manufacturing/item-picker";
import { PageShell, TotalRow, num, rowError } from "@/components/manufacturing/kit";
import { MoneyInput } from "@/components/ui/money-input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { formatRupiah, todayIso } from "@/lib/format";
import { cn } from "@/lib/utils";

interface Data {
  code: string;
  accounts: Array<{ id: number; code: string; name: string; type: string }>;
}

interface Line {
  key: number;
  account_id: string;
  debit: string;
  credit: string;
  memo: string;
}

let nextKey = 1;
const blank = (): Line => ({ key: nextKey++, account_id: "", debit: "", credit: "", memo: "" });

function JournalForm({ data }: { data: Data }) {
  const action = useAdminAction();
  const form = useForm({ date: todayIso(), description: "" });
  const [lines, setLines] = useState<Line[]>(() => [blank(), blank()]);
  const debit = lines.reduce((s, l) => s + num(l.debit), 0);
  const credit = lines.reduce((s, l) => s + num(l.credit), 0);
  const balanced = debit > 0 && Math.abs(debit - credit) < 0.005;
  const update = (key: number, patch: Partial<Line>) => setLines((rows) => rows.map((row) => (row.key === key ? { ...row, ...patch } : row)));

  return (
    <form
      noValidate
      className="space-y-5"
      onSubmit={(e) => {
        e.preventDefault();
        const body = { ...form.values, lines: lines.filter((l) => l.account_id || l.debit || l.credit).map(({ account_id, debit, credit, memo }) => ({ account_id, debit, credit, memo })) };
        action.mutate({ path: "/admin/journals", body }, { onError: (error) => form.setErrors(error.errors) });
      }}
    >
      <Card>
        <CardHeader title="Jurnal Umum" description={`Nomor: ${data.code}. Untuk transaksi di luar sistem, mis. modal awal, sewa, listrik, gaji, atau penyusutan.`} />
        <CardBody className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <Field label="Tanggal" required error={form.error("date")}>
            <DateInput value={form.values.date} onChange={(e) => form.set("date", e.target.value)} />
          </Field>
          <Field label="Keterangan" required className="sm:col-span-2" error={form.error("description")}>
            <Input value={form.values.description} onChange={(e) => form.set("description", e.target.value)} placeholder="Bayar sewa gudang Desember" maxLength={255} />
          </Field>
        </CardBody>
      </Card>
      <Card className="overflow-hidden">
        <CardHeader title="Baris" description="Isi debit atau kredit pada tiap baris. Total keduanya harus sama." />
        {form.errors.lines ? <p className="px-5 pt-3 text-xs font-medium text-red-600">{form.errors.lines.join(" ")}</p> : null}
        <div className="divide-y divide-line">
          {lines.map((line, index) => (
            <div key={line.key} className="grid grid-cols-2 items-start gap-3 px-4 py-3 sm:px-5 lg:grid-cols-[minmax(0,1.3fr)_9.5rem_9.5rem_minmax(0,1fr)_auto] [&>*]:min-w-0">
              <div className="col-span-2 sm:col-span-1">
                <ItemPicker items={data.accounts} value={line.account_id} onChange={(id) => update(line.key, { account_id: id })} placeholder="Pilih akun…" label={`Akun ${index + 1}`} invalid={!!rowError(form.errors, `lines.${index}.account_id`)} />
                {rowError(form.errors, `lines.${index}.account_id`) ? <p className="mt-1 text-xs text-red-600">{rowError(form.errors, `lines.${index}.account_id`)}</p> : null}
              </div>
              <div>
                <MoneyInput inputClassName="text-right" value={line.debit} onValueChange={(v) => update(line.key, { debit: v, credit: v ? "" : line.credit })} placeholder="Debit" aria-label={`Debit ${index + 1}`} />
                {rowError(form.errors, `lines.${index}.debit`) ? <p className="mt-1 text-xs text-red-600">{rowError(form.errors, `lines.${index}.debit`)}</p> : null}
              </div>
              <div>
                <MoneyInput inputClassName="text-right" value={line.credit} onValueChange={(v) => update(line.key, { credit: v, debit: v ? "" : line.debit })} placeholder="Kredit" aria-label={`Kredit ${index + 1}`} />
              </div>
              <div className="col-span-2 sm:col-span-1">
                <Input value={line.memo} onChange={(e) => update(line.key, { memo: e.target.value })} placeholder="Catatan baris" maxLength={255} aria-label={`Catatan ${index + 1}`} />
              </div>
              <div className="col-span-2 flex justify-end lg:col-span-1">
                <Button type="button" variant="ghost" size="sm" aria-label="Hapus baris" onClick={() => setLines((rows) => (rows.length > 2 ? rows.filter((row) => row.key !== line.key) : rows))}>
                  <Icons.trash />
                </Button>
              </div>
            </div>
          ))}
        </div>
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line px-4 py-3 sm:px-5">
          <Button type="button" variant="secondary" size="sm" onClick={() => setLines((rows) => [...rows, blank()])}>
            <Icons.plus /> Tambah Baris
          </Button>
          <div className="min-w-64">
            <TotalRow label="Total debit" value={formatRupiah(debit)} />
            <TotalRow label="Total kredit" value={formatRupiah(credit)} />
            <TotalRow label="Selisih" value={<span className={cn(!balanced && "text-red-600")}>{formatRupiah(debit - credit)}</span>} strong />
          </div>
        </div>
      </Card>
      <div className="flex justify-end gap-2">
        <Button asChild variant="secondary">
          <Link href="/journals">Batal</Link>
        </Button>
        <Button type="submit" variant="primary" loading={action.isPending} disabled={!balanced}>
          <Icons.check /> Simpan Jurnal
        </Button>
      </div>
    </form>
  );
}

export default function JournalCreatePage() {
  return (
    <PageShell<Data> path="/admin/journals/create" back="/journals" backLabel="Jurnal" title={() => "Jurnal Umum"}>
      {(data) => <JournalForm data={data} />}
    </PageShell>
  );
}

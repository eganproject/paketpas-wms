"use client";

import Link from "next/link";
import { Card } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { Field } from "@/components/ui/field";
import { DateInput } from "@/components/ui/input";
import { PageShell, TotalRow } from "@/components/manufacturing/kit";
import type { AccountBalanceRow } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatRupiah } from "@/lib/format";

interface Data {
  to: string;
  rows: AccountBalanceRow[];
  total_debit: number;
  total_credit: number;
}

export default function TrialBalancePage() {
  const { get, update } = useQueryState();
  return (
    <PageShell<Data>
      path="/admin/financial-reports/trial-balance"
      query={get("to") ? { to: get("to") } : undefined}
      back="/journals"
      backLabel="Jurnal"
      title={() => "Neraca Saldo"}
      summary={(d) => `Saldo semua akun per ${formatDate(d.to)}`}
      actions={(d) => (
        <Field label="Per tanggal" className="w-44">
          <DateInput value={d.to} onChange={(e) => update({ to: e.target.value })} />
        </Field>
      )}
    >
      {(d) => (
        <Card className="overflow-hidden">
          <DataTable<AccountBalanceRow>
            rows={d.rows}
            rowKey={(r) => r.id}
            caption="Neraca saldo"
            columns={[
              { key: "code", header: "Kode", primary: true, cell: (r) => <span className="font-mono text-sm">{r.code}</span> },
              {
                key: "name",
                header: "Akun",
                cell: (r) => (
                  <Link href={`/accounts/detail?id=${r.id}`} className="hover:underline">
                    {r.name}
                  </Link>
                ),
              },
              { key: "debit", header: "Debit", align: "right", cell: (r) => (r.debit_balance ? formatRupiah(r.debit_balance) : "") },
              { key: "credit", header: "Kredit", align: "right", cell: (r) => (r.credit_balance ? formatRupiah(r.credit_balance) : "") },
            ]}
            empty={<p className="p-6 text-center text-sm text-stone-500">Belum ada jurnal.</p>}
          />
          <div className="border-t border-line px-5 py-3">
            <TotalRow label="Total debit" value={formatRupiah(d.total_debit)} />
            <TotalRow label="Total kredit" value={formatRupiah(d.total_credit)} strong />
          </div>
        </Card>
      )}
    </PageShell>
  );
}

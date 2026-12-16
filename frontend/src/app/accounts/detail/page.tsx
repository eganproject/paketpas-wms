"use client";

import Link from "next/link";
import { Card } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { DateRangePicker, standardPresets } from "@/components/ui/date-picker";
import { PageShell, TotalRow } from "@/components/manufacturing/kit";
import type { AccountBalanceRow } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatRupiah } from "@/lib/format";

interface LedgerRow {
  id: number;
  date: string;
  entry_id: number;
  code: string | null;
  description: string | null;
  debit: number;
  credit: number;
  balance: number;
}

interface Data {
  account: AccountBalanceRow & { type_label?: string };
  from: string;
  to: string;
  opening_balance: number;
  closing_balance: number;
  rows: LedgerRow[];
}

export default function AccountLedgerPage() {
  const { id, get, update } = useQueryState();
  const query: Record<string, string> = {};
  if (get("from")) query.from = get("from");
  if (get("to")) query.to = get("to");

  return (
    <PageShell<Data>
      path={id ? `/admin/accounts/${id}` : null}
      query={query}
      back="/accounts"
      backLabel="Bagan Akun"
      title={(d) => (d ? `${d.account.code} · ${d.account.name}` : "Buku Besar")}
      summary={(d) => `Buku besar ${d.account.type_label ?? ""}`}
    >
      {(d) => (
        <Card className="overflow-hidden">
          <div className="flex flex-wrap items-end justify-between gap-3 border-b border-line p-3 sm:p-4">
            <DateRangePicker label="Periode" from={d.from} to={d.to} presets={standardPresets({ allowAll: false })} onChange={(next) => update({ from: next.from ?? "", to: next.to ?? "" })} />
            <div className="min-w-56">
              <TotalRow label="Saldo awal" value={formatRupiah(d.opening_balance)} />
              <TotalRow label="Saldo akhir" value={formatRupiah(d.closing_balance)} strong />
            </div>
          </div>
          <DataTable<LedgerRow>
            rows={d.rows}
            rowKey={(r) => r.id}
            caption="Buku besar"
            columns={[
              { key: "date", header: "Tanggal", primary: true, cell: (r) => formatDate(r.date) },
              {
                key: "code",
                header: "Jurnal",
                cell: (r) => (
                  <Link className="font-mono text-sm text-brand-700 hover:underline" href={`/journals/detail?id=${r.entry_id}`}>
                    {r.code}
                  </Link>
                ),
              },
              { key: "desc", header: "Keterangan", cell: (r) => r.description ?? "-", hideOnMobile: true },
              { key: "debit", header: "Debit", align: "right", cell: (r) => (r.debit ? formatRupiah(r.debit) : "") },
              { key: "credit", header: "Kredit", align: "right", cell: (r) => (r.credit ? formatRupiah(r.credit) : "") },
              { key: "balance", header: "Saldo", align: "right", cell: (r) => formatRupiah(r.balance) },
            ]}
            empty={<p className="p-6 text-center text-sm text-stone-500">Tidak ada transaksi di periode ini.</p>}
          />
        </Card>
      )}
    </PageShell>
  );
}

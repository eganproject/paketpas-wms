"use client";

import { Field } from "@/components/ui/field";
import { DateInput } from "@/components/ui/input";
import { PageShell } from "@/components/manufacturing/kit";
import { ReportSection, ReportTotal } from "@/components/manufacturing/report";
import type { AccountBalanceRow } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatRupiah } from "@/lib/format";

interface Data {
  to: string;
  assets: AccountBalanceRow[];
  liabilities: AccountBalanceRow[];
  equity: AccountBalanceRow[];
  current_earnings: number;
  total_assets: number;
  total_liabilities: number;
  total_equity: number;
  difference: number;
}

export default function BalanceSheetPage() {
  const { get, update } = useQueryState();
  return (
    <PageShell<Data>
      path="/admin/financial-reports/balance-sheet"
      query={get("to") ? { to: get("to") } : undefined}
      back="/journals"
      backLabel="Jurnal"
      title={() => "Neraca"}
      summary={(d) => `Posisi per ${formatDate(d.to)}`}
      actions={(d) => (
        <Field label="Per tanggal" className="w-44">
          <DateInput value={d.to} onChange={(e) => update({ to: e.target.value })} />
        </Field>
      )}
    >
      {(d) => {
        const equityRows: AccountBalanceRow[] = [
          ...d.equity,
          ...(d.current_earnings ? [{ id: -1, code: "", name: "Laba tahun berjalan (belum ditutup)", type: "equity" as const, system_key: null, is_active: true, debit: 0, credit: 0, balance: d.current_earnings }] : []),
        ];
        return (
          <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
            <div className="space-y-4">
              <ReportSection title="Aset" rows={d.assets} total={d.total_assets} totalLabel="Total aset" />
            </div>
            <div className="space-y-4">
              <ReportSection title="Kewajiban" rows={d.liabilities} total={d.total_liabilities} totalLabel="Total kewajiban" />
              <ReportSection title="Ekuitas" rows={equityRows} total={d.total_equity} totalLabel="Total ekuitas" />
              <ReportTotal label="Kewajiban + ekuitas" value={d.total_liabilities + d.total_equity} />
              {Math.abs(d.difference) >= 0.01 ? (
                <p className="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-700">Neraca selisih {formatRupiah(d.difference)}. Periksa jurnal umum yang tidak seimbang atau jalankan Jurnal Ulang.</p>
              ) : (
                <p className="rounded-lg bg-emerald-50 px-4 py-3 text-sm text-emerald-700">Neraca seimbang.</p>
              )}
            </div>
          </div>
        );
      }}
    </PageShell>
  );
}

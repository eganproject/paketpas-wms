"use client";

import { DateRangePicker, standardPresets } from "@/components/ui/date-picker";
import { PageShell } from "@/components/manufacturing/kit";
import { ReportSection, ReportTotal } from "@/components/manufacturing/report";
import type { AccountBalanceRow } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate } from "@/lib/format";

interface Data {
  from: string;
  to: string;
  revenue: AccountBalanceRow[];
  cogs: AccountBalanceRow[];
  expenses: AccountBalanceRow[];
  total_revenue: number;
  total_cogs: number;
  gross_profit: number;
  total_expenses: number;
  net_income: number;
}

export default function ProfitLossPage() {
  const { get, update } = useQueryState();
  const query: Record<string, string> = {};
  if (get("from")) query.from = get("from");
  if (get("to")) query.to = get("to");
  return (
    <PageShell<Data>
      path="/admin/financial-reports/profit-loss"
      query={query}
      back="/journals"
      backLabel="Jurnal"
      title={() => "Laba Rugi"}
      summary={(d) => `${formatDate(d.from)} sampai ${formatDate(d.to)}`}
      actions={(d) => <DateRangePicker label="Periode" from={d.from} to={d.to} presets={standardPresets({ allowAll: false })} onChange={(next) => update({ from: next.from ?? "", to: next.to ?? "" })} />}
    >
      {(d) => (
        <div className="mx-auto max-w-3xl space-y-4">
          <ReportSection title="Pendapatan" rows={d.revenue} total={d.total_revenue} totalLabel="Total pendapatan" />
          <ReportSection title="Harga Pokok Penjualan" rows={d.cogs} total={d.total_cogs} totalLabel="Total HPP" />
          <ReportTotal label="Laba kotor" value={d.gross_profit} tone="auto" />
          <ReportSection title="Beban Usaha" rows={d.expenses} total={d.total_expenses} totalLabel="Total beban" />
          <ReportTotal label="Laba bersih" value={d.net_income} tone="auto" />
        </div>
      )}
    </PageShell>
  );
}

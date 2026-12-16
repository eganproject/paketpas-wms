"use client";

import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { ActionButton, PageShell, SourceLink, TotalRow, num } from "@/components/manufacturing/kit";
import type { JournalLineRow, JournalRow } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatDateTime, formatRupiah } from "@/lib/format";
import Link from "next/link";

export default function JournalDetailPage() {
  const { id } = useQueryState();
  return (
    <PageShell<{ journal: JournalRow }>
      path={id ? `/admin/journals/${id}` : null}
      back="/journals"
      backLabel="Jurnal"
      title={(d) =>
        d ? (
          <span className="inline-flex flex-wrap items-center gap-2">
            <span className="font-mono">{d.journal.code}</span>
            {d.journal.voided_at ? <Badge tone="danger">Dibatalkan</Badge> : null}
          </span>
        ) : (
          "Memuat…"
        )
      }
      summary={(d) => `${formatDate(d.journal.date)} · ${d.journal.description}`}
      actions={({ journal }) =>
        journal.is_manual && !journal.voided_at ? (
          <ActionButton ability="journals.create" path={`/admin/journals/${journal.id}/void`} label="Batalkan" icon={<Icons.circleX />} danger confirm={{ title: "Batalkan jurnal ini?", description: "Jurnal tidak lagi dihitung di laporan keuangan." }} />
        ) : null
      }
    >
      {({ journal }) => {
        const lines = journal.lines ?? [];
        return (
          <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
            <Card className="overflow-hidden lg:col-span-2">
              <CardHeader title="Baris Jurnal" />
              <DataTable<JournalLineRow>
                rows={lines}
                rowKey={(l) => l.id}
                caption="Baris jurnal"
                columns={[
                  {
                    key: "account",
                    header: "Akun",
                    primary: true,
                    cell: (l) => (
                      <Link href={`/accounts/detail?id=${l.account_id}`} className="hover:underline">
                        <span className="font-mono text-xs text-stone-500">{l.account?.code}</span> <span className="font-medium text-ink">{l.account?.name}</span>
                        {l.memo ? <p className="text-xs text-stone-500">{l.memo}</p> : null}
                      </Link>
                    ),
                  },
                  { key: "debit", header: "Debit", align: "right", cell: (l) => (num(l.debit) ? formatRupiah(l.debit) : "") },
                  { key: "credit", header: "Kredit", align: "right", cell: (l) => (num(l.credit) ? formatRupiah(l.credit) : "") },
                ]}
              />
              <div className="border-t border-line px-5 py-3">
                <TotalRow label="Total debit" value={formatRupiah(lines.reduce((s, l) => s + num(l.debit), 0))} />
                <TotalRow label="Total kredit" value={formatRupiah(lines.reduce((s, l) => s + num(l.credit), 0))} />
              </div>
            </Card>
            <Card className="lg:self-start">
              <CardHeader title="Keterangan" />
              <CardBody>
                <DescriptionList
                  items={[
                    { label: "Sumber", value: journal.is_manual ? "Jurnal umum" : <SourceLink url={journal.source_url} label={journal.source_label} /> },
                    { label: "Tanggal", value: formatDate(journal.date) },
                    { label: "Dicatat oleh", value: journal.user?.name ?? (journal.is_manual ? "-" : "Otomatis") },
                    { label: "Dibatalkan", value: formatDateTime(journal.voided_at) },
                  ]}
                />
                {!journal.is_manual ? <p className="mt-4 text-xs text-stone-500">Jurnal otomatis mengikuti dokumen asalnya. Untuk mengoreksi, ubah atau batalkan dokumennya.</p> : null}
              </CardBody>
            </Card>
          </div>
        );
      }}
    </PageShell>
  );
}

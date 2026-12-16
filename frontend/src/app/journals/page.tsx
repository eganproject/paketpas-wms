"use client";

import { toOptions } from "@/components/ui/filter-bar";

import { Badge } from "@/components/ui/badge";
import { ActionButton, ListPage } from "@/components/manufacturing/kit";
import type { JournalRow } from "@/components/manufacturing/types";
import { Icons } from "@/components/icons";
import { formatDate, formatRupiah } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface JournalsIndex {
  journals: Paginated<JournalRow>;
  sources?: { value: string; label: string }[];
  accounts?: { id: number; code: string; name: string }[];
}

export default function JournalsPage() {
  return (
    <ListPage<JournalRow, JournalsIndex>
      title="Jurnal"
      summary="Jurnal otomatis dari pembelian, produksi, stok, dan penjualan, ditambah jurnal umum yang dicatat manual."
      path="/admin/journals"
      rows={(d) => d.journals}
      createHref="/journals/create"
      createAbility="journals.create"
      createLabel="Jurnal Umum"
      chipKey="kind"
      chips={[
        { value: "auto", label: "Otomatis" },
        { value: "manual", label: "Jurnal umum" },
      ]}
      searchPlaceholder="Cari nomor atau keterangan…"
      detailHref={(row) => `/admin/journals/${row.id}`}
      emptyTitle="Belum ada jurnal"
      emptyDescription="Jurnal otomatis muncul begitu ada transaksi. Tekan Jurnal Ulang untuk membuat jurnal dari dokumen lama."
      headerActions={
        <ActionButton
          ability="journals.create"
          path="/admin/journals/rebuild"
          label="Jurnal Ulang"
          icon={<Icons.refresh />}
          confirm={{ title: "Buat ulang jurnal otomatis?", description: "Semua jurnal otomatis dihitung ulang dari dokumen asalnya (pembelian, produksi, stok, penjualan). Jurnal umum tidak berubah. Pakai ini sesudah modul Akuntansi baru dinyalakan.", confirmLabel: "Jurnal Ulang" }}
        />
      }
      filters={(data) => [
        { kind: "date", label: "Tanggal", primary: true },
        { kind: "select", key: "source", label: "Sumber", options: data?.sources ?? [], primary: true },
        { kind: "select", key: "account", label: "Akun", options: toOptions(data?.accounts, (a) => `${a.code} ${a.name}`) },
      ]}
      columns={[
        { key: "code", header: "Nomor", primary: true, cell: (j) => <span className={j.voided_at ? "font-mono text-sm text-stone-400 line-through" : "font-mono text-sm"}>{j.code}</span> },
        { key: "date", header: "Tanggal", cell: (j) => formatDate(j.date) },
        { key: "desc", header: "Keterangan", cell: (j) => j.description },
        { key: "source", header: "Sumber", cell: (j) => (j.voided_at ? <Badge tone="danger">Dibatalkan</Badge> : <Badge tone={j.is_manual ? "purple" : "neutral"}>{j.source_label ?? "-"}</Badge>), hideOnMobile: true },
        { key: "total", header: "Total", align: "right", cell: (j) => formatRupiah(j.total) },
      ]}
    />
  );
}

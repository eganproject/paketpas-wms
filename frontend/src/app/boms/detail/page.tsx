"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { DataTable } from "@/components/ui/data-table";
import { ActionButton, PageShell, TotalRow, formatQty, num } from "@/components/manufacturing/kit";
import type { BomItemRow, BomRow } from "@/components/manufacturing/types";
import { useQueryState } from "@/hooks/use-query-state";
import { formatRupiah } from "@/lib/format";

export default function BomDetailPage() {
  const { id } = useQueryState();
  return (
    <PageShell<{ bom: BomRow }>
      path={id ? `/admin/boms/${id}` : null}
      back="/boms"
      backLabel="Resep (BOM)"
      title={(d) => (d ? `Resep ${d.bom.product?.name ?? ""}` : "Memuat…")}
      summary={(d) => `${d.bom.product?.sku ?? ""} · bahan untuk ${formatQty(d.bom.output_quantity, "pcs")}`}
      actions={({ bom }) => (
        <>
          <Can ability="production-orders.create">
            <Button asChild size="sm" variant="primary">
              <Link href={`/production-orders/create?product=${bom.product_id}`}>
                <Icons.factory /> Buat Perintah Produksi
              </Link>
            </Button>
          </Can>
          <Can ability="boms.update">
            <Button asChild size="sm" variant="secondary">
              <Link href={`/boms/detail/edit?id=${bom.id}`}>
                <Icons.pencil /> Ubah
              </Link>
            </Button>
          </Can>
          <ActionButton ability="boms.update" method="DELETE" path={`/admin/boms/${bom.id}`} label="Hapus" icon={<Icons.trash />} danger confirm={{ title: "Hapus resep ini?", description: "Perintah produksi yang sudah dibuat tidak terpengaruh." }} />
        </>
      )}
    >
      {({ bom }) => {
        const showCost = bom.items?.some((i) => i.material?.cost !== undefined);
        return (
          <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
            <Card className="overflow-hidden lg:col-span-2">
              <CardHeader title="Bahan" description={`Untuk ${formatQty(bom.output_quantity, "pcs")}`} />
              <DataTable<BomItemRow>
                rows={bom.items ?? []}
                rowKey={(i) => i.id}
                caption="Bahan resep"
                columns={[
                  { key: "name", header: "Bahan", primary: true, cell: (i) => <span className="font-medium text-ink">{i.material?.name ?? "-"}</span> },
                  { key: "qty", header: "Jumlah", align: "right", cell: (i) => formatQty(i.quantity, i.material?.unit) },
                  { key: "per", header: "Per pcs", align: "right", cell: (i) => formatQty(num(i.quantity) / Math.max(1, bom.output_quantity), i.material?.unit), hideOnMobile: true },
                  { key: "stock", header: "Stok bahan", align: "right", cell: (i) => formatQty(i.material?.stock, i.material?.unit), hideOnMobile: true },
                  ...(showCost ? [{ key: "cost", header: "Nilai", align: "right" as const, cell: (i: BomItemRow) => formatRupiah(num(i.quantity) * num(i.material?.cost)) }] : []),
                ]}
              />
            </Card>
            <Card className="lg:self-start">
              <CardHeader title="Ringkasan" />
              <CardBody>
                {bom.standard_cost !== undefined && bom.standard_cost !== null ? (
                  <div className="mb-4">
                    <TotalRow label="Biaya lain per pcs" value={formatRupiah(bom.extra_cost)} />
                    <TotalRow label="HPP standar per pcs" value={formatRupiah(bom.standard_cost)} strong />
                  </div>
                ) : null}
                <DescriptionList
                  items={[
                    { label: "Barang jadi", value: bom.product?.name ?? "-" },
                    { label: "Stok barang jadi", value: formatQty(bom.product?.stock, bom.product?.unit ?? "pcs") },
                    { label: "Catatan", value: bom.note ?? "-" },
                  ]}
                />
              </CardBody>
            </Card>
          </div>
        );
      }}
    </PageShell>
  );
}

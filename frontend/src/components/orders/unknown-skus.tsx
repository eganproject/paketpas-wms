"use client";

import Link from "next/link";
import { useMemo, useState } from "react";
import { toast } from "sonner";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Modal } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { buildUrl } from "@/lib/api";
import { formatNumber } from "@/lib/format";

export interface UnknownSku {
  sku: string;
  product_name: string | null;
  orders: number;
  units: number;
}

function createHref(sku: UnknownSku) {
  const params = new URLSearchParams({ sku: sku.sku });
  if (sku.product_name) params.set("name", sku.product_name);
  return `/products/create?${params.toString()}`;
}

/** Peringatan SKU di resi yang tidak dikenal master barang, plus daftar lengkapnya. */
export function UnknownSkusAlert({
  unknownSkus,
  unmatched,
  query,
  showOrdersButton,
  onShowOrders,
  onPickSku,
  rematchBody,
}: {
  unknownSkus: UnknownSku[];
  unmatched: number;
  query: Record<string, string>;
  showOrdersButton: boolean;
  onShowOrders: () => void;
  onPickSku: (sku: string) => void;
  rematchBody: Record<string, string>;
}) {
  const [all, setAll] = useState(false);
  const [q, setQ] = useState("");
  const rematch = useAdminAction({ followRedirect: false });
  const shown = unknownSkus.slice(0, 12);
  const filtered = useMemo(() => {
    const needle = q.trim().toLowerCase();
    return unknownSkus.filter((s) => !needle || `${s.sku} ${s.product_name ?? ""}`.toLowerCase().includes(needle));
  }, [q, unknownSkus]);

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(unknownSkus.map((s) => s.sku).join("\n"));
      toast.success("SKU tersalin.");
    } catch {
      toast.error("Tidak bisa menyalin ke clipboard.");
    }
  };

  return (
    <div className="rounded-[var(--radius-card)] border border-amber-200 bg-amber-50 p-4" data-unknown-skus>
      <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
        <Icons.warning className="mt-0.5 size-5 shrink-0 text-amber-600" aria-hidden="true" />
        <div className="min-w-0 flex-1">
          <p className="text-sm font-semibold text-amber-900">
            {unknownSkus.length} SKU di resi tidak dikenal sistem · {formatNumber(unmatched)} pesanan terdampak
          </p>
          <p className="mt-0.5 text-xs text-amber-800">
            SKU ini tidak ada di master barang, baik sebagai barang satuan maupun paket bundling. Pesanannya tidak bisa di-QC sampai SKU-nya didaftarkan (atau diperbaiki agar sama persis), lalu dicocokkan ulang.
          </p>
          <div className="mt-3 flex flex-wrap gap-1.5">
            {shown.map((sku) => (
              <span key={sku.sku} className="inline-flex max-w-full items-center gap-1 rounded-lg border border-amber-200 bg-white py-0.5 pl-2 pr-0.5 text-xs">
                <button
                  type="button"
                  onClick={() => onPickSku(sku.sku)}
                  className="min-w-0 truncate font-mono font-medium text-amber-900 hover:underline"
                  title={`${sku.product_name ? `${sku.product_name} · ` : ""}Tampilkan pesanan dengan SKU ini`}
                >
                  {sku.sku}
                </button>
                <span className="shrink-0 text-amber-700" title={`${sku.orders} pesanan, ${sku.units} unit`}>
                  {sku.orders} psn
                </span>
                <Can ability="products.create">
                  <Link href={createHref(sku)} className="inline-flex size-6 shrink-0 items-center justify-center rounded-md text-amber-700 hover:bg-amber-100" aria-label={`Daftarkan ${sku.sku} di master barang`} title={`Daftarkan ${sku.sku} di master barang`}>
                    <Icons.plus className="size-3.5" />
                  </Link>
                </Can>
              </span>
            ))}
            {unknownSkus.length > 12 ? <span className="self-center text-xs text-amber-800">dan {unknownSkus.length - 12} SKU lainnya</span> : null}
            <button type="button" onClick={() => setAll(true)} className="inline-flex items-center gap-1 rounded-lg border border-amber-300 bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900 hover:bg-amber-200">
              <Icons.list className="size-3.5" aria-hidden="true" /> Lihat semua SKU ({unknownSkus.length})
            </button>
          </div>
        </div>
        <div className="flex shrink-0 flex-wrap items-center gap-2">
          {showOrdersButton ? (
            <Button variant="secondary" size="sm" onClick={onShowOrders}>
              Tampilkan pesanannya
            </Button>
          ) : null}
          <Can ability="imports.create">
            <Button size="sm" loading={rematch.isPending} onClick={() => rematch.mutate({ method: "POST", path: "/admin/imports/rematch", body: rematchBody })} title="Setelah SKU didaftarkan di master barang, tekan ini agar pesanan yang sudah masuk ikut tersambung ke barangnya.">
              <Icons.refresh /> Cocokkan Ulang
            </Button>
          </Can>
        </div>
      </div>

      <Modal
        open={all}
        onOpenChange={setAll}
        size="xl"
        title="SKU belum cocok dengan master barang"
        description={`${unknownSkus.length} SKU · ${formatNumber(unmatched)} pesanan terdampak. Mengikuti saringan tanggal, marketplace, kurir, dan pencarian yang sedang aktif.`}
      >
        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
          <Input type="search" aria-label="Cari SKU atau nama barang" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari SKU atau nama barang..." className="min-w-0 flex-1" />
          <div className="flex shrink-0 gap-2">
            <Button variant="secondary" size="sm" onClick={copy} title="Salin semua SKU, satu per baris">
              <Icons.copy /> Salin SKU
            </Button>
            <Button asChild variant="secondary" size="sm">
              <a href={buildUrl("/admin/orders/unknown-skus/export", query)} download title="Unduh daftar SKU ini ke Excel">
                <Icons.spreadsheet /> Excel
              </a>
            </Button>
          </div>
        </div>
        <div className="mt-3 max-h-[55vh] overflow-y-auto rounded-lg border border-line">
          <table className="w-full text-sm">
            <thead className="sticky top-0 bg-white text-left text-xs text-stone-500">
              <tr className="border-b border-line">
                <th scope="col" className="w-10 px-3 py-2 text-right font-normal">No</th>
                <th scope="col" className="px-3 py-2 font-normal">SKU di resi</th>
                <th scope="col" className="w-20 px-3 py-2 text-right font-normal">Pesanan</th>
                <th scope="col" className="hidden w-16 px-3 py-2 text-right font-normal sm:table-cell">Unit</th>
                <th scope="col" className="px-3 py-2 text-right font-normal">Aksi</th>
              </tr>
            </thead>
            <tbody>
              {filtered.map((sku) => (
                <tr key={sku.sku} className="border-b border-line last:border-0">
                  <td className="px-3 py-2 text-right text-stone-400">{unknownSkus.indexOf(sku) + 1}</td>
                  <td className="min-w-0 px-3 py-2">
                    <div className="truncate font-mono font-medium text-ink">{sku.sku}</div>
                    {sku.product_name ? <div className="truncate text-xs text-stone-500">{sku.product_name}</div> : null}
                  </td>
                  <td className="px-3 py-2 text-right tabular">{formatNumber(sku.orders)}</td>
                  <td className="hidden px-3 py-2 text-right tabular text-stone-500 sm:table-cell">{formatNumber(sku.units)}</td>
                  <td className="px-3 py-2 text-right">
                    <div className="inline-flex items-center gap-1">
                      <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => {
                          setAll(false);
                          onPickSku(sku.sku);
                        }}
                      >
                        Pesanan
                      </Button>
                      <Can ability="products.create">
                        <Button asChild variant="secondary" size="sm">
                          <Link href={createHref(sku)}>
                            <Icons.plus /> Daftarkan
                          </Link>
                        </Button>
                      </Can>
                    </div>
                  </td>
                </tr>
              ))}
              {filtered.length === 0 ? (
                <tr>
                  <td colSpan={5} className="px-3 py-6 text-center text-sm text-stone-500">
                    Tidak ada SKU yang cocok.
                  </td>
                </tr>
              ) : null}
            </tbody>
          </table>
        </div>
      </Modal>
    </div>
  );
}

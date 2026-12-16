"use client";

import Link from "next/link";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { formatNumber } from "@/lib/format";

/** Keadaan jalur masuk pesanan toko (OrderController::shopIntake). */
export interface ShopIntake {
  sync_enabled: boolean;
  active_shops: number;
  waiting_unmapped: number;
}

function Notice({ children, action }: { children: React.ReactNode; action?: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-3 rounded-[var(--radius-card)] border border-amber-200 bg-amber-50 p-4 sm:flex-row sm:items-start" data-shop-intake>
      <Icons.warning className="mt-0.5 size-5 shrink-0 text-amber-600" aria-hidden="true" />
      <div className="min-w-0 flex-1 text-sm text-amber-900">{children}</div>
      {action ? <div className="shrink-0">{action}</div> : null}
    </div>
  );
}

const linkClass =
  "inline-flex items-center gap-1 rounded-lg border border-amber-300 bg-amber-100 px-2.5 py-1 text-xs font-medium text-amber-900 hover:bg-amber-200";

/**
 * Pesanan gudang hanya datang dari toko Shopee/TikTok yang terhubung (dan
 * Penjualan Manual). Bila jalur itu belum hidup, atau ada pesanan toko yang
 * menunggu pemetaan SKU (stoknya belum ditahan), halaman Pesanan bilang.
 */
export function ShopIntakeNotice({ intake }: { intake?: ShopIntake | null }) {
  if (!intake) return null;

  const off = !intake.sync_enabled || intake.active_shops === 0;

  return (
    <>
      {off ? (
        <Notice
          action={
            <Can ability="channels.view">
              <Link href="/channels" className={linkClass}>
                Toko Marketplace
              </Link>
            </Can>
          }
        >
          <p className="font-semibold">Pesanan Shopee/TikTok belum masuk otomatis</p>
          <p className="mt-0.5 text-xs text-amber-800">
            {intake.active_shops === 0
              ? "Belum ada toko yang terhubung."
              : "Sinkron marketplace belum dinyalakan di server (CHANNEL_SYNC_ENABLED)."}{" "}
            Sementara itu, catat penjualan lewat tab Penjualan Manual.
          </p>
        </Notice>
      ) : null}

      {intake.waiting_unmapped > 0 ? (
        <Notice
          action={
            <Can ability="channels.view">
              <Link href="/channels/listings" className={linkClass}>
                Petakan SKU
              </Link>
            </Can>
          }
        >
          <p className="font-semibold">{formatNumber(intake.waiting_unmapped)} pesanan toko menunggu pemetaan SKU</p>
          <p className="mt-0.5 text-xs text-amber-800">
            Pesanan ini belum masuk gudang dan stoknya belum ditahan, jadi barangnya bisa terjual dobel di toko lain. Petakan produk marketplace-nya ke barang di Paketpas.
          </p>
        </Notice>
      ) : null}
    </>
  );
}

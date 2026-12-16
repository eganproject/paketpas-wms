"use client";

import { useRef, useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { ApiError, getView } from "@/lib/api";
import { formatNumber } from "@/lib/format";

/** Koli yang ikut pindah (dari StockTransferController::carton). */
export interface TransferCarton {
  id: number;
  code: string;
  product_id: number;
  quantity: number;
  product?: { id: number; sku: string; name: string; unit: string } | null;
}

/**
 * Scan QR koli di form pindah stok. Koli yang cocok (utuh, ada di gudang
 * asal) ditambahkan ke daftar, dan isinya ditambahkan ke baris barangnya
 * lewat `onAdd`/`onRemove`.
 */
export function CartonScan({
  from,
  cartons,
  onAdd,
  onRemove,
  error,
}: {
  from: string;
  cartons: TransferCarton[];
  onAdd: (carton: TransferCarton) => void;
  onRemove: (carton: TransferCarton) => void;
  error?: string;
}) {
  const [code, setCode] = useState("");
  const [message, setMessage] = useState<{ tone: "error" | "ok"; text: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const input = useRef<HTMLInputElement>(null);

  const scan = async () => {
    const value = code.trim();
    if (!value || busy) return;
    setBusy(true);
    setMessage(null);
    try {
      const result = await getView<{ carton: TransferCarton }>("/admin/transfers/carton", { code: value, from });
      const carton = result.data.carton;
      if (cartons.some((c) => c.id === carton.id)) {
        setMessage({ tone: "error", text: `Koli ${carton.code} sudah ada di daftar.` });
      } else {
        onAdd(carton);
        setMessage({ tone: "ok", text: `${carton.code} ditambahkan: ${formatNumber(carton.quantity)} ${carton.product?.unit ?? ""} ${carton.product?.sku ?? ""}` });
      }
    } catch (e) {
      const text = e instanceof ApiError ? (e.errors.code?.[0] ?? e.message) : "Koli tidak bisa dibaca. Coba scan lagi.";
      setMessage({ tone: "error", text });
    } finally {
      setBusy(false);
      setCode("");
      input.current?.focus();
    }
  };

  const total = cartons.reduce((sum, c) => sum + c.quantity, 0);

  return (
    <Card className="overflow-hidden">
      <div className="space-y-3 border-b border-line px-4 py-3.5 sm:px-5">
        <div>
          <h2 className="text-sm font-semibold text-ink">Scan Koli</h2>
          <p className="mt-0.5 text-xs text-stone-500">
            Opsional. Scan QR koli yang ikut dipindah: isinya otomatis masuk ke baris barang, dan riwayat koli mencatat perpindahan gudangnya.
          </p>
        </div>
        <div className="flex gap-2">
          <Input
            ref={input}
            value={code}
            onChange={(e) => setCode(e.target.value)}
            onKeyDown={(e) => {
              if (e.key === "Enter") {
                e.preventDefault();
                scan();
              }
            }}
            placeholder="Scan atau ketik kode koli, mis. KL-2612-000001"
            aria-label="Kode koli"
            className="font-mono"
          />
          <Button type="button" variant="secondary" onClick={scan} loading={busy}>
            <Icons.qr /> Tambah
          </Button>
        </div>
        {message ? (
          <p role={message.tone === "error" ? "alert" : "status"} className={message.tone === "error" ? "text-xs font-medium text-red-600" : "text-xs font-medium text-emerald-600"}>
            {message.text}
          </p>
        ) : null}
        {error ? (
          <p role="alert" className="text-xs font-medium text-red-600">
            {error}
          </p>
        ) : null}
      </div>
      {cartons.length ? (
        <>
          <ul className="divide-y divide-line">
            {cartons.map((carton) => (
              <li key={carton.id} className="flex items-center justify-between gap-3 px-4 py-2.5 sm:px-5">
                <div className="min-w-0">
                  <p className="font-mono text-sm font-semibold text-ink">{carton.code}</p>
                  <p className="truncate text-xs text-stone-500">
                    {carton.product?.sku} · {carton.product?.name}
                  </p>
                </div>
                <div className="flex shrink-0 items-center gap-2">
                  <span className="tabular text-sm text-ink">
                    {formatNumber(carton.quantity)} <span className="text-xs text-stone-400">{carton.product?.unit}</span>
                  </span>
                  <Button type="button" variant="ghost" size="icon-sm" aria-label={`Hapus koli ${carton.code}`} onClick={() => onRemove(carton)} className="text-stone-400 hover:bg-red-50 hover:text-red-600">
                    <Icons.trash />
                  </Button>
                </div>
              </li>
            ))}
          </ul>
          <p className="border-t border-line px-4 py-2.5 text-xs text-stone-500 sm:px-5">
            {formatNumber(cartons.length)} koli · {formatNumber(total)} unit
          </p>
        </>
      ) : null}
    </Card>
  );
}

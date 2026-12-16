"use client";

import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { Input } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { cn } from "@/lib/utils";
import type { ProductRef } from "./shared";

export interface ListingRow {
  id: number;
  channel_account_id: number;
  external_product_id: string;
  external_variant_id: string;
  external_sku: string | null;
  title: string | null;
  variant_name: string | null;
  product_id: number | null;
  match_type: "auto" | "manual" | null;
  channel_price: string | number | null;
  channel_stock: number | null;
  channel_status?: string | null;
  stock_pushed?: number | null;
  stock_pushed_at?: string | null;
  stock_push_error?: string | null;
  price_pushed?: string | number | null;
  last_seen_at?: string | null;
  removed_at: string | null;
  account?: { id: number; name: string; channel?: string; marketplace?: string } | null;
  product?: ProductRef | null;
}

/**
 * Pasangkan listing ke SKU internal (PUT /admin/channels/listings/{id}) dan
 * kembalikan pasangan manual ke otomatis (DELETE .../manual).
 */
export function ListingMapForm({ listing, compact }: { listing: ListingRow; compact?: boolean }) {
  const [sku, setSku] = useState(listing.match_type === "manual" ? (listing.product?.sku ?? "") : "");
  const [error, setError] = useState<string | undefined>();
  const save = useAdminAction({ followRedirect: false });
  const reset = useAdminAction({ followRedirect: false });
  const confirm = useConfirm();
  const label = listing.title || "Tanpa nama";

  const submit = (event: FormEvent) => {
    event.preventDefault();
    setError(undefined);
    save.mutate(
      { method: "PUT", path: `/admin/channels/listings/${listing.id}`, body: { sku } },
      { onError: (e) => (e.isValidation ? setError(e.errors.sku?.[0] ?? e.message) : undefined) },
    );
  };

  const resetToAuto = async () => {
    const ok = await confirm({
      title: "Kembalikan ke pencocokan otomatis?",
      description: "SKU yang dipilih manual untuk produk toko ini dilepas, lalu dicocokkan otomatis lagi.",
      confirmLabel: "Ya, kembalikan",
    });
    if (ok) reset.mutate({ method: "DELETE", path: `/admin/channels/listings/${listing.id}/manual` });
  };

  return (
    <div className={cn("space-y-1", !compact && "w-full")}>
      <div className={cn("flex flex-wrap items-center gap-1.5", compact ? "justify-end" : "")}>
        <form onSubmit={submit} className="flex min-w-0 items-center gap-1.5">
          <Input
            value={sku}
            onChange={(e) => {
              setSku(e.target.value);
              setError(undefined);
            }}
            placeholder="SKU internal"
            aria-label={`SKU internal untuk ${label}`}
            aria-invalid={error ? true : undefined}
            required
            maxLength={100}
            className={cn("h-9 font-mono", compact ? "w-36" : "min-w-0 flex-1")}
          />
          <Button type="submit" size="sm" variant="secondary" loading={save.isPending}>
            <Icons.check /> Simpan SKU
          </Button>
        </form>
        {listing.match_type === "manual" ? (
          <Button type="button" size="sm" variant="ghost" onClick={resetToAuto} loading={reset.isPending} title="Kembali ke cocok otomatis">
            Kembalikan ke otomatis
          </Button>
        ) : null}
      </div>
      {error ? (
        <p role="alert" className={cn("text-xs font-medium text-red-600", compact && "text-right")}>
          {error}
        </p>
      ) : null}
    </div>
  );
}

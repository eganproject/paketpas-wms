"use client";

import { useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";

export interface PurchaseOrderShare {
  pdf_url: string;
  public_url: string | null;
  whatsapp_url: string | null;
  supplier_phone: string | null;
  link_days: number;
}

/**
 * Kirim PO ke pemasok yang tidak memakai Paketpas: unduh PDF, buka WhatsApp
 * dengan pesan terisi, atau salin tautan PDF (bisa dibuka tanpa login).
 */
export function PurchaseOrderShareCard({ share, isDraft }: { share: PurchaseOrderShare; isDraft: boolean }) {
  const [copied, setCopied] = useState(false);

  async function copy() {
    if (!share.public_url) return;
    try {
      await navigator.clipboard.writeText(share.public_url);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    } catch {
      window.prompt("Salin tautan PDF", share.public_url);
    }
  }

  return (
    <Card className="lg:self-start">
      <CardHeader
        title="Kirim ke Pemasok"
        description={
          isDraft
            ? "PO masih draf. Klik Pesan ke Pemasok dulu, lalu kirim lewat WhatsApp."
            : `Pemasok membuka PDF dari tautan tanpa login. Tautan berlaku ${share.link_days} hari.`
        }
      />
      <CardBody className="flex flex-col gap-2">
        {share.whatsapp_url ? (
          <Button asChild variant="primary">
            <a href={share.whatsapp_url} target="_blank" rel="noopener noreferrer">
              <Icons.send /> Kirim lewat WhatsApp
            </a>
          </Button>
        ) : null}
        {share.whatsapp_url && !share.supplier_phone ? (
          <p className="text-xs text-amber-700">Nomor HP pemasok belum diisi: pilih kontaknya sendiri di WhatsApp.</p>
        ) : null}
        <Button asChild variant="secondary">
          <a href={share.pdf_url} download>
            <Icons.download /> Unduh PDF
          </a>
        </Button>
        {share.public_url ? (
          <Button variant="secondary" onClick={copy}>
            <Icons.copy /> <span aria-live="polite">{copied ? "Tautan tersalin" : "Salin tautan PDF"}</span>
          </Button>
        ) : null}
      </CardBody>
    </Card>
  );
}

/** Penanda draf buatan otomatisasi (restock / perencanaan produksi). */
export function originLabel(origin: string | null | undefined): string | null {
  if (origin === "auto_restock") return "Restock otomatis";
  if (origin === "auto_plan") return "Rencana otomatis";
  return null;
}

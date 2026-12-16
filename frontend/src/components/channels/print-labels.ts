"use client";

import { useState } from "react";
import { toast } from "sonner";
import { ApiError, request } from "@/lib/api";
import { base64ToBytes, mergePdfs } from "@/lib/pdf-merge";

export interface LabelsResponse {
  files: Array<{ orders: number[]; pdf: string }>;
  printed: number[];
  pending: string[];
  failed: Record<string, string> | [];
  message: string;
}

/**
 * Cetak label resi massal: server mengambil label semua pesanan yang
 * dipilih (paralel, yang pernah diunduh langsung dari simpanan), peramban
 * menggabungkannya jadi satu PDF lalu membukanya di tab baru untuk dicetak.
 */
export function usePrintLabels() {
  const [pending, setPending] = useState(false);

  const print = async (ids: number[]): Promise<LabelsResponse | null> => {
    // Tab dibuka langsung saat diklik supaya tidak diblokir peramban.
    const tab = typeof window !== "undefined" ? window.open("", "_blank") : null;
    if (tab) {
      tab.document.title = "Menyiapkan label…";
      tab.document.body.innerHTML = '<p style="font-family:sans-serif;padding:24px;color:#57534e">Menyiapkan label resi…</p>';
    }

    setPending(true);
    try {
      const result = await request<LabelsResponse>("POST", "/admin/channels/orders/labels", { ids });
      const failed = Array.isArray(result.failed) ? {} : result.failed;
      const failures = Object.entries(failed);

      if (result.files.length === 0) {
        tab?.close();
        toast.error(result.message, { description: failures.slice(0, 3).map(([id, msg]) => `${id}: ${msg}`).join(" · ") || undefined });
        return result;
      }

      const pdf = await mergePdfs(result.files.map((file) => base64ToBytes(file.pdf)));
      const url = URL.createObjectURL(new Blob([pdf as BlobPart], { type: "application/pdf" }));

      if (tab && !tab.closed) {
        tab.location.href = url;
      } else {
        window.open(url, "_blank");
      }
      // Tab baru butuh waktu memuat; URL dilepas belakangan.
      setTimeout(() => URL.revokeObjectURL(url), 120_000);

      if (failures.length > 0 || result.pending.length > 0) {
        toast.warning(result.message, { description: failures.slice(0, 3).map(([id, msg]) => `${id}: ${msg}`).join(" · ") || undefined });
      } else {
        toast.success(result.message);
      }
      return result;
    } catch (error) {
      tab?.close();
      toast.error(error instanceof ApiError ? error.message : "Label gagal disiapkan. Coba lagi.");
      return null;
    } finally {
      setPending(false);
    }
  };

  return { print, pending };
}

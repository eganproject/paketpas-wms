import { toast } from "sonner";
import type { Flash } from "./types";

/** Kode status bawaan Breeze → kalimat. */
const STATUS_LABELS: Record<string, string> = {
  "profile-updated": "Profil disimpan.",
  "password-updated": "Kata sandi diperbarui.",
  "verification-link-sent": "Tautan verifikasi sudah dikirim ke email.",
};

/** Tampilkan pesan flash Laravel (success/error/status/...) sebagai toast. */
export function showFlash(flash: Flash | undefined | null) {
  if (!flash) return;
  for (const [key, value] of Object.entries(flash)) {
    if (typeof value !== "string" || value.trim() === "") continue;
    if (key === "error") toast.error(value);
    else if (key === "warning") toast.warning(value);
    else if (key === "success" || key === "status") toast.success(STATUS_LABELS[value] ?? value);
    else if (key === "info") toast.info(value);
  }
}

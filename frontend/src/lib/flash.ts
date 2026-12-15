import { toast } from "sonner";
import type { Flash } from "./types";

/** Tampilkan pesan flash Laravel (success/error/status/...) sebagai toast. */
export function showFlash(flash: Flash | undefined | null) {
  if (!flash) return;
  for (const [key, value] of Object.entries(flash)) {
    if (typeof value !== "string" || value.trim() === "") continue;
    if (key === "error") toast.error(value);
    else if (key === "warning") toast.warning(value);
    else if (key === "success" || key === "status") toast.success(value === "profile-updated" ? "Profil disimpan." : value);
    else if (key === "info") toast.info(value);
  }
}

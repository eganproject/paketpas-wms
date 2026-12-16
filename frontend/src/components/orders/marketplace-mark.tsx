import { cn } from "@/lib/utils";

export function marketplaceKey(marketplace: string | null | undefined): string {
  const m = (marketplace ?? "").toLowerCase();
  if (m.includes("tiktok")) return "tiktok";
  if (m.includes("shopee")) return "shopee";
  if (m.includes("tokopedia") || m.includes("tokped")) return "tokopedia";
  if (m.includes("lazada")) return "lazada";
  return "other";
}

/** Tanda kecil marketplace (huruf awal berwarna), pengganti logo resmi. */
export function MarketplaceMark({ marketplace, className }: { marketplace: string | null | undefined; className?: string }) {
  const key = marketplaceKey(marketplace);
  const [letter, tone] =
    key === "shopee"
      ? ["S", "bg-[#ee4d2d] text-white"]
      : key === "tiktok"
        ? ["T", "bg-ink text-white"]
        : key === "tokopedia"
          ? ["T", "bg-[#03ac0e] text-white"]
          : key === "lazada"
            ? ["L", "bg-[#0f146d] text-white"]
            : [(marketplace ?? "").slice(0, 1).toUpperCase() || "?", "bg-stone-200 text-stone-700"];
  return (
    <span
      className={cn("inline-flex size-3.5 shrink-0 items-center justify-center rounded-[4px] text-[9px] font-bold leading-none", tone, className)}
      title={marketplace || "Tanpa marketplace"}
      aria-hidden="true"
    >
      {letter}
    </span>
  );
}

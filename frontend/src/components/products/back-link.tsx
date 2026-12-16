import Link from "next/link";
import { Icons } from "@/components/icons";

/** Tautan kembali di atas judul halaman. */
export function BackLink({ href, children }: { href: string; children: React.ReactNode }) {
  return (
    <Link href={href} className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
      <Icons.chevronLeft className="size-4" aria-hidden="true" /> {children}
    </Link>
  );
}

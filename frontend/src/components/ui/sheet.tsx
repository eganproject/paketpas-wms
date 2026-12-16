"use client";

import { Dialog } from "radix-ui";
import type { ReactNode } from "react";
import { Icons } from "@/components/icons";
import { cn } from "@/lib/utils";

/**
 * Panel detail dari kanan (gaya nomor 5). Di HP tampil penuh layar.
 * Isi: header (breadcrumb + tombol), badan yang bisa digulir, footer aksi.
 */
export function Sheet({
  open,
  onOpenChange,
  title,
  description,
  breadcrumb,
  actions,
  footer,
  children,
  wide,
  onExpand,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: ReactNode;
  description?: ReactNode;
  breadcrumb?: ReactNode;
  actions?: ReactNode;
  footer?: ReactNode;
  children: ReactNode;
  wide?: boolean;
  onExpand?: () => void;
}) {
  return (
    <Dialog.Root open={open} onOpenChange={onOpenChange}>
      <Dialog.Portal>
        <Dialog.Overlay className="fixed inset-0 z-40 bg-stone-900/25 backdrop-blur-[1px] animate-fade-in" />
        <Dialog.Content
          aria-describedby={undefined}
          className={cn(
            "fixed inset-0 z-50 flex flex-col bg-white shadow-2xl outline-none animate-sheet-in",
            "md:inset-y-3 md:right-3 md:left-auto md:rounded-2xl md:border md:border-line",
            wide ? "md:w-[min(56rem,calc(100vw-1.5rem))]" : "md:w-[min(38rem,calc(100vw-1.5rem))]",
          )}
        >
          <div className="flex items-center gap-1 border-b border-line px-3 py-2.5 md:px-4">
            <Dialog.Close className="inline-flex size-9 items-center justify-center rounded-lg text-stone-500 hover:bg-stone-100 hover:text-ink" aria-label="Tutup panel">
              <Icons.close className="size-5" />
            </Dialog.Close>
            {onExpand ? (
              <button type="button" onClick={onExpand} className="hidden size-9 items-center justify-center rounded-lg text-stone-500 hover:bg-stone-100 hover:text-ink md:inline-flex" aria-label="Buka halaman penuh">
                <Icons.maximize className="size-4" />
              </button>
            ) : null}
            {breadcrumb ? <div className="ml-2 min-w-0 flex-1 truncate border-l border-line pl-3 text-[13px] text-stone-500">{breadcrumb}</div> : <div className="flex-1" />}
            {actions}
          </div>
          <div className="px-4 pt-4 md:px-6">
            <Dialog.Title className="text-xl font-semibold tracking-tight text-ink">{title}</Dialog.Title>
            {description ? <div className="mt-1 text-[13px] text-stone-500">{description}</div> : null}
          </div>
          <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-4 pb-6 scrollbar-thin md:px-6">{children}</div>
          {footer ? <div className="flex flex-wrap items-center justify-end gap-2 border-t border-line bg-white px-4 py-3 md:rounded-b-2xl md:px-6 pb-[max(0.75rem,env(safe-area-inset-bottom))]">{footer}</div> : null}
        </Dialog.Content>
      </Dialog.Portal>
    </Dialog.Root>
  );
}

"use client";

import { DropdownMenu as M } from "radix-ui";
import type { ReactNode } from "react";
import { cn } from "@/lib/utils";

export interface MenuItem {
  label: ReactNode;
  onSelect?: () => void;
  href?: string;
  icon?: ReactNode;
  danger?: boolean;
  disabled?: boolean;
  hidden?: boolean;
  separatorBefore?: boolean;
}

export function DropdownMenu({ trigger, items, align = "end" }: { trigger: ReactNode; items: MenuItem[]; align?: "start" | "end" }) {
  const visible = items.filter((i) => !i.hidden);
  if (!visible.length) return null;
  return (
    <M.Root>
      <M.Trigger asChild>{trigger}</M.Trigger>
      <M.Portal>
        <M.Content align={align} sideOffset={6} className="z-50 min-w-48 rounded-xl border border-line bg-white p-1 shadow-lg animate-fade-in">
          {visible.map((item, index) => (
            <div key={index}>
              {item.separatorBefore && index > 0 ? <M.Separator className="my-1 h-px bg-line" /> : null}
              <M.Item
                disabled={item.disabled}
                onSelect={() => {
                  if (item.href) window.location.assign(item.href);
                  item.onSelect?.();
                }}
                className={cn(
                  "flex cursor-pointer select-none items-center gap-2 rounded-lg px-2.5 py-2 text-sm outline-none data-[disabled]:pointer-events-none data-[disabled]:opacity-50 data-[highlighted]:bg-stone-100 [&_svg]:size-4 [&_svg]:text-stone-500",
                  item.danger && "text-red-600 [&_svg]:text-red-500 data-[highlighted]:bg-red-50",
                )}
              >
                {item.icon}
                {item.label}
              </M.Item>
            </div>
          ))}
        </M.Content>
      </M.Portal>
    </M.Root>
  );
}

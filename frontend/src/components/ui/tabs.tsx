"use client";

import { Tabs as T } from "radix-ui";
import type { ReactNode } from "react";
import { cn } from "@/lib/utils";

export function Tabs({
  value,
  onValueChange,
  defaultValue,
  tabs,
  className,
  listClassName,
}: {
  value?: string;
  onValueChange?: (value: string) => void;
  defaultValue?: string;
  tabs: Array<{ value: string; label: ReactNode; content: ReactNode; hidden?: boolean }>;
  className?: string;
  listClassName?: string;
}) {
  const visible = tabs.filter((t) => !t.hidden);
  return (
    <T.Root value={value} onValueChange={onValueChange} defaultValue={defaultValue ?? visible[0]?.value} className={className}>
      <T.List className={cn("-mx-1 flex gap-1 overflow-x-auto border-b border-line px-1 scrollbar-thin", listClassName)}>
        {visible.map((tab) => (
          <T.Trigger
            key={tab.value}
            value={tab.value}
            className="relative shrink-0 px-2.5 py-2.5 text-sm font-medium text-stone-500 transition-colors hover:text-ink data-[state=active]:text-ink data-[state=active]:after:absolute data-[state=active]:after:inset-x-1 data-[state=active]:after:-bottom-px data-[state=active]:after:h-0.5 data-[state=active]:after:rounded-full data-[state=active]:after:bg-ink"
          >
            {tab.label}
          </T.Trigger>
        ))}
      </T.List>
      {visible.map((tab) => (
        <T.Content key={tab.value} value={tab.value} className="pt-4 focus-visible:outline-none">
          {tab.content}
        </T.Content>
      ))}
    </T.Root>
  );
}

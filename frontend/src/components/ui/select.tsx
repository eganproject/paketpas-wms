"use client";

import { Select as S } from "radix-ui";
import { Children, forwardRef, isValidElement, type ReactElement, type ReactNode } from "react";
import { Icons } from "@/components/icons";
import { cn } from "@/lib/utils";
import { controlClass } from "./control";

export interface Option {
  value: string | number;
  label: string;
  disabled?: boolean;
}

type ValueEvent = { target: { value: string; name?: string }; currentTarget: { value: string; name?: string } };

/** Radix tidak boleh memakai "" sebagai nilai pilihan; "" dipetakan ke sini. */
const EMPTY = "__kosong__";

function optionsFromChildren(children: ReactNode): Option[] {
  const out: Option[] = [];
  Children.forEach(children, (child) => {
    if (!isValidElement(child)) return;
    const element = child as ReactElement<{ value?: string | number; children?: ReactNode; disabled?: boolean; label?: string }>;
    if (element.type === "option") {
      const text = typeof element.props.children === "string" || typeof element.props.children === "number" ? String(element.props.children) : (element.props.label ?? String(element.props.value ?? ""));
      out.push({ value: element.props.value ?? text, label: text, disabled: element.props.disabled });
    } else if (element.props.children) {
      out.push(...optionsFromChildren(element.props.children));
    }
  });
  return out;
}

/**
 * Pilihan berbentuk daftar yang seragam di semua peramban dan HP.
 *
 * API-nya sama dengan <select> lama: `value`, `onChange={(e) =>
 * e.target.value}`, `options`, `placeholder` (pilihan bernilai ""), dan anak
 * <option> tetap bisa dipakai.
 */
export const Select = forwardRef<
  HTMLButtonElement,
  {
    value?: string | number | null;
    defaultValue?: string | number;
    onChange?: (event: ValueEvent) => void;
    options?: Option[];
    placeholder?: string;
    children?: ReactNode;
    className?: string;
    disabled?: boolean;
    required?: boolean;
    name?: string;
    id?: string;
    title?: string;
    "aria-label"?: string;
    "aria-labelledby"?: string;
    "aria-invalid"?: boolean | "true" | "false";
    "aria-describedby"?: string;
  }
>(function Select({ value, defaultValue, onChange, options = [], placeholder, children, className, disabled, required, name, ...props }, ref) {
  const items: Option[] = [...(placeholder !== undefined ? [{ value: "", label: placeholder }] : []), ...options, ...optionsFromChildren(children)];
  const hasEmpty = items.some((item) => String(item.value) === "");
  const toRadix = (v: string | number | null | undefined) => {
    const text = v === null || v === undefined ? "" : String(v);
    return text === "" ? (hasEmpty ? EMPTY : "") : text;
  };
  const current = value === undefined ? undefined : toRadix(value);
  const selected = items.find((item) => toRadix(item.value) === (current ?? toRadix(defaultValue)));

  return (
    <>
      <S.Root
        value={current}
        defaultValue={value === undefined ? toRadix(defaultValue) : undefined}
        onValueChange={(next) => {
          const plain = next === EMPTY ? "" : next;
          onChange?.({ target: { value: plain, name }, currentTarget: { value: plain, name } });
        }}
        disabled={disabled}
        required={required}
      >
        <S.Trigger
          ref={ref}
          {...props}
          className={cn(
            controlClass,
            "group flex h-10 items-center justify-between gap-2 text-left data-[state=open]:border-brand-500 data-[state=open]:ring-3 data-[state=open]:ring-brand-500/20",
            className,
          )}
        >
          <span className={cn("min-w-0 flex-1 truncate", (!selected || String(selected.value) === "") && "text-stone-500")}>
            <S.Value placeholder={placeholder ?? "Pilih…"}>{selected?.label}</S.Value>
          </span>
          <S.Icon asChild>
            <Icons.chevronDown className="size-4 shrink-0 text-stone-400 transition-transform group-data-[state=open]:rotate-180" aria-hidden="true" />
          </S.Icon>
        </S.Trigger>
        <S.Portal>
          <S.Content
            position="popper"
            sideOffset={4}
            collisionPadding={12}
            className="z-[70] max-h-[min(22rem,var(--radix-select-content-available-height))] min-w-[var(--radix-select-trigger-width)] overflow-hidden rounded-xl border border-line bg-white shadow-lg animate-fade-in"
          >
            <S.ScrollUpButton className="flex h-6 items-center justify-center text-stone-400">
              <Icons.chevronDown className="size-4 rotate-180" aria-hidden="true" />
            </S.ScrollUpButton>
            <S.Viewport className="p-1">
              {items.map((item) => (
                <S.Item
                  key={`${item.value}`}
                  value={toRadix(item.value) || EMPTY}
                  disabled={item.disabled}
                  className={cn(
                    "relative flex min-h-9 cursor-pointer select-none items-center rounded-lg py-2 pl-8 pr-3 text-sm text-ink outline-none",
                    "data-[highlighted]:bg-stone-100 data-[state=checked]:font-medium data-[disabled]:pointer-events-none data-[disabled]:text-stone-300",
                    String(item.value) === "" && "text-stone-500",
                  )}
                >
                  <S.ItemIndicator className="absolute left-2.5 inline-flex items-center text-brand-600">
                    <Icons.check className="size-4" aria-hidden="true" />
                  </S.ItemIndicator>
                  <S.ItemText>{item.label}</S.ItemText>
                </S.Item>
              ))}
            </S.Viewport>
            <S.ScrollDownButton className="flex h-6 items-center justify-center text-stone-400">
              <Icons.chevronDown className="size-4" aria-hidden="true" />
            </S.ScrollDownButton>
          </S.Content>
        </S.Portal>
      </S.Root>
      {name ? <input type="hidden" name={name} value={value === null || value === undefined ? "" : String(value)} /> : null}
    </>
  );
});

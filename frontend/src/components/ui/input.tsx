import { forwardRef, type InputHTMLAttributes, type TextareaHTMLAttributes } from "react";
import { cn } from "@/lib/utils";
import { controlClass } from "./control";

export { controlClass } from "./control";

export const Input = forwardRef<HTMLInputElement, InputHTMLAttributes<HTMLInputElement>>(function Input({ className, type = "text", ...props }, ref) {
  return <input ref={ref} type={type} className={cn(controlClass, "h-10", type === "file" && "py-2", className)} {...props} />;
});

export const Textarea = forwardRef<HTMLTextAreaElement, TextareaHTMLAttributes<HTMLTextAreaElement>>(function Textarea({ className, rows = 3, ...props }, ref) {
  return <textarea ref={ref} rows={rows} className={cn(controlClass, "py-2 leading-relaxed", className)} {...props} />;
});

export { Select, type Option } from "./select";
export { MoneyInput } from "./money-input";
export { DateInput, MonthInput, DateTimeInput, DateRangePicker } from "./date-picker";

export function Checkbox({ className, label, description, ...props }: InputHTMLAttributes<HTMLInputElement> & { label?: React.ReactNode; description?: React.ReactNode }) {
  const box = (
    <input
      type="checkbox"
      className={cn("size-4 shrink-0 cursor-pointer rounded border-stone-300 accent-brand-500 disabled:cursor-not-allowed", !label && className)}
      {...props}
    />
  );
  if (!label) return box;
  return (
    <label className={cn("flex cursor-pointer items-start gap-2.5 text-sm", className)}>
      <span className="mt-0.5">{box}</span>
      <span>
        <span className="font-medium text-ink">{label}</span>
        {description ? <span className="mt-0.5 block text-[13px] text-stone-500">{description}</span> : null}
      </span>
    </label>
  );
}

import { useId, type ReactNode, cloneElement, isValidElement, type ReactElement } from "react";
import { cn } from "@/lib/utils";

/**
 * Label + kontrol + bantuan + galat. Kontrol anak otomatis mendapat id,
 * aria-invalid, dan aria-describedby.
 */
export function Field({
  label,
  hint,
  error,
  required,
  className,
  children,
  id: idProp,
}: {
  label?: ReactNode;
  hint?: ReactNode;
  error?: string;
  required?: boolean;
  className?: string;
  children: ReactNode;
  id?: string;
}) {
  const generated = useId();
  const id = idProp ?? generated;
  const hintId = hint ? `${id}-hint` : undefined;
  const errorId = error ? `${id}-error` : undefined;

  const control = isValidElement(children)
    ? cloneElement(children as ReactElement<Record<string, unknown>>, {
        id: (children.props as { id?: string }).id ?? id,
        "aria-invalid": error ? true : undefined,
        "aria-describedby": [hintId, errorId].filter(Boolean).join(" ") || undefined,
        required: (children.props as { required?: boolean }).required ?? required,
      })
    : children;

  return (
    <div className={cn("space-y-1.5", className)}>
      {label ? (
        <label htmlFor={id} className="block text-[13px] font-medium text-stone-700">
          {label}
          {required ? <span className="ml-0.5 text-red-500" aria-hidden="true">*</span> : null}
        </label>
      ) : null}
      {control}
      {hint && !error ? (
        <p id={hintId} className="text-xs text-stone-500">
          {hint}
        </p>
      ) : null}
      {error ? (
        <p id={errorId} role="alert" className="text-xs font-medium text-red-600">
          {error}
        </p>
      ) : null}
    </div>
  );
}

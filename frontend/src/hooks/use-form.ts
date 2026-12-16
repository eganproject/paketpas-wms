"use client";

import { useCallback, useState } from "react";
import type { ValidationErrors } from "@/lib/types";

/**
 * State form sederhana + galat validasi Laravel.
 *
 *   const form = useForm({ name: product.name, min_stock: 0 });
 *   <Input value={form.values.name} onChange={(e) => form.set("name", e.target.value)} />
 *   <Field error={form.error("name")} />
 */
export function useForm<T extends Record<string, unknown>>(initial: T) {
  const [values, setValues] = useState<T>(initial);
  const [errors, setErrors] = useState<ValidationErrors>({});
  const [dirty, setDirty] = useState(false);

  const set = useCallback(<K extends keyof T>(key: K, value: T[K]) => {
    setValues((prev) => ({ ...prev, [key]: value }));
    setDirty(true);
    setErrors((prev) => {
      if (!prev[key as string]) return prev;
      const next = { ...prev };
      delete next[key as string];
      return next;
    });
  }, []);

  const error = useCallback(
    (key: string): string | undefined => {
      if (errors[key]) return errors[key][0];
      // Galat baris array: "items.0.qty"
      const nested = Object.keys(errors).find((k) => k.startsWith(`${key}.`));
      return nested ? errors[nested][0] : undefined;
    },
    [errors],
  );

  const reset = useCallback((next?: T) => {
    setValues(next ?? initial);
    setErrors({});
    setDirty(false);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  return { values, setValues, set, errors, setErrors, error, dirty, setDirty, reset };
}

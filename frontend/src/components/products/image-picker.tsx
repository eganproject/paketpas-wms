"use client";

import { useEffect, useId, useRef, useState } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";

/**
 * Pilih/ganti/hapus gambar dengan pratinjau. `remove` true berarti gambar
 * tersimpan akan dihapus saat formulir disimpan (sama dengan remove_image di Blade).
 */
export function ImagePicker({
  savedUrl,
  file,
  remove,
  onChange,
  error,
  label = "Gambar",
}: {
  savedUrl: string | null | undefined;
  file: File | null;
  remove: boolean;
  onChange: (next: { file: File | null; remove: boolean }) => void;
  error?: string;
  label?: string;
}) {
  const id = useId();
  const input = useRef<HTMLInputElement>(null);
  const [objectUrl, setObjectUrl] = useState<string | null>(null);

  useEffect(() => {
    if (!file) {
      setObjectUrl(null);
      return;
    }
    const url = URL.createObjectURL(file);
    setObjectUrl(url);
    return () => URL.revokeObjectURL(url);
  }, [file]);

  const preview = objectUrl ?? (remove ? null : savedUrl ?? null);

  return (
    <div className="space-y-3">
      <div className="flex aspect-square w-full items-center justify-center overflow-hidden rounded-xl bg-stone-50 ring-1 ring-line ring-inset">
        {preview ? (
          <img src={preview} alt="Pratinjau gambar" className="size-full object-contain" />
        ) : (
          <div className="flex flex-col items-center gap-2 text-stone-300">
            <Icons.camera className="size-10" aria-hidden="true" />
            <span className="text-xs text-stone-400">Belum ada gambar</span>
          </div>
        )}
      </div>
      <input
        ref={input}
        id={id}
        type="file"
        accept="image/jpeg,image/png,image/webp"
        className="sr-only"
        aria-label={label}
        aria-invalid={error ? true : undefined}
        onChange={(event) => {
          const picked = event.target.files?.[0] ?? null;
          if (picked) onChange({ file: picked, remove: false });
        }}
      />
      <div className="flex gap-2">
        <Button type="button" variant="secondary" className="flex-1" onClick={() => input.current?.click()}>
          <Icons.upload /> {preview ? "Ganti Gambar" : "Pilih Gambar"}
        </Button>
        {preview ? (
          <Button
            type="button"
            variant="secondary"
            size="icon"
            aria-label="Hapus gambar"
            title="Hapus gambar"
            onClick={() => {
              if (input.current) input.current.value = "";
              onChange({ file: null, remove: Boolean(savedUrl) });
            }}
          >
            <Icons.trash />
          </Button>
        ) : null}
      </div>
      {remove ? <p className="text-[11px] text-amber-700">Gambar akan dihapus saat disimpan.</p> : null}
      {error ? (
        <p role="alert" className="text-xs font-medium text-red-600">
          {error}
        </p>
      ) : null}
    </div>
  );
}

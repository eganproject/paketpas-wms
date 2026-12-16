"use client";

import { useState } from "react";
import { Icons } from "@/components/icons";
import { Input } from "@/components/ui/input";

/** Padanan <x-ui.password-input>: kolom sandi dengan tombol tampil/sembunyi. */
export function PasswordField({
  value,
  onChange,
  label,
  autoComplete,
}: {
  value: string;
  onChange: (value: string) => void;
  label: string;
  autoComplete: string;
}) {
  const [show, setShow] = useState(false);
  return (
    <div className="relative">
      <Input type={show ? "text" : "password"} autoComplete={autoComplete} value={value} onChange={(e) => onChange(e.target.value)} className="pr-10" />
      <button
        type="button"
        onClick={() => setShow((s) => !s)}
        aria-label={show ? `Sembunyikan ${label}` : `Tampilkan ${label}`}
        className="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-stone-400 hover:text-ink"
      >
        {show ? <Icons.eyeOff className="size-4" /> : <Icons.eye className="size-4" />}
      </button>
    </div>
  );
}

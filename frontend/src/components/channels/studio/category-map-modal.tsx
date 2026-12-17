"use client";

import { useEffect, useMemo, useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { toast } from "sonner";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Modal } from "@/components/ui/dialog";
import { Alert } from "@/components/ui/feedback";
import { SearchInput } from "@/components/ui/filters";
import { Input, Select } from "@/components/ui/input";
import { ApiError, getView, send } from "@/lib/api";
import { cn } from "@/lib/utils";
import type { CategorySpec, MappedAttribute, PreviewCategory } from "./types";

const CHANNEL_LABELS: Record<string, string> = { shopee: "Shopee", tiktok_shop: "TikTok Shop" };

/**
 * Petakan kategori sumber ke kategori daun toko tujuan, lengkap dengan isi
 * atribut wajib. Disimpan per marketplace tujuan, jadi cukup sekali untuk
 * semua produk berkategori sama.
 */
export function CategoryMapModal({ category, onClose, onSaved }: { category: PreviewCategory | null; onClose: () => void; onSaved: () => void }) {
  const [search, setSearch] = useState("");
  const [picked, setPicked] = useState<{ id: string; name: string } | null>(null);
  const [values, setValues] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const account = category?.account_id ?? null;

  useEffect(() => {
    if (!category) return;
    const map = category.map;
    setPicked(map ? { id: map.target_category_id, name: map.target_category_name ?? map.target_category_id } : null);
    setValues(Object.fromEntries((map?.attributes ?? []).map((a) => [a.id, a.values[0]?.id ? `id:${a.values[0].id}` : (a.values[0]?.name ?? "")])));
    setSearch(category.source_label && category.source_label !== "Tanpa kategori" ? category.source_label.split(/[>/]/).pop()?.trim() ?? "" : "");
    setError(null);
  }, [category]);

  const categories = useQuery({
    queryKey: ["studio-categories", account, search],
    queryFn: () => getView<{ categories: Array<{ id: string; name: string }> }>("/admin/channels/studio/categories", { account, q: search }),
    enabled: account !== null && search.trim().length >= 2,
    staleTime: 60_000,
  });

  const attributes = useQuery({
    queryKey: ["studio-attributes", account, picked?.id],
    queryFn: () => getView<{ attributes: CategorySpec[] }>("/admin/channels/studio/attributes", { account, category: picked?.id }),
    enabled: account !== null && picked !== null,
    staleTime: 60_000,
  });

  const specs = useMemo(() => attributes.data?.data.attributes ?? [], [attributes.data]);
  const shown = specs.filter((s) => s.required || values[s.id]);
  const optional = specs.filter((s) => !s.required && !values[s.id]);
  const missing = specs.filter((s) => s.required && !(values[s.id] ?? "").trim());

  async function save() {
    if (!category || !picked) return;
    setSaving(true);
    setError(null);
    const payload: MappedAttribute[] = specs
      .filter((s) => (values[s.id] ?? "").trim() !== "")
      .map((s) => {
        const raw = values[s.id];
        const option = raw.startsWith("id:") ? s.values.find((v) => `id:${v.id}` === raw) : undefined;
        return { id: s.id, name: s.name, values: [option ? { id: option.id, name: option.name } : { name: raw.trim() }] };
      });
    try {
      await send("PUT", "/admin/channels/studio/category-maps", {
        source_key: category.source_key,
        source_label: category.source_label,
        account: category.account_id,
        target_category_id: picked.id,
        attributes: payload,
      });
      toast.success("Pemetaan kategori disimpan.");
      onSaved();
    } catch (e) {
      const err = e as ApiError;
      setError(Object.values(err.errors ?? {})[0]?.[0] ?? err.message);
    } finally {
      setSaving(false);
    }
  }

  const list = categories.data?.data.categories ?? [];

  return (
    <Modal
      open={category !== null}
      onOpenChange={(open) => !open && onClose()}
      size="lg"
      title="Petakan kategori"
      description={
        category ? (
          <>
            <span className="font-medium text-ink">{category.source_label}</span> → {CHANNEL_LABELS[category.channel] ?? category.channel}. Berlaku untuk semua produk berkategori ini.
          </>
        ) : null
      }
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>
            Batal
          </Button>
          <Button variant="primary" onClick={save} loading={saving} disabled={!picked || missing.length > 0}>
            Simpan pemetaan
          </Button>
        </>
      }
    >
      <div className="space-y-4">
        {error ? <Alert tone="danger">{error}</Alert> : null}

        <div className="space-y-2">
          <p className="text-sm font-medium text-ink">Kategori di toko tujuan</p>
          {picked ? (
            <div className="flex items-center justify-between gap-2 rounded-lg border border-line bg-stone-50 px-3 py-2 text-sm">
              <span className="min-w-0 truncate">{picked.name}</span>
              <Button variant="ghost" size="sm" onClick={() => setPicked(null)}>
                Ganti
              </Button>
            </div>
          ) : (
            <>
              <SearchInput value={search} onChange={setSearch} placeholder="Cari kategori, mis. kaos pria" autoFocus />
              <div className="max-h-56 overflow-y-auto rounded-lg border border-line scrollbar-thin">
                {search.trim().length < 2 ? (
                  <p className="px-3 py-3 text-[13px] text-stone-500">Ketik minimal 2 huruf. Hanya kategori paling bawah yang bisa dipilih.</p>
                ) : categories.isLoading ? (
                  <p className="px-3 py-3 text-[13px] text-stone-500">Mencari kategori…</p>
                ) : categories.error ? (
                  <p className="px-3 py-3 text-[13px] text-red-600">{(categories.error as ApiError).errors?.q?.[0] ?? (categories.error as Error).message}</p>
                ) : list.length === 0 ? (
                  <p className="px-3 py-3 text-[13px] text-stone-500">Tidak ada kategori yang cocok.</p>
                ) : (
                  list.map((c) => (
                    <button
                      key={c.id}
                      type="button"
                      onClick={() => {
                        setPicked(c);
                        setValues({});
                      }}
                      className="block w-full border-b border-line px-3 py-2 text-left text-sm last:border-0 hover:bg-stone-50"
                    >
                      {c.name}
                    </button>
                  ))
                )}
              </div>
            </>
          )}
        </div>

        {picked ? (
          <div className="space-y-3">
            <div className="flex items-center justify-between">
              <p className="text-sm font-medium text-ink">Atribut</p>
              {missing.length ? <Badge tone="warning">{missing.length} wajib belum diisi</Badge> : specs.length ? <Badge tone="success">Lengkap</Badge> : null}
            </div>
            {attributes.isLoading ? (
              <p className="text-[13px] text-stone-500">Membaca atribut kategori…</p>
            ) : attributes.error ? (
              <p className="text-[13px] text-red-600">{(attributes.error as ApiError).errors?.category?.[0] ?? (attributes.error as Error).message}</p>
            ) : specs.length === 0 ? (
              <p className="text-[13px] text-stone-500">Kategori ini tidak meminta atribut.</p>
            ) : (
              <div className="grid gap-3 sm:grid-cols-2">
                {shown.map((spec) => (
                  <AttributeField key={spec.id} spec={spec} value={values[spec.id] ?? ""} onChange={(v) => setValues((cur) => ({ ...cur, [spec.id]: v }))} />
                ))}
              </div>
            )}
            {optional.length ? (
              <Select
                aria-label="Tambah atribut opsional"
                value=""
                placeholder={`Tambah atribut opsional (${optional.length})`}
                options={optional.map((s) => ({ value: s.id, label: s.name }))}
                onChange={(e) => {
                  const spec = optional.find((s) => s.id === e.target.value);
                  if (spec) setValues((cur) => ({ ...cur, [spec.id]: spec.values[0] ? `id:${spec.values[0].id}` : " " }));
                }}
                className="sm:w-72"
              />
            ) : null}
            <p className="text-xs text-stone-500">
              Atribut yang sama namanya dengan atribut produk sumber diisi otomatis saat terbit. Yang diisi di sini dipakai bila produk tidak punya nilainya.
            </p>
          </div>
        ) : null}
      </div>
    </Modal>
  );
}

function AttributeField({ spec, value, onChange }: { spec: CategorySpec; value: string; onChange: (value: string) => void }) {
  const label = (
    <span className="mb-1 block text-[13px] font-medium text-ink">
      {spec.name}
      {spec.required ? <span className="text-red-600"> *</span> : null}
    </span>
  );
  if (spec.values.length > 0) {
    return (
      <label className="block">
        {label}
        <Select
          aria-label={spec.name}
          value={value}
          placeholder="Pilih"
          options={spec.values.slice(0, 300).map((v) => ({ value: `id:${v.id}`, label: v.name }))}
          onChange={(e) => onChange(e.target.value)}
          className={cn("w-full", spec.required && !value && "ring-1 ring-amber-300")}
        />
      </label>
    );
  }
  return (
    <label className="block">
      {label}
      <Input aria-label={spec.name} value={value.trim() === "" ? "" : value} onChange={(e) => onChange(e.target.value)} placeholder={spec.type === "number" ? "Angka" : "Isi nilai"} />
    </label>
  );
}


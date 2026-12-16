"use client";

import type { FormEvent } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { formatRelative } from "@/lib/format";
import { CardTitle, rupiah, type ChannelAccountRow } from "./shared";

export interface PriceRule {
  id: number;
  scope_key: string;
  markup_percent: string | number;
  markup_amount: string | number;
  rounding_step: number;
  rounding_mode: "up" | "nearest" | "down";
  /** Tidak dikirim tanpa izin fields.cost + fields.profit. */
  min_margin_percent?: string | number | null;
}

const ROUNDING: Array<{ value: string; label: string }> = [
  { value: "up", label: "Ke atas" },
  { value: "nearest", label: "Terdekat" },
  { value: "down", label: "Ke bawah" },
];

const num = (value: unknown) => (value === null || value === undefined || value === "" ? "" : String(Number(value)));

/** Saklar kirim harga satu toko (PUT /admin/channels/prices/{id}/push). */
export function PricePushCard({ account, supportsPush, canUpdate }: { account: ChannelAccountRow; supportsPush: boolean; canUpdate: boolean }) {
  const { can } = useSession();
  const form = useForm({ price_push_enabled: Boolean(account.price_push_enabled), confirm_price_push: false });
  const action = useAdminAction({ followRedirect: false });

  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "PUT", path: `/admin/channels/prices/${account.id}/push`, body: form.values },
      { onError: (error) => (error.isValidation ? form.setErrors(error.errors) : undefined) },
    );
  };

  const errors = [form.error("confirm_price_push"), form.error("price_push_enabled")].filter(Boolean);

  return (
    <Card className="p-4 sm:p-5" data-price-push>
      <CardTitle
        title={`Kirim harga ke ${account.name}`}
        description={
          !supportsPush
            ? "Marketplace toko ini belum mendukung kirim harga."
            : account.price_push_enabled
              ? `Menyala. Terakhir dikirim: ${account.last_price_push_at ? formatRelative(account.last_price_push_at) : "belum pernah"}.`
              : "Mati. Harga hanya dihitung dan dipratinjau, tidak dikirim."
        }
        aside={supportsPush ? <Badge tone={account.price_push_enabled ? "success" : "neutral"}>{account.price_push_enabled ? "Menyala" : "Mati"}</Badge> : null}
      />
      {supportsPush && canUpdate && can("channels.update") ? (
        <form onSubmit={submit} className="mt-4 space-y-3">
          <Checkbox
            label="Kirim harga yang berubah"
            description="Hanya listing yang harganya berubah, per batch, dengan batas panggilan."
            checked={form.values.price_push_enabled}
            onChange={(e) => form.set("price_push_enabled", e.target.checked)}
          />
          {!account.price_push_enabled ? (
            <label className="flex items-start gap-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
              <input
                type="checkbox"
                className="mt-0.5 size-4 shrink-0 accent-brand-500"
                checked={form.values.confirm_price_push}
                onChange={(e) => form.set("confirm_price_push", e.target.checked)}
              />
              <span>Harga di toko boleh diganti harga dari Paketpas, dan aplikasi lain sudah berhenti mengubah harga toko ini.</span>
            </label>
          ) : null}
          {errors.map((message) => (
            <p key={message} role="alert" className="text-xs font-medium text-red-600">
              {message}
            </p>
          ))}
          <div className="flex justify-end">
            <Button type="submit" size="sm" variant="secondary" loading={action.isPending}>
              <Icons.check /> Simpan
            </Button>
          </div>
        </form>
      ) : null}
    </Card>
  );
}

/** Aturan harga satu tingkat: bawaan, satu channel, atau satu toko. */
export function PriceRuleCard({
  scope,
  title,
  hint,
  rule,
  accountId,
  canUpdate,
}: {
  scope: string;
  title: string;
  hint: string;
  rule: PriceRule | null;
  accountId: number;
  canUpdate: boolean;
}) {
  // Margin minimum hanya dikirim Laravel kepada pemegang izin HPP. Bila
  // tersembunyi, isian dikosongkan dan hanya dikirim bila diisi, supaya
  // nilai yang tersimpan tidak terhapus tanpa sengaja.
  const marginHidden = rule !== null && !("min_margin_percent" in rule);
  const form = useForm({
    markup_percent: rule ? num(rule.markup_percent) : "0",
    markup_amount: rule ? num(rule.markup_amount) : "0",
    rounding_step: rule ? String(rule.rounding_step ?? 0) : "0",
    rounding_mode: rule?.rounding_mode ?? "up",
    min_margin_percent: rule && !marginHidden ? num(rule.min_margin_percent) : "",
  });
  const save = useAdminAction({ followRedirect: false });
  const remove = useAdminAction({ followRedirect: false });
  const confirm = useConfirm();

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const { min_margin_percent, ...rest } = form.values;
    const body: Record<string, unknown> = { scope, account: accountId, ...rest };
    if (!marginHidden || min_margin_percent !== "") body.min_margin_percent = min_margin_percent;
    save.mutate({ method: "PUT", path: "/admin/channels/prices/rules", body }, { onError: (error) => (error.isValidation ? form.setErrors(error.errors) : undefined) });
  };

  const destroy = async () => {
    const ok = await confirm({ title: "Hapus aturan harga ini?", description: "Harga untuk tingkat ini kembali mengikuti aturan di atasnya.", confirmLabel: "Ya, hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: "/admin/channels/prices/rules", body: { scope, account: accountId } });
  };

  const scopeError = form.error("scope");

  return (
    <Card className="p-4 sm:p-5" data-rule={scope}>
      <CardTitle title={title} description={hint} aside={rule ? <Badge tone="success">Aktif</Badge> : <Badge>Belum ada</Badge>} />
      {canUpdate ? (
        <>
          <form onSubmit={submit} className="mt-3 grid grid-cols-2 gap-2.5">
            <Field label="Markup %" error={form.error("markup_percent")}>
              <Input type="number" step="0.01" inputMode="decimal" value={form.values.markup_percent} onChange={(e) => form.set("markup_percent", e.target.value)} className="h-9" />
            </Field>
            <Field label="Markup nominal" error={form.error("markup_amount")}>
              <Input type="number" step="1" inputMode="numeric" value={form.values.markup_amount} onChange={(e) => form.set("markup_amount", e.target.value)} className="h-9" />
            </Field>
            <Field label="Kelipatan bulat" error={form.error("rounding_step")}>
              <Input type="number" min={0} step="1" inputMode="numeric" value={form.values.rounding_step} onChange={(e) => form.set("rounding_step", e.target.value)} className="h-9" />
            </Field>
            <Field label="Arah bulat" error={form.error("rounding_mode")}>
              <Select value={form.values.rounding_mode} onChange={(e) => form.set("rounding_mode", e.target.value as PriceRule["rounding_mode"])} options={ROUNDING} className="h-9" />
            </Field>
            <Field
              label="Margin minimum di atas HPP (%)"
              className="col-span-2"
              error={form.error("min_margin_percent")}
              hint={marginHidden ? "Nilai tersimpan hanya terlihat dengan izin HPP; biarkan kosong agar tidak diubah." : undefined}
            >
              <Input
                type="number"
                min={0}
                step="0.01"
                inputMode="decimal"
                value={form.values.min_margin_percent}
                onChange={(e) => form.set("min_margin_percent", e.target.value)}
                placeholder={marginHidden ? "tidak diubah" : "kosong = ikut tingkat di atas"}
                className="h-9"
              />
            </Field>
            {scopeError ? (
              <p role="alert" className="col-span-2 text-xs font-medium text-red-600">
                {scopeError}
              </p>
            ) : null}
            <div className="col-span-2 flex flex-wrap justify-end gap-1">
              {rule ? (
                <Button type="button" variant="ghost" size="sm" onClick={destroy} loading={remove.isPending}>
                  Hapus aturan
                </Button>
              ) : null}
              <Button type="submit" variant="secondary" size="sm" loading={save.isPending}>
                <Icons.check /> Simpan Aturan
              </Button>
            </div>
          </form>
        </>
      ) : rule ? (
        <p className="mt-3 text-sm text-stone-700">
          Markup {Number(rule.markup_percent)}% + {rupiah(rule.markup_amount)}, bulat {rule.rounding_step || "tanpa"}
          {rule.rounding_step ? ` (${rule.rounding_mode})` : ""}.
        </p>
      ) : null}
    </Card>
  );
}

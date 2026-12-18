"use client";

import { useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { MoneyInput } from "@/components/ui/money-input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { formatDateTime } from "@/lib/format";

export type SettingValue = boolean | number | string | null;

export interface SettingData {
  key: string;
  label: string;
  type: "boolean" | "integer" | "decimal" | "select" | "text";
  help: string | null;
  section: string | null;
  default: SettingValue;
  value: SettingValue;
  min: number | null;
  max: number | null;
  suffix: string | null;
  requires: string | null;
  options: Array<{ value: string; label: string }>;
}

export interface ModuleData {
  key: string;
  label: string;
  description: string;
  can_update: boolean;
  settings: SettingData[];
}

export interface SettingChange {
  id: number;
  module: string;
  key: string;
  label: string;
  old_value: string | null;
  new_value: string | null;
  user: string | null;
  created_at: string;
}

/** Nilai form: angka disimpan sebagai teks selama diketik. */
type FormValue = boolean | string;

function toForm(setting: SettingData): FormValue {
  if (setting.type === "boolean") return Boolean(setting.value);
  return setting.value === null || setting.value === undefined ? "" : String(setting.value);
}

function fromForm(setting: SettingData, value: FormValue): SettingValue {
  if (setting.type === "boolean") return Boolean(value);
  if (value === "") return null;
  if (setting.type === "integer" || setting.type === "decimal") return Number(String(value).replace(",", "."));
  return String(value);
}

/** Satu kartu per modul, disimpan per modul supaya galat tidak tercampur. */
export function ModuleSettingsCard({ module }: { module: ModuleData }) {
  const initial = Object.fromEntries(module.settings.map((s) => [s.key, toForm(s)]));
  const [values, setValues] = useState<Record<string, FormValue>>(initial);
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const action = useAdminAction({ followRedirect: false });
  const readOnly = !module.can_update;
  const dirty = module.settings.some((s) => values[s.key] !== initial[s.key]);

  const submit = (event: FormEvent) => {
    event.preventDefault();
    const changed = Object.fromEntries(
      module.settings.filter((s) => values[s.key] !== initial[s.key]).map((s) => [s.key, fromForm(s, values[s.key])]),
    );
    action.mutate(
      { method: "PUT", path: `/admin/settings/${module.key}`, body: { settings: changed } },
      { onError: (e) => setErrors(e.errors ?? {}), onSuccess: () => setErrors({}) },
    );
  };

  const errorFor = (key: string) => errors[key.replace(/\./g, "__")]?.[0] ?? null;
  // Subjudul tampil di setelan pertama tiap kelompok (section).
  const headingAt = new Set(
    module.settings.filter((s, i) => s.section && s.section !== module.settings[i - 1]?.section).map((s) => s.key),
  );

  return (
    <Card id={`modul-${module.key}`}>
      <CardHeader
        title={module.label}
        description={module.description || undefined}
        action={readOnly ? <Badge tone="neutral"><Icons.eye className="size-3" aria-hidden="true" /> Hanya lihat</Badge> : null}
      />
      <form onSubmit={submit} noValidate>
        <CardBody className="space-y-5">
          {errors.settings ? (
            <p role="alert" className="text-sm font-medium text-red-600">
              {errors.settings[0]}
            </p>
          ) : null}
          {module.settings.map((setting) => {
            const parent = setting.requires ? module.settings.find((s) => s.key === setting.requires) : null;
            if (parent && values[parent.key] !== true) return null;
            const heading = headingAt.has(setting.key) ? setting.section : null;
            return (
              <div key={setting.key} className={parent ? "border-l-2 border-line pl-4" : undefined}>
                {heading ? <h3 className="mb-3 text-xs font-semibold tracking-wide text-stone-500 uppercase">{heading}</h3> : null}
                <SettingInput
                  setting={setting}
                  value={values[setting.key]}
                  error={errorFor(setting.key)}
                  disabled={readOnly || action.isPending}
                  onChange={(value) => setValues((current) => ({ ...current, [setting.key]: value }))}
                />
              </div>
            );
          })}
          {readOnly ? null : (
            <div className="flex justify-end gap-2 border-t border-line pt-4">
              <Button type="button" variant="ghost" disabled={!dirty || action.isPending} onClick={() => { setValues(initial); setErrors({}); }}>
                Batalkan
              </Button>
              <Button type="submit" loading={action.isPending} disabled={!dirty}>
                <Icons.check /> Simpan {module.label}
              </Button>
            </div>
          )}
        </CardBody>
      </form>
    </Card>
  );
}

function SettingInput({
  setting,
  value,
  error,
  disabled,
  onChange,
}: {
  setting: SettingData;
  value: FormValue;
  error: string | null;
  disabled: boolean;
  onChange: (value: FormValue) => void;
}) {
  const id = `setting-${setting.key.replace(/\./g, "-")}`;
  const range =
    setting.min !== null && setting.max !== null
      ? `Antara ${setting.min} dan ${setting.max}${setting.suffix ? ` ${setting.suffix}` : ""}.`
      : null;

  if (setting.type === "boolean") {
    return (
      <div>
        <Checkbox
          id={id}
          checked={value === true}
          disabled={disabled}
          onChange={(e) => onChange(e.target.checked)}
          label={setting.label}
          description={setting.help ?? undefined}
        />
        {error ? <p className="mt-1 text-sm text-red-600">{error}</p> : null}
      </div>
    );
  }

  const hint = [setting.help, range].filter(Boolean).join(" ");
  const money = setting.suffix === "Rp" && (setting.type === "integer" || setting.type === "decimal");

  return (
    <Field label={setting.suffix && !money ? `${setting.label} (${setting.suffix})` : setting.label} hint={hint || undefined} error={error ?? undefined} id={id}>
      {setting.type === "select" ? (
        <>
          <Select value={String(value)} disabled={disabled} options={setting.options} onChange={(e) => onChange(e.target.value)} />
          {OPTION_WARNINGS[setting.key]?.[String(value)] ? (
            <p role="note" className="mt-2 flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-xs leading-relaxed text-amber-900 ring-1 ring-inset ring-amber-200">
              <Icons.warning className="mt-px size-3.5 shrink-0" aria-hidden="true" />
              {OPTION_WARNINGS[setting.key][String(value)]}
            </p>
          ) : null}
        </>
      ) : money ? (
        <MoneyInput value={String(value)} disabled={disabled} className="max-w-48" onValueChange={onChange} />
      ) : (
        <Input
          value={String(value)}
          disabled={disabled}
          inputMode={setting.type === "integer" ? "numeric" : setting.type === "decimal" ? "decimal" : undefined}
          className={setting.type === "text" ? undefined : "max-w-40 tabular"}
          onChange={(e) => onChange(e.target.value)}
        />
      )}
    </Field>
  );
}

/** Peringatan yang muncul saat pilihan tertentu dipilih. */
const OPTION_WARNINGS: Record<string, Record<string, string>> = {
  "lots.method": {
    lifo: "LIFO tidak diakui PSAK 14 maupun aturan pajak Indonesia untuk menilai persediaan. Paketpas hanya memakai LIFO untuk urutan ambil barang; HPP dan laporan keuangan tetap rata-rata bergerak.",
  },
};

function display(change: SettingChange, value: string | null): string {
  if (value === null) return "—";
  if (value === "1" || value === "0") return value === "1" ? "Ya" : "Tidak";
  return value;
}

export function SettingChanges({ changes }: { changes: SettingChange[] }) {
  if (!changes.length) return null;
  return (
    <Card>
      <CardHeader title="Riwayat Perubahan" description="30 perubahan terakhir pada pengaturan modul." />
      <ul className="divide-y divide-line">
        {changes.map((change) => (
          <li key={change.id} className="px-4 py-3 text-sm sm:px-5">
            <p className="font-medium text-ink">{change.label}</p>
            <p className="text-stone-600">
              {display(change, change.old_value)} <span aria-hidden="true">→</span>
              <span className="sr-only">menjadi</span> <span className="font-medium text-ink">{display(change, change.new_value)}</span>
            </p>
            <p className="text-xs text-stone-400">
              {change.user ?? "Sistem"} · {formatDateTime(change.created_at)}
            </p>
          </li>
        ))}
      </ul>
    </Card>
  );
}

"use client";

import { MarketplaceMark } from "@/components/channels/shared";
import { Icons } from "@/components/icons";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Select } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { formatDateTime } from "@/lib/format";

type Channel = "shopee" | "tiktok_shop";

interface CredentialField {
  key: string;
  label: string;
  input: string;
  masked: boolean;
  required: boolean;
  source: "database" | "env" | null;
  value: string | null;
  env_value: string | null;
  changed_at: string | null;
  changed_by: string | null;
}

interface CredentialsIndex {
  fields: Partial<Record<Channel, CredentialField[]>>;
  changes: Array<{ id: number; label: string; channel: string; cleared: boolean; by: string; at: string | null }>;
  missing: Record<Channel, string[]>;
  urls: Record<Channel, Array<{ label: string; url: string }>>;
}

const TITLES: Record<Channel, string> = { shopee: "Shopee Open Platform", tiktok_shop: "TikTok Shop Partner Center" };
const CONSOLES: Record<Channel, string> = {
  shopee: "Daftarkan di console Shopee Open Platform (App › Redirect URL Domain dan Push Mechanism › Live Push URL).",
  tiktok_shop: "Daftarkan di TikTok Shop Partner Center (App & Service › Redirect URL dan Webhook).",
};

function statusText(field: CredentialField): string {
  if (field.source === "database") {
    const by = field.changed_at ? ` · diubah ${formatDateTime(field.changed_at)} oleh ${field.changed_by ?? "sistem"}` : "";
    return `Sudah diisi di halaman ini${by}`;
  }
  if (field.source === "env") return "Memakai nilai dari .env server";
  return field.required ? "Belum diisi (wajib)" : "Belum diisi (opsional)";
}

function ChannelForm({ channel, fields, missing, urls }: { channel: Channel; fields: CredentialField[]; missing: string[]; urls: Array<{ label: string; url: string }> }) {
  const initial: Record<string, unknown> = { clear: {} as Record<string, boolean> };
  for (const field of fields) initial[field.input] = field.masked ? "" : (field.value ?? "");
  const form = useForm(initial);
  const action = useAdminAction();
  const clear = (form.values.clear ?? {}) as Record<string, boolean>;

  const submit = (event: React.FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "PUT", path: `/admin/platform/marketplace-credentials/${channel}`, body: form.values },
      {
        onSuccess: () => form.reset({ ...form.values, ...Object.fromEntries(fields.filter((f) => f.masked).map((f) => [f.input, ""])), clear: {} }),
        onError: (e) => form.setErrors(e.errors),
      },
    );
  };

  return (
    <Card className="p-5">
      <form onSubmit={submit} autoComplete="off" data-credentials={channel} className="space-y-4">
        <div className="flex items-start justify-between gap-3">
          <div className="flex items-center gap-2">
            <MarketplaceMark channel={channel} />
            <h2 className="text-sm font-semibold text-ink">{TITLES[channel]}</h2>
          </div>
          {missing.length === 0 ? <Badge tone="success">Lengkap</Badge> : <Badge tone="warning">Belum lengkap</Badge>}
        </div>

        {missing.length > 0 ? (
          <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-900">
            Tombol hubungkan toko belum bisa dipakai klien. Yang belum diisi: {missing.join(", ")}.
          </p>
        ) : null}

        {fields.map((field) => (
          <Field key={field.key} label={field.label} error={form.error(field.input)} hint={statusText(field)}>
            {field.key === "shopee.environment" ? (
              <Select
                value={String(form.values[field.input] ?? "")}
                onChange={(e) => form.set(field.input, e.target.value)}
                placeholder={`Ikuti .env (${field.env_value || "live"})`}
                options={[
                  { value: "live", label: "Live (toko asli)" },
                  { value: "sandbox", label: "Sandbox (uji coba)" },
                ]}
              />
            ) : field.masked ? (
              <Input
                type="password"
                autoComplete="new-password"
                value={String(form.values[field.input] ?? "")}
                onChange={(e) => form.set(field.input, e.target.value)}
                placeholder={field.source ? "Sudah diisi. Ketik untuk mengganti." : "Belum diisi"}
                disabled={Boolean(clear[field.input])}
              />
            ) : (
              <Input
                value={String(form.values[field.input] ?? "")}
                onChange={(e) => form.set(field.input, e.target.value)}
                placeholder={field.env_value ? `Dari .env: ${field.env_value}` : "Belum diisi"}
              />
            )}
          </Field>
        ))}

        {fields.some((f) => f.masked && f.source === "database") ? (
          <div className="space-y-2 rounded-lg border border-line p-3">
            <p className="text-xs text-stone-500">Hapus kunci yang tersimpan (nilai di .env, bila ada, dipakai lagi):</p>
            {fields
              .filter((f) => f.masked && f.source === "database")
              .map((field) => (
                <Checkbox
                  key={field.key}
                  label={`Kosongkan ${field.label}`}
                  checked={Boolean(clear[field.input])}
                  onChange={(e) => form.set("clear", { ...clear, [field.input]: e.target.checked })}
                />
              ))}
          </div>
        ) : null}

        <div className="rounded-xl bg-stone-50 p-3 text-xs">
          <p className="mb-2 text-stone-600">{CONSOLES[channel]}</p>
          <dl className="space-y-1.5">
            {urls.map((row) => (
              <div key={row.label}>
                <dt className="text-stone-500">{row.label}</dt>
                <dd className="break-all font-mono text-ink">{row.url}</dd>
              </div>
            ))}
          </dl>
        </div>

        <div className="flex justify-end">
          <Button type="submit" loading={action.isPending}>
            <Icons.check /> Simpan kunci
          </Button>
        </div>
      </form>
    </Card>
  );
}

export default function MarketplaceCredentialsPage() {
  const { data, isLoading, error, refetch } = useAdminPage<CredentialsIndex>("/admin/platform/marketplace-credentials");

  const header = (
    <PageHeader
      title="Kunci Marketplace"
      summary="Khusus admin platform. Kunci app partner Shopee & TikTok Shop dipakai semua klien untuk menghubungkan tokonya. Rahasia disimpan terenkripsi dan tidak pernah ditampilkan ulang."
    />
  );

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-5">
        {header}
        <PageSkeleton />
      </div>
    );
  }

  const channels = (Object.keys(TITLES) as Channel[]).filter((channel) => data.fields[channel]?.length);

  return (
    <div className="space-y-5">
      {header}
      <Card className="p-4 text-[13px] leading-relaxed text-stone-600">
        Nilai yang diisi di sini mengalahkan .env server. Kolom kunci rahasia yang dibiarkan kosong berarti tidak diubah. Kunci tersimpan terkunci dengan APP_KEY server: jangan ganti APP_KEY, atau kunci harus diisi ulang.
      </Card>

      <div className="grid gap-5 xl:grid-cols-2">
        {channels.map((channel) => (
          <ChannelForm
            // Isian dimulai ulang setelah data dimuat ulang (mis. sesudah simpan).
            key={`${channel}-${data.fields[channel]?.map((f) => `${f.source}${f.changed_at}`).join()}`}
            channel={channel}
            fields={data.fields[channel] ?? []}
            missing={data.missing[channel] ?? []}
            urls={data.urls[channel] ?? []}
          />
        ))}
      </div>

      <Card className="p-5">
        <h2 className="mb-3 text-sm font-semibold text-ink">Riwayat perubahan</h2>
        {data.changes.length === 0 ? (
          <p className="text-xs text-stone-400">Belum ada perubahan dari halaman ini.</p>
        ) : (
          <ul className="space-y-1.5">
            {data.changes.map((change) => (
              <li key={change.id} className="text-xs text-stone-600">
                {change.at ? formatDateTime(change.at) : "—"} · {change.label} ({change.channel}) {change.cleared ? "dikosongkan" : "diisi"} oleh {change.by}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </div>
  );
}

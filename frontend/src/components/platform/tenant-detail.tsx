"use client";

import type { FormEvent, ReactNode } from "react";
import {
  INVOICE_TONE,
  SUBSCRIPTION_TONE,
  UsageMeterRow,
  invoicePeriodLabel,
  planPrice,
  rupiah,
  type InvoiceData,
  type PlanData,
  type SubscriptionData,
  type UsageRow,
} from "@/components/billing/shared";
import { Icons } from "@/components/icons";
import { OneTimeInvoiceForm, OpenInvoiceActions, PlanChangeForm, SubscriptionActions } from "@/components/platform/billing-actions";
import { EditTenantForm, type TenantData, type TenantModuleState } from "@/components/platform/tenant-forms";
import { useSession } from "@/components/session";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader, DescriptionList } from "@/components/ui/card";
import { Bars } from "@/components/ui/charts";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { DateInput, Input, Select, Textarea } from "@/components/ui/input";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { Tabs } from "@/components/ui/tabs";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useForm } from "@/hooks/use-form";
import { dateInputValue, formatDate, formatDateTime, formatNumber, formatRelative } from "@/lib/format";

interface UserRow {
  id: number;
  name: string;
  email: string;
  is_active: boolean;
  last_login_at: string | null;
  created_at: string | null;
  role?: { id: number; name: string } | null;
}

interface StoreRow {
  id: number;
  channel: string;
  name: string;
  status: string;
  is_active: boolean;
  last_order_poll_at: string | null;
  last_webhook_at: string | null;
}

interface AuditRow {
  id: number;
  action: string;
  description: string;
  user_name: string | null;
  created_at: string | null;
}

interface EventRow {
  id: number;
  reason: string;
  from_status: string | null;
  to_status: string;
  created_at: string | null;
}

export interface TenantShow {
  tenant: TenantData;
  subscription: SubscriptionData | null;
  modules: TenantModuleState | unknown[];
  usage: UsageRow[];
  users: UserRow[];
  stores: StoreRow[];
  invoices: InvoiceData[];
  events: EventRow[];
  audit: AuditRow[];
  orders: { month: string; label: string; count: number }[];
  plans: PlanData[];
  activity: { last_login_at: string | null; last_order_at: string | null; active_users: number; users_seen_7d: number };
  billing: { open_total: number; paid_total: number; setup_fee_default: number; setup_fee_description: string; default_contract_months: number };
}

const CHANNEL_LABEL: Record<string, string> = { shopee: "Shopee", tiktok: "TikTok Shop" };
const STORE_TONE: Record<string, "success" | "warning" | "neutral"> = { connected: "success", expired: "warning", disconnected: "neutral" };
const STORE_LABEL: Record<string, string> = { connected: "Terhubung", expired: "Perlu sambung ulang", disconnected: "Diputus" };

/** Detail satu klien untuk pemilik Paketpas (halaman /platform/tenants/detail?id=). */
export function TenantDetail({ id }: { id: string }) {
  const { data, isLoading, error, refetch } = useAdminPage<TenantShow>(`/admin/platform/tenants/${id}`);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) {
    return (
      <div className="space-y-3" aria-busy="true">
        <Skeleton className="h-24" />
        <Skeleton className="h-64" />
      </div>
    );
  }

  const { tenant, subscription } = data;
  const modules = Array.isArray(data.modules) ? {} : data.modules;
  const thisMonth = data.orders[data.orders.length - 1]?.count ?? 0;

  return (
    <div className="space-y-5">
      <StatGrid>
        <StatCard
          label="Langganan"
          value={subscription ? <Badge tone={SUBSCRIPTION_TONE[subscription.status] ?? "neutral"}>{subscription.status_label ?? subscription.status}</Badge> : "Tanpa paket"}
          hint={subscription ? `${subscription.plan?.name ?? "-"} · ${rupiah(planPrice(subscription.plan, subscription.billing_cycle))}/${subscription.billing_cycle === "yearly" ? "thn" : "bln"}` : "Tidak dibatasi paket"}
        />
        <StatCard
          label="Kontrak minimal"
          value={tenant.contract_ends_on ? formatDate(tenant.contract_ends_on) : "Belum mulai"}
          hint={`${tenant.contract_months_effective ?? data.billing.default_contract_months} bulan${tenant.in_minimum_contract ? " · masih berjalan" : ""}`}
          tone={tenant.in_minimum_contract ? "brand" : "neutral"}
        />
        <StatCard
          label="Login terakhir"
          value={data.activity.last_login_at ? formatRelative(data.activity.last_login_at) : "Belum pernah"}
          hint={`${formatNumber(data.activity.users_seen_7d)} dari ${formatNumber(data.activity.active_users)} pengguna aktif login 7 hari terakhir`}
        />
        <StatCard
          label="Pesanan bulan ini"
          value={formatNumber(thisMonth)}
          hint={data.activity.last_order_at ? `Terakhir ${formatRelative(data.activity.last_order_at)}` : "Belum ada pesanan"}
        />
        <StatCard label="Belum dibayar" value={rupiah(data.billing.open_total)} tone={data.billing.open_total ? "warning" : "neutral"} hint={`Sudah dibayar ${rupiah(data.billing.paid_total)}`} />
      </StatGrid>

      <Tabs
        tabs={[
          { value: "ringkasan", label: "Ringkasan", content: <SummaryTab data={data} /> },
          { value: "profil", label: "Profil & kontrak", content: <ProfileForm key={`${tenant.id}:${tenant.updated_at ?? ""}`} tenant={tenant} defaultMonths={data.billing.default_contract_months} /> },
          {
            value: "modul",
            label: "Modul & status",
            content: (
              <Card>
                <CardHeader title="Modul, nama, dan status klien" description="Modul yang dimatikan langsung hilang dari menu, halaman, API, dan aplikasi HP klien ini. Datanya tidak dihapus." />
                <CardBody>
                  <EditTenantForm key={`${tenant.id}:${tenant.updated_at ?? ""}:${JSON.stringify(modules)}`} tenant={tenant} modules={modules} />
                </CardBody>
              </Card>
            ),
          },
          { value: "tagihan", label: "Langganan & tagihan", content: <BillingTab data={data} /> },
          { value: "pengguna", label: `Pengguna (${data.users.length})`, content: <UsersTab users={data.users} /> },
          { value: "riwayat", label: "Riwayat", content: <HistoryTab audit={data.audit} events={data.events} /> },
        ]}
      />
    </div>
  );
}

function dash(value: ReactNode) {
  return value === null || value === undefined || value === "" ? <span className="text-stone-400">-</span> : value;
}

function SummaryTab({ data }: { data: TenantShow }) {
  const { tenant } = data;
  const { session } = useSession();
  const catalog = session?.modules ?? [];
  const modules = Array.isArray(data.modules) ? {} : data.modules;
  return (
    <div className="grid gap-4 lg:grid-cols-3">
      <Card className="lg:col-span-1">
        <CardHeader title="Kontak & profil" />
        <CardBody>
          <DescriptionList
            items={[
              { label: "Kode", value: <span className="font-mono">{tenant.slug}</span> },
              { label: "PIC", value: dash(tenant.contact_name) },
              {
                label: "Telepon / WA",
                value: tenant.contact_phone ? (
                  <a className="text-brand-700 hover:underline" href={`https://wa.me/${waNumber(tenant.contact_phone)}`} target="_blank" rel="noreferrer">
                    {tenant.contact_phone}
                  </a>
                ) : (
                  dash(null)
                ),
              },
              { label: "Email", value: tenant.contact_email ? <a className="text-brand-700 hover:underline" href={`mailto:${tenant.contact_email}`}>{tenant.contact_email}</a> : dash(null) },
              { label: "Jenis usaha", value: dash(tenant.business_type) },
              { label: "Kota", value: dash(tenant.city) },
              { label: "Alamat", value: dash(tenant.address) },
              { label: "Klien sejak", value: formatDate(tenant.created_at) },
              { label: "Status akun", value: <Badge tone={tenant.is_active ? "success" : "danger"}>{tenant.is_active ? "Aktif" : "Nonaktif"}</Badge> },
            ]}
          />
          {tenant.notes ? <p className="mt-4 whitespace-pre-line rounded-xl bg-stone-50 p-3 text-sm text-stone-600">{tenant.notes}</p> : null}
        </CardBody>
      </Card>

      <div className="space-y-4 lg:col-span-2">
        <Card>
          <CardHeader title="Pesanan 6 bulan terakhir" description="Jumlah dokumen barang keluar per bulan, sama dengan hitungan batas paket." />
          <CardBody>
            <Bars data={data.orders.map((o) => ({ label: o.label, value: o.count }))} height={180} valueLabel="Pesanan" />
          </CardBody>
        </Card>
        <Card>
          <CardHeader title="Pemakaian dibanding batas paket" />
          <CardBody className="grid gap-4 sm:grid-cols-2">
            {data.usage.map((row) => (
              <UsageMeterRow key={row.metric} row={row} />
            ))}
          </CardBody>
        </Card>
        <Card>
          <CardHeader title="Modul" />
          <CardBody>
            {catalog.length ? (
              <ul className="divide-y divide-line">
                {catalog.map((m) => {
                  const state = modules[m.code];
                  return (
                    <li key={m.code} className="flex items-start justify-between gap-3 py-2.5" data-detail-module={m.code}>
                      <div className="min-w-0">
                        <p className="text-sm font-medium text-ink">{m.label}</p>
                        <p className="text-xs text-stone-500">{m.description}</p>
                        {m.requires?.length ? (
                          <p className="text-xs text-stone-400">Butuh: {m.requires.map((code) => catalog.find((c) => c.code === code)?.label ?? code).join(", ")}</p>
                        ) : null}
                      </div>
                      <span className="flex shrink-0 flex-col items-end gap-1">
                        <Badge tone={state?.enabled ? "success" : "neutral"}>{state?.enabled ? "Terbuka" : "Tertutup"}</Badge>
                        {state && state.source !== "plan" ? (
                          <span className="text-xs text-stone-500">{session?.module_override_labels?.[state.source] ?? state.source}</span>
                        ) : (
                          <span className="text-xs text-stone-400">Ikut paket</span>
                        )}
                      </span>
                    </li>
                  );
                })}
              </ul>
            ) : (
              <p className="text-sm text-stone-400">Belum ada modul berbayar.</p>
            )}
          </CardBody>
        </Card>
        <Card className="overflow-hidden">
          <CardHeader title={`Toko marketplace (${data.stores.length})`} />
          {data.stores.length ? (
            <ul className="divide-y divide-line">
              {data.stores.map((s) => (
                <li key={s.id} className="flex items-center justify-between gap-3 px-4 py-2.5 sm:px-5">
                  <div className="min-w-0">
                    <p className="truncate text-sm font-medium text-ink">{s.name}</p>
                    <p className="text-xs text-stone-500">
                      {CHANNEL_LABEL[s.channel] ?? s.channel}
                      {s.last_order_poll_at ? ` · sinkron ${formatRelative(s.last_order_poll_at)}` : ""}
                    </p>
                  </div>
                  <Badge tone={STORE_TONE[s.status] ?? "neutral"}>{STORE_LABEL[s.status] ?? s.status}</Badge>
                </li>
              ))}
            </ul>
          ) : (
            <p className="px-5 py-6 text-sm text-stone-400">Belum ada toko yang dihubungkan.</p>
          )}
        </Card>
      </div>
    </div>
  );
}

/** Nomor WA internasional dari nomor lokal (08xx -> 628xx). */
function waNumber(phone: string): string {
  const digits = phone.replace(/\D/g, "");
  return digits.startsWith("0") ? `62${digits.slice(1)}` : digits;
}

const PROFILE_KEYS = ["contact_name", "contact_phone", "contact_email", "business_type", "city", "address", "notes", "contract_started_on", "contract_months"] as const;

export function ProfileForm({ tenant, defaultMonths }: { tenant: TenantData; defaultMonths: number }) {
  const form = useForm({
    contact_name: tenant.contact_name ?? "",
    contact_phone: tenant.contact_phone ?? "",
    contact_email: tenant.contact_email ?? "",
    business_type: tenant.business_type ?? "",
    city: tenant.city ?? "",
    address: tenant.address ?? "",
    notes: tenant.notes ?? "",
    contract_started_on: dateInputValue(tenant.contract_started_on),
    contract_months: tenant.contract_months ? String(tenant.contract_months) : "",
  });
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    const body = Object.fromEntries(PROFILE_KEYS.map((key) => [key, form.values[key] === "" ? null : form.values[key]]));
    action.mutate({ method: "PUT", path: `/admin/platform/tenants/${tenant.id}/profile`, body }, { onError: (e) => form.setErrors(e.errors) });
  };
  const monthOptions = [
    { value: "", label: `Bawaan (${defaultMonths} bulan)` },
    ...[3, 6, 12, 18, 24, 36].map((n) => ({ value: String(n), label: `${n} bulan` })),
  ];
  if (form.values.contract_months && !monthOptions.some((o) => o.value === form.values.contract_months)) {
    monthOptions.push({ value: form.values.contract_months, label: `${form.values.contract_months} bulan` });
  }
  return (
    <form onSubmit={submit} noValidate className="space-y-5">
      <Card>
        <CardHeader title="Kontak" description="Orang yang dihubungi untuk tagihan, pelatihan, dan dukungan." />
        <CardBody className="grid gap-4 md:grid-cols-2">
          <Field label="Nama PIC" error={form.error("contact_name")}>
            <Input value={form.values.contact_name} maxLength={255} onChange={(e) => form.set("contact_name", e.target.value)} />
          </Field>
          <Field label="Telepon / WhatsApp" hint="Contoh 0812-3456-7890" error={form.error("contact_phone")}>
            <Input value={form.values.contact_phone} inputMode="tel" maxLength={40} onChange={(e) => form.set("contact_phone", e.target.value)} />
          </Field>
          <Field label="Email" error={form.error("contact_email")}>
            <Input type="email" value={form.values.contact_email} maxLength={255} onChange={(e) => form.set("contact_email", e.target.value)} />
          </Field>
          <Field label="Jenis usaha" hint="Mis. fashion, kosmetik, F&B" error={form.error("business_type")}>
            <Input value={form.values.business_type} maxLength={120} onChange={(e) => form.set("business_type", e.target.value)} />
          </Field>
          <Field label="Kota" error={form.error("city")}>
            <Input value={form.values.city} maxLength={120} onChange={(e) => form.set("city", e.target.value)} />
          </Field>
          <Field label="Alamat" error={form.error("address")}>
            <Textarea value={form.values.address} rows={2} onChange={(e) => form.set("address", e.target.value)} />
          </Field>
          <div className="md:col-span-2">
            <Field label="Catatan internal" hint="Hanya terlihat oleh admin platform." error={form.error("notes")}>
              <Textarea value={form.values.notes} rows={3} onChange={(e) => form.set("notes", e.target.value)} />
            </Field>
          </div>
        </CardBody>
      </Card>
      <Card>
        <CardHeader
          title="Kontrak sewa"
          description="Tanggal mulai terisi otomatis saat invoice langganan berbayar pertama lunas. Selama kontrak minimal berjalan, menghentikan langganan harus dikonfirmasi khusus."
        />
        <CardBody className="grid gap-4 md:grid-cols-3">
          <Field label="Mulai kontrak" error={form.error("contract_started_on")}>
            <DateInput value={form.values.contract_started_on} onChange={(e) => form.set("contract_started_on", e.target.value)} />
          </Field>
          <Field label="Lama kontrak minimal" error={form.error("contract_months")}>
            <Select value={form.values.contract_months} onChange={(e) => form.set("contract_months", e.target.value)} options={monthOptions} />
          </Field>
          <div className="text-sm">
            <p className="text-xs text-stone-500">Kontrak minimal selesai</p>
            <p className="mt-2 font-medium text-ink">{tenant.contract_ends_on ? formatDate(tenant.contract_ends_on) : "Belum mulai"}</p>
          </div>
        </CardBody>
      </Card>
      <Button type="submit" loading={action.isPending}>
        <Icons.save /> Simpan profil
      </Button>
    </form>
  );
}

function BillingTab({ data }: { data: TenantShow }) {
  const { tenant, subscription } = data;
  const columns: Column<InvoiceData>[] = [
    { key: "number", header: "Nomor", primary: true, cell: (i) => <span className="font-mono text-sm">{i.number}</span> },
    { key: "kind", header: "Jenis", hideOnMobile: true, cell: (i) => <span className="text-sm">{i.kind_label ?? "Langganan"}</span> },
    { key: "period", header: "Periode", hideOnMobile: true, cell: (i) => <span className="text-sm">{invoicePeriodLabel(i, formatDate)}</span> },
    { key: "due", header: "Jatuh tempo", cell: (i) => <span className="text-sm">{formatDate(i.due_at)}</span> },
    { key: "total", header: "Total", align: "right", cell: (i) => <span className="text-sm tabular-nums">{rupiah(i.total)}</span> },
    { key: "status", header: "Status", cell: (i) => <Badge tone={INVOICE_TONE[i.status] ?? "neutral"}>{i.status_label ?? i.status}</Badge> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      cell: (i) => (
        <div className="flex flex-wrap items-start justify-end gap-2">
          {i.status === "open" ? <OpenInvoiceActions invoice={i} /> : null}
          <a className="inline-flex h-8 items-center text-sm font-medium text-brand-600 hover:underline" href={`/admin/platform/billing/invoices/${i.id}/pdf`} aria-label={`Unduh PDF ${i.number}`}>
            PDF
          </a>
        </div>
      ),
    },
  ];
  return (
    <div className="space-y-4">
      <div className="grid gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader title={subscription ? "Ganti paket" : "Mulai uji coba"} description={subscription ? `Sampai ${subscription.paid_through ? formatDate(subscription.paid_through) : "-"}` : "Klien ini belum punya paket."} />
          <CardBody>
            <PlanChangeForm key={`${tenant.id}:${subscription?.plan_id ?? ""}:${subscription?.billing_cycle ?? ""}`} tenant={tenant} subscription={subscription} plans={data.plans} />
          </CardBody>
        </Card>
        {subscription ? (
          <Card>
            <CardHeader title="Berhenti / aktifkan" description={subscription.cancel_at_period_end ? "Dijadwalkan berhenti di akhir periode." : undefined} />
            <CardBody>
              <SubscriptionActions tenant={tenant} subscription={subscription} />
            </CardBody>
          </Card>
        ) : null}
      </div>
      {subscription ? (
        <Card>
          <CardHeader title="Invoice sekali bayar" description="Untuk biaya Implementasi & Kustomisasi atau pekerjaan tambahan. Tidak mengubah masa langganan." />
          <CardBody>
            <OneTimeInvoiceForm tenant={tenant} defaults={{ description: data.billing.setup_fee_description, amount: data.billing.setup_fee_default }} />
          </CardBody>
        </Card>
      ) : null}
      <Card className="overflow-hidden">
        <CardHeader title="Invoice" />
        <DataTable rows={data.invoices} columns={columns} rowKey={(i) => i.id} caption="Invoice klien" empty={<p className="px-5 py-6 text-sm text-stone-400">Belum ada invoice.</p>} />
      </Card>
    </div>
  );
}

function UsersTab({ users }: { users: UserRow[] }) {
  const columns: Column<UserRow>[] = [
    {
      key: "name",
      header: "Nama",
      primary: true,
      cell: (u) => (
        <div className="min-w-0">
          <p className="truncate font-medium text-ink">{u.name}</p>
          <p className="truncate text-xs text-stone-500">{u.email}</p>
        </div>
      ),
    },
    { key: "role", header: "Role", cell: (u) => <span className="text-sm">{u.role?.name ?? "-"}</span> },
    { key: "login", header: "Login terakhir", cell: (u) => <span className="text-sm text-stone-600">{u.last_login_at ? formatDateTime(u.last_login_at) : "Belum pernah"}</span> },
    { key: "status", header: "Status", cell: (u) => <Badge tone={u.is_active ? "success" : "neutral"}>{u.is_active ? "Aktif" : "Nonaktif"}</Badge> },
  ];
  return (
    <Card className="overflow-hidden">
      <DataTable rows={users} columns={columns} rowKey={(u) => u.id} caption="Pengguna klien" empty={<p className="px-5 py-6 text-sm text-stone-400">Belum ada pengguna.</p>} />
    </Card>
  );
}

/** Riwayat gabungan: tindakan admin platform dan perubahan status langganan. */
function HistoryTab({ audit, events }: { audit: AuditRow[]; events: EventRow[] }) {
  const rows = [
    ...audit.map((a) => ({ key: `a${a.id}`, at: a.created_at, text: a.description, by: a.user_name, kind: "Admin platform" })),
    ...events.map((e) => ({ key: `e${e.id}`, at: e.created_at, text: e.reason, by: null, kind: "Langganan" })),
  ].sort((a, b) => (b.at ?? "").localeCompare(a.at ?? ""));

  if (!rows.length) return <EmptyState icon={Icons.history} title="Belum ada riwayat" description="Perubahan profil, modul, paket, dan pembayaran klien ini akan tercatat di sini." />;

  return (
    <Card>
      <CardBody>
        <ol className="space-y-3">
          {rows.map((row) => (
            <li key={row.key} className="flex gap-3 text-sm" data-history-row>
              <span className="w-36 shrink-0 text-stone-400 tabular-nums">{row.at ? formatDateTime(row.at) : "-"}</span>
              <div className="min-w-0">
                <p className="text-ink">{row.text}</p>
                <p className="text-xs text-stone-500">
                  {row.kind}
                  {row.by ? ` · ${row.by}` : ""}
                </p>
              </div>
            </li>
          ))}
        </ol>
      </CardBody>
    </Card>
  );
}

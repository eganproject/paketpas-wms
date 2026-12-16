"use client";

import { FilterBar } from "@/components/ui/filter-bar";
import { Modal } from "@/components/ui/dialog";

import { useState } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import Link from "next/link";
import { SUBSCRIPTION_TONE } from "@/components/billing/shared";
import { CreateTenantForm, EditTenantForm, type TenantData, type TenantModuleState, type TenantSummary } from "@/components/platform/tenant-forms";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, Skeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { Sheet } from "@/components/ui/sheet";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDate, formatNumber, formatRelative } from "@/lib/format";

interface TenantsIndex {
  tenants: TenantData[];
  /** Per id klien: status tiap modul (lihat TenantController::index). */
  moduleState?: Record<string, TenantModuleState>;
  /** Per id klien: paket, status langganan, login terakhir. Array kosong bila belum ada klien. */
  summary?: Record<string, TenantSummary> | TenantSummary[];
}

interface NewKey {
  tenant: string;
  value: string;
}

export default function PlatformTenantsPage() {
  const { update, open, get } = useQueryState();
  const [creating, setCreating] = useState(false);
  const { session } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<TenantsIndex>("/admin/platform/tenants");
  const confirm = useConfirm();
  const rotate = useAdminAction({ followRedirect: false });
  // Token hanya dikirim sekali di jawaban POST dan hanya disimpan di memori halaman ini.
  const [newKey, setNewKey] = useState<NewKey | null>(null);
  const [copied, setCopied] = useState(false);
  const setOpen = (id: number | null) => update({ buka: id }, { resetPage: false, replace: false });
  const allTenants = data?.tenants ?? [];
  const current = allTenants.find((t) => String(t.id) === open);
  const summaryOf = (id: number): TenantSummary | undefined => (data?.summary && !Array.isArray(data.summary) ? data.summary[String(id)] : undefined);
  // Daftar klien tidak berhalaman (jumlahnya kecil), jadi disaring di peramban.
  const term = get("search").trim().toLowerCase();
  const tenants = allTenants.filter((t) => {
    const s = summaryOf(t.id);
    if (term && ![t.name, t.slug, t.contact_name, t.city, t.contact_phone].some((v) => v?.toLowerCase().includes(term))) return false;
    if (get("active") && String(t.is_active ? 1 : 0) !== get("active")) return false;
    if (get("plan") && (s?.plan ?? "") !== get("plan")) return false;
    if (get("subscription") && (s?.status ?? "") !== get("subscription")) return false;
    return true;
  });
  const summaries = Object.values(data?.summary && !Array.isArray(data.summary) ? data.summary : {});
  const unique = (values: (string | null | undefined)[]) => [...new Set(values.filter((v): v is string => Boolean(v)))].sort();
  const planOptions = unique(summaries.map((s) => s.plan)).map((p) => ({ value: p, label: p }));
  const statusOptions = [...new Map(summaries.filter((s) => s.status).map((s) => [s.status as string, s.status_label ?? (s.status as string)])).entries()].map(([value, label]) => ({ value, label }));

  const rotateToken = async (tenant: TenantData) => {
    const ok = await confirm({
      title: "Buat token API stok baru?",
      description: "Token lama langsung tidak berlaku. Sistem klien yang memakainya harus diganti ke token baru.",
      confirmLabel: "Ya, buat token baru",
    });
    if (!ok) return;
    rotate.mutate(
      { method: "POST", path: `/admin/platform/tenants/${tenant.id}/stock-api-token` },
      {
        onSuccess: (result) => {
          const key = result.new_stock_api_key as NewKey | undefined;
          if (key && typeof key.value === "string") {
            setCopied(false);
            setNewKey(key);
          }
        },
      },
    );
  };

  const copy = () => {
    if (!newKey) return;
    void navigator.clipboard?.writeText(newKey.value);
    setCopied(true);
  };

  if (session && !session.user.is_platform_admin) {
    return <EmptyState icon={Icons.lock} title="Khusus admin platform" description="Halaman ini hanya untuk admin platform Paketpas." />;
  }

  const columns: Column<TenantData>[] = [
    { key: "id", header: "#", hideOnMobile: true, cell: (t) => <span className="text-sm text-stone-500">{t.id}</span> },
    {
      key: "name",
      header: "Nama",
      primary: true,
      cell: (t) => (
        <div className="min-w-0">
          <p className="truncate font-medium text-ink">{t.name}</p>
          {t.contact_name || t.city ? <p className="truncate text-xs text-stone-500">{[t.contact_name, t.city].filter(Boolean).join(" · ")}</p> : null}
        </div>
      ),
    },
    { key: "slug", header: "Kode", hideOnMobile: true, cell: (t) => <span className="font-mono text-sm">{t.slug}</span> },
    {
      key: "plan",
      header: "Paket",
      cell: (t) => {
        const s = summaryOf(t.id);
        if (!s?.status) return <span className="text-sm text-stone-400">Tanpa paket</span>;
        return (
          <span className="flex flex-wrap items-center gap-1.5">
            <span className="text-sm text-ink">{s.plan}</span>
            <Badge tone={SUBSCRIPTION_TONE[s.status] ?? "neutral"}>{s.status_label ?? s.status}</Badge>
          </span>
        );
      },
    },
    {
      key: "contract",
      header: "Kontrak sampai",
      hideOnMobile: true,
      cell: (t) => <span className="text-sm">{t.contract_ends_on ? formatDate(t.contract_ends_on) : <span className="text-stone-400">Belum mulai</span>}</span>,
    },
    {
      key: "login",
      header: "Login terakhir",
      hideOnMobile: true,
      cell: (t) => {
        const last = summaryOf(t.id)?.last_login_at;
        return <span className="text-sm text-stone-600">{last ? formatRelative(last) : "Belum pernah"}</span>;
      },
    },
    { key: "users", header: "Pengguna", align: "right", cell: (t) => <span className="text-sm tabular-nums">{formatNumber(t.users_count)}</span> },
    { key: "token", header: "Token API stok", cell: (t) => <span className="text-sm text-stone-600">{t.stock_api_token_exists ? "Ada" : "Belum ada"}</span> },
    ...(session?.modules ?? []).map<Column<TenantData>>((module) => ({
      key: `module-${module.code}`,
      header: module.label,
      hideOnMobile: true,
      cell: (t) => {
        const state = data?.moduleState?.[String(t.id)]?.[module.code];
        if (!state) return <span className="text-sm text-stone-400">-</span>;
        const labels = session?.module_override_labels;
        return (
          <span className="flex flex-wrap items-center gap-1.5" data-tenant-module={module.code} data-enabled={state.enabled ? "yes" : "no"}>
            <Badge tone={state.enabled ? "success" : "neutral"}>{state.enabled ? "Terbuka" : "Tertutup"}</Badge>
            {state.source !== "plan" ? <span className="text-xs text-stone-500">{labels?.[state.source] ?? state.source}</span> : null}
          </span>
        );
      },
    })),
    { key: "status", header: "Status", cell: (t) => <Badge tone={t.is_active ? "success" : "danger"}>{t.is_active ? "Aktif" : "Nonaktif"}</Badge> },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (t) => (
        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          <Button variant="ghost" size="icon-sm" aria-label={`Ubah ${t.name}`} title="Ubah" onClick={() => setOpen(t.id)}>
            <Icons.pencil />
          </Button>
          <Button asChild variant="ghost" size="sm">
            <Link href={`/platform/tenants/detail?id=${t.id}`}>Detail</Link>
          </Button>
          <Button variant="ghost" size="sm" onClick={() => rotateToken(t)} loading={rotate.isPending && rotate.variables?.path.includes(`/${t.id}/`)}>
            <Icons.key /> Token API baru
          </Button>
        </div>
      ),
    },
  ];

  const active = allTenants.filter((t) => t.is_active).length;

  return (
    <div className="space-y-5">
      <PageHeader
        title="Klien"
        summary="Khusus admin platform. Data operasional tiap klien tetap terpisah dan tidak tampil di sini."
        actions={
          <Button variant="primary" onClick={() => setCreating(true)}>
            <Icons.plus /> Klien baru
          </Button>
        }
      />

      {newKey ? (
        <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900" role="status">
          <div className="flex items-start justify-between gap-3">
            <div className="min-w-0">
              <p className="font-semibold">Token API stok untuk {newKey.tenant}</p>
              <p className="mt-1 text-xs text-amber-800">Salin sekarang. Token ini hanya ditampilkan sekali.</p>
            </div>
            <Button variant="ghost" size="icon-sm" aria-label="Tutup token" onClick={() => setNewKey(null)}>
              <Icons.close />
            </Button>
          </div>
          <div className="mt-2 flex flex-col gap-2 sm:flex-row sm:items-center">
            <p className="min-w-0 flex-1 font-mono text-sm break-all select-all" data-stock-api-token>
              {newKey.value}
            </p>
            <Button variant="secondary" size="sm" onClick={copy}>
              <Icons.copy /> <span aria-live="polite">{copied ? "Tersalin" : "Salin"}</span>
            </Button>
          </div>
        </div>
      ) : null}

      {data ? (
        <StatGrid>
          <StatCard label="Klien" value={formatNumber(allTenants.length)} />
          <StatCard label="Aktif" value={formatNumber(active)} tone="success" />
          <StatCard label="Nonaktif" value={formatNumber(allTenants.length - active)} tone={allTenants.length - active ? "danger" : "neutral"} />
          <StatCard label="Punya token API" value={formatNumber(allTenants.filter((t) => t.stock_api_token_exists).length)} />
        </StatGrid>
      ) : null}

      {/* Form klien baru di jendela terpisah supaya daftar klien langsung terlihat. */}
      <Modal open={creating} onOpenChange={setCreating} title="Klien baru" description="Membuat tenant, tiga role bawaan, dan admin pertamanya (Super Admin di klien itu)." size="lg">
        <CreateTenantForm />
      </Modal>

      <Card className="overflow-hidden">
        <div className="border-b border-line p-3 sm:p-4">
          <FilterBar
            search="Cari nama klien, kode, kontak, atau kota…"
            filters={[
              { kind: "select", key: "subscription", label: "Langganan", options: statusOptions, primary: true },
              { kind: "select", key: "plan", label: "Paket", options: planOptions, primary: true },
              { kind: "select", key: "active", label: "Status", options: [{ value: "1", label: "Aktif" }, { value: "0", label: "Nonaktif" }], primary: true },
            ]}
          />
        </div>
        {error ? (
          <ErrorState error={error} onRetry={() => refetch()} />
        ) : (
          <DataTable
            rows={tenants}
            columns={columns}
            rowKey={(t) => t.id}
            loading={isLoading}
            onRowClick={(t) => setOpen(t.id)}
            activeKey={open ? Number(open) : null}
            caption="Daftar klien"
            empty={<p className="py-6 text-center text-sm text-stone-400">{allTenants.length ? "Tidak ada klien yang cocok dengan saringan." : "Belum ada klien. Tambahkan lewat tombol Klien baru."}</p>}
          />
        )}
      </Card>

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? setOpen(null) : undefined)}
        title={current?.name ?? "Klien"}
        breadcrumb={<>Klien</>}
        footer={
          current ? (
            <div className="flex justify-end gap-2">
              <Button asChild variant="secondary">
                <Link href={`/platform/tenants/detail?id=${current.id}`}>
                  <Icons.maximize /> Buka detail lengkap
                </Link>
              </Button>
              <Button variant="secondary" loading={rotate.isPending} onClick={() => rotateToken(current)}>
                <Icons.key /> Token API baru
              </Button>
            </div>
          ) : null
        }
      >
        {current ? (
          <div className="space-y-5">
            <dl className="grid grid-cols-2 gap-3 text-sm">
              <div>
                <dt className="text-xs text-stone-500">Kode</dt>
                <dd className="font-mono font-medium text-ink">{current.slug}</dd>
              </div>
              <div>
                <dt className="text-xs text-stone-500">Pengguna</dt>
                <dd className="font-medium text-ink">{formatNumber(current.users_count)}</dd>
              </div>
              <div>
                <dt className="text-xs text-stone-500">Token API stok</dt>
                <dd className="font-medium text-ink">{current.stock_api_token_exists ? "Ada" : "Belum ada"}</dd>
              </div>
            </dl>
            <EditTenantForm
              key={`${current.id}:${current.updated_at ?? ""}:${JSON.stringify(data?.moduleState?.[String(current.id)] ?? {})}`}
              tenant={current}
              modules={data?.moduleState?.[String(current.id)]}
            />
          </div>
        ) : !data ? (
          <div className="space-y-3" aria-busy="true">
            <Skeleton className="h-6 w-1/2" />
            <Skeleton className="h-24" />
          </div>
        ) : (
          <EmptyState title="Klien tidak ditemukan" />
        )}
      </Sheet>
    </div>
  );
}

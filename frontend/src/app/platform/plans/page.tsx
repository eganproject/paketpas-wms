"use client";

import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { planModuleLabels, rupiah, type PlanData } from "@/components/billing/shared";
import { LIMIT_FIELDS, PlanForm } from "@/components/platform/plan-form";
import { Badge } from "@/components/ui/badge";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState, ErrorState, PageSkeleton, Skeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { Sheet } from "@/components/ui/sheet";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

interface PlansIndex {
  plans: (PlanData & { subscriptions_count: number })[];
}

export default function PlatformPlansPage() {
  const { update, open } = useQueryState();
  const { session } = useSession();
  const { data, isLoading, error, refetch } = useAdminPage<PlansIndex>("/admin/platform/plans");
  const setOpen = (id: number | null) => update({ buka: id }, { resetPage: false, replace: false });
  const plans = data?.plans ?? [];
  const current = plans.find((p) => String(p.id) === open);
  const maxClients = Math.max(1, ...plans.map((p) => p.subscriptions_count));

  if (session && !session.user.is_platform_admin) {
    return <EmptyState icon={Icons.lock} title="Khusus admin platform" description="Halaman ini hanya untuk admin platform Paketpas." />;
  }

  return (
    <div className="space-y-5">
      <PageHeader
        title="Paket Langganan"
        summary="Khusus admin platform. Harga dalam rupiah utuh. Batas kosong = tanpa batas. Paket nonaktif tidak bisa dipilih untuk klien baru."
      />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : (
        <>
          {plans.length === 0 ? (
            <Card>
              <p className="px-5 py-6 text-center text-sm text-stone-400">Belum ada paket. Buat paket pertama lewat formulir di bawah.</p>
            </Card>
          ) : (
            <ul className="grid gap-4 md:grid-cols-2 xl:grid-cols-3" aria-label="Daftar paket">
              {plans.map((plan) => (
                <li key={plan.id}>
                  <button
                    type="button"
                    onClick={() => setOpen(plan.id)}
                    aria-label={`Ubah paket ${plan.name}`}
                    className={cn(
                      "flex h-full w-full flex-col rounded-2xl border bg-white p-5 text-left transition hover:shadow-sm",
                      open === String(plan.id) ? "border-ink ring-1 ring-ink" : "border-line",
                    )}
                  >
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="text-sm font-semibold text-ink">
                          {plan.name} <span className="font-mono text-xs text-stone-400">{plan.code}</span>
                        </p>
                        <p className="mt-0.5 text-xs text-stone-400">
                          {formatNumber(plan.subscriptions_count)} klien · {rupiah(plan.price_monthly)}/bulan · {rupiah(plan.price_yearly)}/tahun
                        </p>
                      </div>
                      <Badge tone={plan.is_active ? "success" : "neutral"}>{plan.is_active ? "Aktif" : "Nonaktif"}</Badge>
                    </div>
                    <div className="mt-3 h-1.5 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
                      <div className="h-full rounded-full bg-brand-500" style={{ width: `${(plan.subscriptions_count / maxClients) * 100}%` }} />
                    </div>
                    <dl className="mt-4 grid grid-cols-2 gap-x-3 gap-y-2 text-xs">
                      {LIMIT_FIELDS.map(([key, label]) => (
                        <div key={key} className="flex justify-between gap-2">
                          <dt className="text-stone-500">{label}</dt>
                          <dd className="font-medium text-ink tabular-nums">{plan[key] === null ? "tanpa batas" : formatNumber(plan[key])}</dd>
                        </div>
                      ))}
                      <div className="flex justify-between gap-2">
                        <dt className="text-stone-500">Uji coba</dt>
                        <dd className="font-medium text-ink">{plan.trial_days === null ? "bawaan" : `${plan.trial_days} hari`}</dd>
                      </div>
                      <div className="flex justify-between gap-2">
                        <dt className="text-stone-500">Urutan</dt>
                        <dd className="font-medium text-ink">{plan.sort_order}</dd>
                      </div>
                    </dl>
                    <p className="mt-3 text-xs text-stone-600" data-plan-module-summary>
                      {planModuleLabels(plan, session?.modules).length > 0
                        ? `Termasuk ${planModuleLabels(plan, session?.modules).join(", ")}`
                        : "Tanpa modul tambahan"}
                    </p>
                    {plan.description ? <p className="mt-3 line-clamp-2 text-xs text-stone-500">{plan.description}</p> : null}
                  </button>
                </li>
              ))}
            </ul>
          )}

          <Card className="border-dashed">
            <CardHeader title="Paket baru" />
            <CardBody>
              <PlanForm plan={null} />
            </CardBody>
          </Card>
        </>
      )}

      <Sheet
        open={open !== null}
        onOpenChange={(value) => (!value ? setOpen(null) : undefined)}
        title={current ? `Paket ${current.name}` : "Paket"}
        breadcrumb={<>Paket Langganan</>}
        wide
      >
        {current ? (
          <div className="space-y-4">
            <p className="text-xs text-stone-500">
              <span className="font-mono">{current.code}</span> · {formatNumber(current.subscriptions_count)} klien. Harga baru dipakai mulai invoice berikutnya.
            </p>
            <PlanForm key={`${current.id}:${current.updated_at ?? ""}`} plan={current} />
          </div>
        ) : !data ? (
          <div className="space-y-3" aria-busy="true">
            <Skeleton className="h-6 w-1/2" />
            <Skeleton className="h-24" />
          </div>
        ) : (
          <EmptyState title="Paket tidak ditemukan" />
        )}
      </Sheet>
    </div>
  );
}

"use client";

import { useState, type FormEvent } from "react";
import { CYCLES, planModuleLabels, type InvoiceData, type PaymentData, type PlanData, type SubscriptionData } from "@/components/billing/shared";
import { Icons } from "@/components/icons";
import { useSession } from "@/components/session";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { Field } from "@/components/ui/field";
import { Input, Select } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";

function ErrorText({ message }: { message?: string }) {
  return message ? (
    <p role="alert" className="mt-1 text-xs font-medium text-red-600">
      {message}
    </p>
  ) : null;
}

/** Ganti paket (bila sudah berlangganan) atau mulai uji coba. */
export function PlanChangeForm({ tenant, subscription, plans }: { tenant: { id: number; name: string }; subscription: SubscriptionData | null; plans: PlanData[] }) {
  const choices = subscription ? plans : plans.filter((p) => p.is_active);
  const { session } = useSession();
  const planLabel = (plan: PlanData) => {
    const modules = planModuleLabels(plan, session?.modules);
    return modules.length > 0 ? `${plan.name} (+ ${modules.join(", ")})` : plan.name;
  };
  const form = useForm({
    plan_id: String(subscription?.plan_id ?? choices[0]?.id ?? ""),
    billing_cycle: subscription?.billing_cycle ?? "monthly",
  });
  const action = useAdminAction({ followRedirect: false });
  const confirm = useConfirm();
  const submit = async (event: FormEvent) => {
    event.preventDefault();
    const ok = await confirm({
      title: subscription ? "Ganti paket klien ini?" : "Mulai uji coba untuk klien ini?",
      description: subscription ? "Paket dan batas pemakaian klien langsung berubah." : "Klien mulai masa uji coba dengan paket yang dipilih.",
      confirmLabel: "Ya, lanjutkan",
    });
    if (!ok) return;
    action.mutate(
      subscription
        ? { method: "PUT", path: `/admin/platform/billing/${tenant.id}/plan`, body: form.values }
        : { method: "POST", path: `/admin/platform/billing/${tenant.id}/trial`, body: form.values },
      { onError: (e) => form.setErrors(e.errors) },
    );
  };
  return (
    <form onSubmit={submit} noValidate className="space-y-3">
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Paket" error={form.error("plan_id")}>
          <Select value={form.values.plan_id} onChange={(e) => form.set("plan_id", e.target.value)} options={choices.map((p) => ({ value: String(p.id), label: planLabel(p) }))} />
        </Field>
        <Field label="Siklus tagihan" error={form.error("billing_cycle")}>
          <Select
            value={form.values.billing_cycle}
            onChange={(e) => form.set("billing_cycle", e.target.value)}
            options={Object.entries(CYCLES).map(([value, label]) => ({ value, label }))}
          />
        </Field>
      </div>
      <Button type="submit" variant="secondary" loading={action.isPending}>
        {subscription ? "Ganti paket" : "Mulai uji coba"}
      </Button>
    </form>
  );
}

/** Tombol berhenti / batal berhenti / hentikan sekarang / aktifkan lagi. */
export function SubscriptionActions({ tenant, subscription }: { tenant: { id: number; name: string }; subscription: SubscriptionData }) {
  const action = useAdminAction({ followRedirect: false });
  const confirm = useConfirm();
  const [error, setError] = useState<string>();
  const post = (path: string, body?: Record<string, unknown>) =>
    action.mutate({ method: "POST", path, body }, { onSuccess: () => setError(undefined), onError: (e) => setError(Object.values(e.errors ?? {})[0]?.[0]) });

  if (subscription.status === "cancelled") {
    return (
      <Button
        variant="secondary"
        loading={action.isPending}
        onClick={async () => {
          const ok = await confirm({ title: "Aktifkan lagi langganan ini?", description: "Invoice baru diterbitkan untuk klien.", confirmLabel: "Ya, aktifkan" });
          if (ok) post(`/admin/platform/billing/${tenant.id}/reactivate`);
        }}
      >
        Aktifkan lagi (terbitkan invoice)
      </Button>
    );
  }

  const cancelPath = `/admin/platform/billing/${tenant.id}/cancel`;
  return (
    <div>
      <div className="flex flex-wrap gap-2">
        <Button
          variant="secondary"
          loading={action.isPending}
          onClick={async () => {
            if (subscription.cancel_at_period_end) return post(cancelPath, { mode: "undo" });
            const ok = await confirm({
              title: "Hentikan langganan di akhir periode?",
              description: "Klien tetap bisa memakai aplikasi sampai periode yang sudah dibayar habis.",
              confirmLabel: "Ya, hentikan",
            });
            if (ok) post(cancelPath, { mode: "period_end" });
          }}
        >
          {subscription.cancel_at_period_end ? "Batal berhenti" : "Berhenti di akhir periode"}
        </Button>
        <Button
          variant="danger"
          onClick={async () => {
            const ok = await confirm({
              title: `Hentikan langganan ${tenant.name} sekarang?`,
              description: "Klien langsung hanya bisa melihat data dan tidak bisa mengubah apa pun sampai diaktifkan lagi.",
              confirmLabel: "Ya, hentikan sekarang",
              danger: true,
            });
            if (ok) post(cancelPath, { mode: "now", confirm: 1 });
          }}
        >
          Hentikan sekarang
        </Button>
      </div>
      <ErrorText message={error} />
    </div>
  );
}

export function PendingPaymentActions({ payment }: { payment: PaymentData }) {
  const confirmAction = useAdminAction({ followRedirect: false });
  const rejectAction = useAdminAction({ followRedirect: false });
  const form = useForm({ review_note: "" });
  const confirm = useConfirm();
  const approve = async () => {
    const ok = await confirm({ title: "Konfirmasi transfer ini lunas?", description: "Invoice ditandai lunas dan langganan klien diperpanjang.", confirmLabel: "Ya, lunas" });
    if (ok) confirmAction.mutate({ method: "POST", path: `/admin/platform/billing/payments/${payment.id}/confirm` });
  };
  const reject = (event: FormEvent) => {
    event.preventDefault();
    rejectAction.mutate({ method: "POST", path: `/admin/platform/billing/payments/${payment.id}/reject`, body: form.values }, { onError: (e) => form.setErrors(e.errors) });
  };
  return (
    <div className="flex flex-wrap items-start gap-2">
      <Button onClick={approve} loading={confirmAction.isPending}>
        <Icons.check /> Konfirmasi lunas
      </Button>
      <form onSubmit={reject} noValidate className="flex items-start gap-2">
        <div>
          <Input
            aria-label="Alasan tolak"
            value={form.values.review_note}
            onChange={(e) => form.set("review_note", e.target.value)}
            placeholder="Alasan tolak"
            className="w-40"
            aria-invalid={Boolean(form.error("review_note"))}
          />
          <ErrorText message={form.error("review_note")} />
        </div>
        <Button type="submit" variant="secondary" loading={rejectAction.isPending}>
          Tolak
        </Button>
      </form>
    </div>
  );
}

export function OpenInvoiceActions({ invoice }: { invoice: InvoiceData }) {
  const record = useAdminAction({ followRedirect: false });
  const voidAction = useAdminAction({ followRedirect: false });
  const form = useForm({ reference: "" });
  const confirm = useConfirm();
  const submit = async (event: FormEvent) => {
    event.preventDefault();
    const ok = await confirm({ title: "Catat invoice ini lunas?", description: "Invoice ditandai lunas dengan referensi transfer yang diisi.", confirmLabel: "Ya, catat lunas" });
    if (ok) record.mutate({ method: "POST", path: `/admin/platform/billing/invoices/${invoice.id}/record`, body: form.values }, { onError: (e) => form.setErrors(e.errors) });
  };
  const cancelInvoice = async () => {
    const ok = await confirm({
      title: `Batalkan invoice ${invoice.number}?`,
      description: "Invoice ini tidak bisa dibayar lagi setelah dibatalkan.",
      confirmLabel: "Ya, batalkan invoice",
      danger: true,
    });
    if (ok) voidAction.mutate({ method: "POST", path: `/admin/platform/billing/invoices/${invoice.id}/void` });
  };
  return (
    <div className="flex flex-wrap items-start justify-end gap-2">
      <form onSubmit={submit} noValidate className="flex items-start gap-2">
        <div>
          <Input
            aria-label={`Ref. transfer ${invoice.number}`}
            value={form.values.reference}
            onChange={(e) => form.set("reference", e.target.value)}
            placeholder="Ref. transfer"
            className="w-36"
            aria-invalid={Boolean(form.error("reference"))}
          />
          <ErrorText message={form.error("reference")} />
        </div>
        <Button type="submit" variant="secondary" loading={record.isPending}>
          Catat lunas
        </Button>
      </form>
      <Button variant="secondary" onClick={cancelInvoice} loading={voidAction.isPending}>
        Batalkan invoice
      </Button>
    </div>
  );
}

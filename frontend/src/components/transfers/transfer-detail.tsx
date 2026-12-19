"use client";

import { MeasureSummary } from "@/components/domain/measure";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { Sku } from "@/components/domain/product";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { longDate } from "@/components/inbounds/inbound-detail";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { Alert, ErrorState, Skeleton } from "@/components/ui/feedback";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { formatDateTime, formatNumber } from "@/lib/format";
import { asMap, type TransferRow, type TransferShow } from "./types";

export function TransferStatusBadge({ transfer }: { transfer: Pick<TransferRow, "status" | "status_label"> }) {
  return (
    <Badge tone={transfer.status === "posted" ? "success" : "neutral"} dot>
      {transfer.status_label}
    </Badge>
  );
}

export function transferRoute(transfer: Pick<TransferRow, "from_warehouse" | "to_warehouse">): string {
  return `${transfer.from_warehouse?.name ?? "?"} → ${transfer.to_warehouse?.name ?? "?"}`;
}

/** Tombol dokumen pindah stok: ubah, hapus, proses (hanya draf). */
export function TransferActions({ transfer, onDeleted }: { transfer: TransferRow; onDeleted?: () => void }) {
  const confirm = useConfirm();
  const router = useRouter();
  const action = useAdminAction({ followRedirect: false });

  if (!transfer.is_editable) return null;

  const post = async () => {
    const ok = await confirm({
      title: "Proses pindah stok ini?",
      description: `Stok berkurang di ${transfer.from_warehouse?.name ?? "gudang asal"} dan bertambah di ${transfer.to_warehouse?.name ?? "gudang tujuan"}. Dokumen tidak bisa diubah lagi.`,
      confirmLabel: "Ya, proses",
    });
    if (!ok) return;
    action.mutate({ method: "POST", path: `/admin/transfers/${transfer.id}/post` });
  };

  const remove = async () => {
    const ok = await confirm({ title: "Hapus draf ini?", description: `Draf ${transfer.code} akan dihapus permanen.`, confirmLabel: "Hapus", danger: true });
    if (!ok) return;
    action.mutate(
      { method: "DELETE", path: `/admin/transfers/${transfer.id}` },
      {
        onSuccess: (result) => {
          if (typeof result.redirect === "string" && result.redirect.replace(/\?.*$/, "").endsWith("/admin/transfers")) {
            if (onDeleted) onDeleted();
            else router.push("/transfers");
          }
        },
      },
    );
  };

  return (
    <>
      <Can ability="transfers.create">
        <Button variant="ghost" onClick={remove} className="text-red-600 hover:bg-red-50">
          <Icons.trash /> Hapus
        </Button>
        <Button asChild variant="secondary">
          <Link href={`/transfers/detail/edit?id=${transfer.id}`}>
            <Icons.pencil /> Ubah
          </Link>
        </Button>
      </Can>
      <Can ability="transfers.post">
        <Button variant="primary" onClick={post} loading={action.isPending && action.variables?.path.endsWith("/post")}>
          <Icons.check /> Proses
        </Button>
      </Can>
    </>
  );
}

/** Isi dokumen pindah stok (dipakai di halaman detail dan panel samping daftar). */
export function TransferDetail({ id, variant = "sheet", onDeleted }: { id: string; variant?: "sheet" | "page"; onDeleted?: () => void }) {
  const { data, error, isLoading, refetch } = useAdminPage<TransferShow>(`/admin/transfers/${id}`);

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (isLoading || !data) return <Skeleton className="h-64" />;

  const t = data.transfer;
  const balances = asMap(data.balances);
  const picks = asMap(data.pick_locations ?? []) as Record<string, string>;
  const lotPicks = asMap(data.pick_lots ?? []) as Record<string, string>;
  const total = t.items.reduce((sum, item) => sum + item.quantity, 0);

  return (
    <div className="space-y-5">
      {variant === "sheet" ? (
        <div className="flex flex-wrap items-center justify-between gap-2">
          <TransferStatusBadge transfer={t} />
          <div className="flex flex-wrap gap-2">
            <TransferActions transfer={t} onDeleted={onDeleted} />
          </div>
        </div>
      ) : null}

      <Card>
        <CardHeader title="Informasi Dokumen" />
        <CardBody>
          <dl className="grid grid-cols-1 gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
            <Info label="Tanggal">{longDate(t.date)}</Info>
            <Info label="Status">
              <TransferStatusBadge transfer={t} />
            </Info>
            <Info label="Gudang asal">{t.from_warehouse?.name ?? "-"}</Info>
            <Info label="Gudang tujuan">{t.to_warehouse?.name ?? "-"}</Info>
            <Info label="Dibuat oleh">
              {t.user?.name ?? "-"}
              {t.created_at ? <span className="text-stone-500"> · {formatDateTime(t.created_at)}</span> : null}
            </Info>
            {t.posted_at ? (
              <Info label="Diproses oleh">
                {t.poster?.name ?? "-"} <span className="text-stone-500">· {formatDateTime(t.posted_at)}</span>
              </Info>
            ) : null}
            {t.note ? (
              <Info label="Catatan" className="sm:col-span-2">
                <span className="whitespace-pre-line">{t.note}</span>
              </Info>
            ) : null}
          </dl>
        </CardBody>
      </Card>

      {t.is_editable ? (
        <Alert tone="info">Masih draf: stok belum berpindah. Saldo di bawah adalah saldo gudang saat ini.</Alert>
      ) : null}

      <Card className="overflow-hidden">
        <CardHeader title="Barang" description={`${formatNumber(t.items.length)} barang · ${formatNumber(total)} unit`} />
        <ul className="divide-y divide-line">
          {t.items.map((item) => {
            const balance = balances[String(item.product_id)];
            const short = t.is_editable && balance ? balance.from < item.quantity : false;
            return (
              <li key={item.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 sm:px-5">
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium text-ink">{item.product?.name ?? `Barang #${item.product_id}`}</p>
                  {item.product ? <Sku value={item.product.sku} /> : null}
                  {t.is_editable && balance ? (
                    <p className={short ? "mt-1 text-xs font-medium text-red-600" : "mt-1 text-xs text-stone-500"}>
                      Saldo asal {formatNumber(balance.from)} · tujuan {formatNumber(balance.to)}
                      {short ? " · stok asal kurang" : ""}
                    </p>
                  ) : null}
                  {picks[String(item.product_id)] ? (
                    <p className="mt-1 inline-flex items-center gap-1 text-xs text-stone-600">
                      <Icons.mapPin className="size-3.5 text-stone-400" /> Ambil: {picks[String(item.product_id)]}
                    </p>
                  ) : null}
                  {lotPicks[String(item.product_id)] ? (
                    <p className="mt-1 flex items-center gap-1 text-xs text-stone-600">
                      <Icons.tag className="size-3.5 text-stone-400" /> Batch ikut pindah: <span className="font-mono">{lotPicks[String(item.product_id)]}</span>
                    </p>
                  ) : null}
                </div>
                <p className="tabular text-sm font-semibold text-ink">
                  {formatNumber(item.quantity)} <span className="font-normal text-stone-500">{item.product?.unit ?? ""}</span>
                </p>
              </li>
            );
          })}
        </ul>
      </Card>

      <MeasureSummary total={data.measure} hint="Jumlah yang pas satu koli dihitung dengan berat & ukuran koli, sisanya per satuan." />

      {t.carton_links?.length ? (
        <Card className="overflow-hidden">
          <CardHeader title="Koli Ikut Pindah" description={`${formatNumber(t.carton_links.length)} koli discan. Isinya sudah termasuk di jumlah barang di atas.`} />
          <ul className="divide-y divide-line">
            {t.carton_links.map((link) =>
              link.carton ? (
                <li key={link.id} className="flex items-center justify-between gap-3 px-4 py-2.5 sm:px-5">
                  <div className="min-w-0">
                    <Link href={`/cartons/detail?id=${link.carton.id}`} className="font-mono text-sm font-semibold text-ink underline-offset-4 hover:underline">
                      {link.carton.code}
                    </Link>
                    <p className="truncate text-xs text-stone-500">
                      {link.carton.product?.sku} · {link.carton.product?.name}
                    </p>
                  </div>
                  <span className="tabular text-sm text-ink">
                    {formatNumber(link.carton.quantity)} <span className="text-xs text-stone-400">{link.carton.product?.unit}</span>
                  </span>
                </li>
              ) : null,
            )}
          </ul>
        </Card>
      ) : null}
    </div>
  );
}

function Info({ label, children, className }: { label: string; children: React.ReactNode; className?: string }) {
  return (
    <div className={className}>
      <dt className="text-xs text-stone-500">{label}</dt>
      <dd className="mt-0.5 text-ink">{children}</dd>
    </div>
  );
}

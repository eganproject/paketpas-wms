"use client";

import Link from "next/link";
import { useMemo, useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { useSort } from "@/components/orders/use-sort";
import { useSession } from "@/components/session";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState } from "@/components/ui/feedback";
import { Field } from "@/components/ui/field";
import { SearchInput } from "@/components/ui/filters";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import type { ApiError } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface Owner {
  key: string;
  name: string;
  detail: string;
  bundle: boolean;
  active: boolean;
}

interface Period {
  id: number;
  starts_at: string;
  days: number;
  note: string | null;
  user?: { id: number; name: string } | null;
}

interface PoPeriodsData {
  owners: Paginated<Owner>;
  periods: Record<string, Period[]> | [];
  search: string;
  normalDays: number;
  missing: Record<string, { orders: number; oldest: string }> | [];
  missingOrders: number;
  oldestOpen: string | null;
  now: string;
}

const JKT = new Intl.DateTimeFormat("id-ID", { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit", hour12: false, timeZone: "Asia/Jakarta" });
const WALL = new Intl.DateTimeFormat("id-ID", { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit", hour12: false, timeZone: "UTC" });
const tidy = (text: string) => text.replace(/\./g, ":").replace(/,/g, "");

/** Waktu ISO (dengan zona) → "05 Des 2026 01:28" di Asia/Jakarta. */
function formatInstant(value: string | number): string {
  return tidy(JKT.format(new Date(value)));
}

/** "2026-12-15 13:28:19" (jam dinding aplikasi) → "15 Des 2026 13:28". */
function formatWall(value: string | null | undefined): string {
  if (!value) return "—";
  return tidy(WALL.format(new Date(`${value.replace(" ", "T").slice(0, 19)}Z`)));
}

function daysLabel(days: number, lower = false): string {
  return days ? `${days} hari` : lower ? "siap stok" : "Siap stok";
}

function firstError(error: ApiError | null, key: string): string | undefined {
  return error?.errors?.[key]?.[0];
}

export default function PoPeriodsPage() {
  const { query, get, update } = useQueryState();
  const { can } = useSession();
  const canEdit = can("products.update");
  const confirm = useConfirm();
  const { sort, onSortChange } = useSort(["name", "asc"], ["current"]);
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<PoPeriodsData>("/admin/po-periods", query);

  const [selected, setSelected] = useState<string[]>([]);
  const [normal, setNormal] = useState<string | null>(null);
  const [startsAt, setStartsAt] = useState<string | null>(null);
  const [days, setDays] = useState("");
  const [note, setNote] = useState("");

  const settings = useAdminAction({ followRedirect: false });
  const store = useAdminAction({
    followRedirect: false,
    onSuccess: () => {
      setSelected([]);
      setDays("");
      setNote("");
    },
  });
  const bulk = useAdminAction({ followRedirect: false, onSuccess: () => setSelected([]) });
  const remove = useAdminAction({ followRedirect: false });

  const periods = useMemo(() => (data && !Array.isArray(data.periods) ? data.periods : {}), [data]);
  const missing = useMemo(() => (data && !Array.isArray(data.missing) ? data.missing : {}), [data]);
  const owners = data?.owners.data ?? [];
  const nowMs = data ? new Date(data.now).getTime() : 0;
  const search = data?.search ?? get("search");

  const historyOf = (key: string) => periods[key] ?? [];
  const currentOf = (key: string) => historyOf(key).filter((period) => new Date(period.starts_at).getTime() <= nowMs).at(-1) ?? null;
  const withPeriod = selected.filter((key) => historyOf(key).length > 0).length;

  const submitPeriod = (event: FormEvent) => {
    event.preventDefault();
    store.mutate({
      method: "POST",
      path: "/admin/po-periods",
      body: { owners: selected, starts_at: startsAt ?? data?.now.slice(0, 16) ?? "", days, note, search },
    });
  };

  const submitSettings = (event: FormEvent) => {
    event.preventDefault();
    settings.mutate({ method: "PUT", path: "/admin/po-periods/settings", body: { normal_ship_days: normal ?? String(data?.normalDays ?? ""), search } });
  };

  const bulkDelete = async () => {
    const ok = await confirm({
      title: `Hapus lama PO ${withPeriod} produk?`,
      description:
        'Semua periode (riwayat) lama PO produk yang dicentang akan dihapus. Batas kirim resi yang terdampak dihitung ulang, dan resi PO-nya bisa menjadi "belum punya batas kirim" sampai lama PO diisi lagi. Tindakan ini tidak dapat dibatalkan.',
      confirmLabel: "Ya, hapus",
      danger: true,
    });
    if (ok) bulk.mutate({ method: "POST", path: "/admin/po-periods/bulk-delete", body: { owners: selected, search } });
  };

  const removePeriod = async (period: Period) => {
    const ok = await confirm({ title: "Hapus periode lama PO ini?", confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/po-periods/${period.id}`, body: { search } });
  };

  const columns: Column<Owner>[] = [
    {
      key: "name",
      header: "Produk",
      sortKey: "name",
      primary: true,
      cell: (owner) => {
        const gap = missing[owner.key];
        return (
          <div className="min-w-0">
            <p className="text-sm font-medium text-ink">
              {owner.name} {!owner.active ? <Badge>Nonaktif</Badge> : null}
            </p>
            <p className="max-w-xs truncate text-[11px] text-stone-400" title={owner.detail}>
              {owner.detail}
            </p>
            {gap ? (
              <p className="mt-1 text-[11px] font-medium text-amber-800">
                {formatNumber(gap.orders)} resi belum punya batas kirim · bayar tertua {formatWall(gap.oldest)}
              </p>
            ) : null}
          </div>
        );
      },
    },
    {
      key: "current",
      header: <span title="Lama PO untuk pesanan yang dibayar saat ini.">Berlaku sekarang</span>,
      mobileLabel: "Berlaku sekarang",
      sortKey: "current",
      cell: (owner) => {
        const current = currentOf(owner.key);
        if (current) return <span className="whitespace-nowrap text-sm font-semibold text-ink">{daysLabel(current.days)}</span>;
        if (missing[owner.key]) return <Badge tone="warning">Belum diisi</Badge>;
        return <span className="text-xs text-stone-400">—</span>;
      },
    },
    {
      key: "history",
      header: (
        <span title="Setiap periode berlaku mulai waktunya sampai periode berikutnya dimulai. Resi memakai periode yang berlaku pada waktu bayarnya.">Riwayat</span>
      ),
      mobileLabel: "Riwayat",
      cell: (owner) => {
        const history = historyOf(owner.key);
        if (!history.length) return <span className="text-xs text-stone-400">Belum ada periode</span>;
        return (
          <ul className="space-y-1">
            {history.map((period, index) => {
              const next = history[index + 1];
              return (
                <li key={period.id} className="flex items-center gap-2 text-xs">
                  <span className="text-stone-700">
                    {formatInstant(period.starts_at)}{" "}
                    <span className="text-stone-400">→ {next ? formatInstant(new Date(next.starts_at).getTime() - 60_000) : "seterusnya"}</span>
                  </span>
                  <span className="font-semibold text-ink">{daysLabel(period.days, true)}</span>
                  {period.note ? (
                    <span className="truncate text-stone-400" title={period.note}>
                      · {period.note}
                    </span>
                  ) : null}
                  {canEdit ? (
                    <button
                      type="button"
                      onClick={(event) => {
                        event.stopPropagation();
                        void removePeriod(period);
                      }}
                      className="ml-auto rounded p-0.5 text-stone-400 hover:bg-rose-50 hover:text-rose-600"
                      title="Hapus periode ini"
                      aria-label={`Hapus periode ${formatInstant(period.starts_at)} ${owner.name}`}
                    >
                      <Icons.trash className="size-3.5" aria-hidden="true" />
                    </button>
                  ) : null}
                </li>
              );
            })}
          </ul>
        );
      },
    },
  ];

  const normalValue = normal ?? (data ? String(data.normalDays) : "");
  const startsValue = startsAt ?? data?.now.slice(0, 16) ?? "";

  return (
    <div className="space-y-4">
      <PageHeader
        title="Lama PO"
        summary="Lama Pre Order tiap produk, sama seperti setelan di TikTok. Batas kirim resi = waktu bayar + lama PO yang berlaku saat itu."
        actions={
          <Button asChild variant="secondary">
            <Link href="/orders?range=semua&deadline=missing">
              <Icons.cart /> Lihat Pesanan
            </Link>
          </Button>
        }
      />

      {data && data.missingOrders > 0 ? (
        <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm" role="status">
          <p className="flex items-center gap-2 font-semibold text-amber-900">
            <Icons.warning className="size-4" aria-hidden="true" /> {formatNumber(data.missingOrders)} resi belum punya batas kirim
          </p>
          <p className="mt-1 text-xs text-amber-800">
            Produknya belum punya lama PO yang berlaku pada waktu bayar pesanannya (ditandai &quot;Belum diisi&quot; di tabel). Untuk pesanan yang sudah berjalan, pilih tanggal mulai
            sebelum pesanan tertua
            {data.oldestOpen ? (
              <>
                {" "}
                (resi belum dikirim tertua dibayar <strong>{formatWall(data.oldestOpen)}</strong>)
              </>
            ) : null}
            .
          </p>
        </div>
      ) : null}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div className="space-y-4 lg:col-span-1">
          <Card>
            <CardHeader title="Pesanan Normal" description="Pesanan yang bukan Pre-order di berkas TikTok." />
            <CardBody>
              <form onSubmit={submitSettings} className="space-y-3" noValidate>
                <Field
                  label="Harus dikirim paling lambat (hari)"
                  hint="Hari setelah dibayar. Instan dan besok sampai selalu hari yang sama."
                  error={firstError(settings.error, "normal_ship_days")}
                >
                  <Input type="number" min={0} max={30} inputMode="numeric" className="w-24" value={normalValue} onChange={(event) => setNormal(event.target.value)} disabled={!canEdit} />
                </Field>
                {canEdit ? (
                  <Button type="submit" variant="secondary" loading={settings.isPending}>
                    <Icons.check /> Simpan
                  </Button>
                ) : null}
              </form>
            </CardBody>
          </Card>

          {canEdit ? (
            <Card>
              <CardHeader title="Tambah Periode" description="Centang produk di tabel, lalu isi kapan mulai berlaku dan berapa hari." />
              <CardBody>
                <form onSubmit={submitPeriod} className="space-y-3" noValidate>
                  <Field
                    label="Mulai berlaku"
                    required
                    hint="Tanggal dan jam, sama seperti saat lama PO diubah di TikTok. Berlaku sampai periode berikutnya dimulai."
                    error={firstError(store.error, "starts_at")}
                  >
                    <Input type="datetime-local" className="w-full" value={startsValue} onChange={(event) => setStartsAt(event.target.value)} required />
                  </Field>
                  <Field label="Lama PO (hari)" required hint="Isi 0 bila produk siap stok (bukan PO): pesanannya memakai aturan Normal." error={firstError(store.error, "days")}>
                    <Input type="number" min={0} max={365} inputMode="numeric" className="w-24" value={days} onChange={(event) => setDays(event.target.value)} required />
                  </Field>
                  <Field label="Catatan" error={firstError(store.error, "note")}>
                    <Input className="w-full" value={note} onChange={(event) => setNote(event.target.value)} placeholder="mis. ikut setelan TikTok 8 Jun" />
                  </Field>
                  {firstError(store.error, "owners") ? (
                    <p className="text-sm text-red-600" role="alert">
                      {firstError(store.error, "owners")}
                    </p>
                  ) : null}
                  <p className="text-xs text-stone-500" aria-live="polite">
                    {selected.length ? `${formatNumber(selected.length)} produk dicentang` : "Belum ada produk yang dicentang."}
                  </p>
                  <Button type="submit" variant="primary" className="w-full" loading={store.isPending}>
                    <Icons.check /> Simpan untuk produk yang dicentang
                  </Button>
                </form>
              </CardBody>
            </Card>
          ) : null}
        </div>

        <Card className="min-w-0 overflow-hidden lg:col-span-2">
          <div className="flex items-center gap-2 border-b border-line p-3">
            <SearchInput value={get("search")} onChange={(value) => update({ search: value })} placeholder="Cari produk atau SKU..." className="min-w-0 flex-1" />
            {get("search") ? (
              <Button variant="ghost" size="icon" aria-label="Reset pencarian" title="Reset" onClick={() => update({ search: null })}>
                <Icons.close />
              </Button>
            ) : null}
          </div>
          {canEdit ? (
            <div className="flex flex-wrap items-center gap-2 border-b border-line px-3 py-2 text-xs">
              {selected.length === 0 ? (
                <span className="text-stone-600">Centang produk untuk tambah periode atau hapus lama PO.</span>
              ) : (
                <span className="text-stone-700" aria-live="polite">
                  <strong>{selected.length}</strong> produk dicentang · <strong>{withPeriod}</strong> punya lama PO
                </span>
              )}
              <div className="ml-auto flex items-center gap-2">
                <Button variant="ghost" size="sm" onClick={() => setSelected(owners.filter((owner) => historyOf(owner.key).length > 0).map((owner) => owner.key))}>
                  <Icons.check /> Centang yang sudah diset
                </Button>
                <Button variant="danger-outline" size="sm" disabled={withPeriod === 0} loading={bulk.isPending} onClick={() => void bulkDelete()}>
                  <Icons.trash /> Hapus lama PO
                </Button>
              </div>
              {firstError(bulk.error, "owners") ? (
                <p className="w-full text-sm text-red-600" role="alert">
                  {firstError(bulk.error, "owners")}
                </p>
              ) : null}
            </div>
          ) : null}
          {error ? (
            <ErrorState error={error} onRetry={() => refetch()} />
          ) : (
            <DataTable
              rows={owners}
              columns={columns}
              rowKey={(owner) => owner.key}
              loading={isLoading || (isFetching && !data)}
              selectable={canEdit}
              selected={selected}
              onSelectedChange={(keys) => setSelected(keys.map(String))}
              sort={sort}
              onSortChange={onSortChange}
              rowClassName={(owner) => (missing[owner.key] ? "bg-amber-50/50" : undefined)}
              caption="Lama PO per produk"
              empty={<EmptyState icon={Icons.boxes} title="Produk tidak ditemukan" description="Coba kata kunci lain." />}
            />
          )}
          <Pagination meta={data?.owners.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="produk" />
        </Card>
      </div>
    </div>
  );
}

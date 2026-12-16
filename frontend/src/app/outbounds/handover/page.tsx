"use client";

import { warehouseFilterDef, type WarehouseOption } from "@/components/domain/warehouse";
import { FilterBar } from "@/components/ui/filter-bar";

import Link from "next/link";
import { useCallback, useEffect, useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { CameraScanner } from "@/components/outbounds/camera-scanner";
import { cameraState, scanError, signal, timestamp } from "@/components/outbounds/scan-feedback";
import type { OutboundRow } from "@/components/outbounds/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { EmptyState, ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { buildUrl, request } from "@/lib/api";
import type { Paginated } from "@/lib/types";
import { formatNumber, formatRelative } from "@/lib/format";
import { cn } from "@/lib/utils";

type QueueRow = OutboundRow & { user?: { id: number; name: string } | null };

interface HandoverData {
  outbounds: Paginated<QueueRow>;
  marketplaces: string[];
  couriers?: string[];
  stores?: string[];
  warehouses?: WarehouseOption[];
  handoverCount: number;
}

interface HandoverScan {
  outbound: { id: number; code: string; tracking_number: string | null; marketplace: string | null; recipient: string | null; units: number };
  shipped: boolean;
  message: string;
  remaining: number;
}

interface SentEntry {
  id: number;
  code: string;
  tracking_number: string | null;
  marketplace: string | null;
  units: number;
  shipped: boolean;
  at: string;
}

/** Serah Terima Paket (admin/outbounds/handover.blade.php). */
export default function HandoverPage() {
  const { query, update } = useQueryState();
  const { data, error, refetch } = useAdminPage<HandoverData>("/admin/outbounds/handover", query);

  const list = (values: string[] | undefined) => (values ?? []).map((value) => ({ value, label: value }));
  const filters = (
    <div className="rounded-xl border border-line bg-white p-3">
      <FilterBar
        search="Cari nomor dokumen, penerima, atau resi..."
        filters={[
          { kind: "select", key: "courier", label: "Kurir", options: list(data?.couriers), primary: true },
          { kind: "select", key: "marketplace", label: "Marketplace", options: list(data?.marketplaces), primary: true },
          { kind: "select", key: "store", label: "Toko", options: list(data?.stores) },
          warehouseFilterDef(data?.warehouses, { primary: false }),
        ]}
      />
    </div>
  );

  return (
    <div className="space-y-4">
      <PageHeader
        title="Serah Terima Paket"
        summary="Paket yang sudah lolos QC dan tinggal diserahkan ke kurir. Scan resinya saat paket berpindah tangan."
        actions={
          <Button asChild variant="secondary">
            <a href={buildUrl("/admin/outbounds/handover/export", query)} download title="Unduh antrean paket sebagai manifest untuk dicocokkan dengan kurir">
              <Icons.download /> Unduh Excel
            </a>
          </Button>
        }
      />
      {error ? <ErrorState error={error} onRetry={() => refetch()} /> : data ? <Station data={data} filters={filters} onPage={(page) => update({ page }, { resetPage: false })} /> : <PageSkeleton />}
    </div>
  );
}

function Station({ data, filters, onPage }: { data: HandoverData; filters: React.ReactNode; onPage: (page: number) => void }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const queryClient = useQueryClient();
  const canApprove = can("outbounds.approve");
  const [code, setCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [feedback, setFeedback] = useState<{ type: "success" | "error"; message: string } | null>(null);
  const [remaining, setRemaining] = useState(data.handoverCount);
  const [sent, setSent] = useState<SentEntry[]>([]);
  const [selected, setSelected] = useState<number[]>([]);
  const input = useRef<HTMLInputElement>(null);
  const action = useAdminAction({ onSuccess: () => setSelected([]) });
  // Paket batal: barang dikembalikan ke rak lalu dokumennya dibuang dari
  // antrean langsung di sini, tanpa membuka detail dokumen.
  const discard = useAdminAction({ followRedirect: false });

  const discardCancelled = async (row: OutboundRow) => {
    const ok = await confirm({
      title: `Hapus ${row.code}?`,
      description: "Pastikan barangnya sudah dikembalikan ke rak. Stok tidak berubah karena paket ini belum dikirim.",
      confirmLabel: "Ya, hapus",
      danger: true,
    });
    if (ok) discard.mutate({ method: "DELETE", path: `/admin/outbounds/${row.id}` });
  };

  useEffect(() => {
    setRemaining(data.handoverCount);
  }, [data.handoverCount]);

  const rows = data.outbounds.data;
  const sentIds = sent.map((entry) => entry.id);
  // Paket batal sengaja tidak bisa dicentang.
  const queued = rows.filter((row) => !row.is_order_cancelled).map((row) => row.id);
  const available = queued.filter((id) => !sentIds.includes(id));
  const chosen = selected.filter((id) => available.includes(id));
  const allChosen = available.length > 0 && chosen.length === available.length;
  const sessionUnits = sent.reduce((sum, entry) => sum + entry.units, 0);

  const focusInput = useCallback(() => {
    if (cameraState.open) return;
    requestAnimationFrame(() => input.current?.focus());
  }, []);

  useEffect(() => {
    if (can("outbounds.post")) focusInput();
  }, [can, focusInput]);

  const submit = async (value?: string) => {
    const scanned = (value ?? code).trim();
    if (!scanned || busy) return;
    setBusy(true);
    setFeedback(null);
    try {
      const payload = await request<HandoverScan>("POST", "/admin/outbounds/handover/scan", { code: scanned });
      setRemaining(payload.remaining);
      setSelected((ids) => ids.filter((id) => id !== payload.outbound.id));
      setSent((entries) => [
        {
          id: payload.outbound.id,
          code: payload.outbound.code,
          tracking_number: payload.outbound.tracking_number ?? payload.outbound.code,
          marketplace: payload.outbound.marketplace,
          units: payload.outbound.units,
          shipped: payload.shipped,
          at: timestamp(),
        },
        ...entries,
      ]);
      setFeedback({ type: "success", message: payload.message });
      signal("complete");
      // Daftar pesanan, stok dan detail dokumen di halaman lain ikut segar.
      void queryClient.invalidateQueries({ queryKey: ["admin"], refetchType: "none" });
    } catch (err) {
      setFeedback({ type: "error", message: scanError(err, "Permintaan gagal diproses.") });
      signal("rejected");
    } finally {
      setBusy(false);
      setCode("");
      focusInput();
    }
  };

  const process = async () => {
    if (!chosen.length) return;
    if (canApprove) {
      const ok = await confirm({
        title: "Proses dan kirim paket yang dipilih?",
        description: "Stok berkurang untuk setiap paket yang dipilih dan tidak bisa dibatalkan.",
        confirmLabel: "Ya, proses",
      });
      if (!ok) return;
    }
    // Filter yang aktif ikut dikirim supaya Laravel kembali ke antrean yang sama.
    const params = new URLSearchParams(window.location.search);
    action.mutate({
      path: "/admin/outbounds/handover",
      body: {
        ids: chosen,
        ...Object.fromEntries(["search", "marketplace", "courier", "store", "warehouse"].map((key) => [key, params.get(key) ?? undefined])),
      },
    });
  };

  const toggle = (id: number, on: boolean) => setSelected((ids) => (on ? [...ids.filter((x) => x !== id), id] : ids.filter((x) => x !== id)));

  return (
    <div className="space-y-4">
      <Can ability="outbounds.post">
        <section aria-label="Scan resi untuk mengirim" className="overflow-hidden rounded-xl border border-line bg-white">
          <div className="flex items-start justify-between gap-4 px-4 pt-4 sm:px-5">
            <div className="min-w-0">
              <p className="text-xs text-stone-500">Serah ke kurir</p>
              <h2 className="mt-0.5 text-lg font-semibold text-ink">Scan resi untuk mengirim</h2>
              <p className="mt-0.5 text-xs leading-relaxed text-stone-500">
                {canApprove ? "Paket yang resinya discan langsung dikirim dan stoknya berkurang." : "Paket yang resinya discan diajukan untuk disetujui."}
              </p>
            </div>
            <dl className="flex shrink-0 items-start gap-4 text-right sm:gap-5" aria-live="polite">
              <div className="flex flex-col-reverse">
                <dt className="text-xs text-stone-500">dikirim</dt>
                <dd className="text-lg font-semibold leading-tight text-emerald-700 tabular">{sent.length}</dd>
              </div>
              <div className="flex flex-col-reverse">
                <dt className="text-xs text-stone-500">antre</dt>
                <dd className="text-lg font-semibold leading-tight text-ink tabular">{formatNumber(remaining)}</dd>
              </div>
            </dl>
          </div>

          <div className="flex items-stretch gap-2 px-4 pt-4 sm:px-5">
            <CameraScanner onCode={(scanned) => submit(scanned)} onClose={focusInput} title="Scan resi untuk mengirim" hint={`${remaining} paket menunggu di antrean.`} feedback={feedback} />
            <form
              className="min-w-0 flex-1"
              role="search"
              aria-label="Scan resi"
              onSubmit={(event) => {
                event.preventDefault();
                void submit();
              }}
            >
              <div className="relative">
                <span className="pointer-events-none absolute inset-y-0 left-0 flex w-10 items-center justify-center text-stone-500">
                  <Icons.search className="size-[18px]" aria-hidden="true" />
                </span>
                <input
                  ref={input}
                  value={code}
                  onChange={(event) => setCode(event.target.value)}
                  type="text"
                  autoComplete="off"
                  autoCapitalize="off"
                  autoCorrect="off"
                  spellCheck={false}
                  enterKeyHint="send"
                  disabled={busy}
                  aria-label="Nomor resi"
                  placeholder="Scan atau ketik nomor resi…"
                  className="block h-12 w-full rounded-lg border border-line bg-white pl-10 pr-24 font-mono text-base text-ink placeholder:font-sans placeholder:text-sm placeholder:text-stone-400 focus:border-stone-400 focus:outline-none focus:ring-2 focus:ring-stone-900/10 disabled:opacity-50"
                />
                <div className="absolute inset-y-0 right-0 flex items-center pr-1.5">
                  <button
                    type="submit"
                    disabled={busy || !code.trim()}
                    className="inline-flex h-9 items-center rounded-md bg-stone-900 px-3.5 text-sm font-medium text-white hover:bg-stone-800 disabled:opacity-40"
                  >
                    {busy ? <Icons.spinner className="size-4 animate-spin" aria-label="Memproses" /> : "Kirim"}
                  </button>
                </div>
              </div>
            </form>
          </div>

          <div className="px-4 pb-4 pt-3 sm:px-5" aria-live="assertive" role="status">
            <div
              className={cn(
                "flex min-h-[3.25rem] items-center gap-2.5 rounded-lg px-3 py-2 transition",
                feedback ? (feedback.type === "success" ? "bg-emerald-50" : "bg-rose-50") : "bg-stone-50",
              )}
            >
              {feedback?.type === "success" ? <Icons.circleCheck className="size-4 shrink-0 text-emerald-700" aria-hidden="true" /> : null}
              {feedback?.type === "error" ? <Icons.circleX className="size-4 shrink-0 text-rose-600" aria-hidden="true" /> : null}
              <p className={cn("text-xs leading-4", feedback ? (feedback.type === "success" ? "text-emerald-800" : "text-rose-700") : "text-stone-400")}>
                {feedback ? feedback.message : "Hasil scan muncul di sini."}
              </p>
            </div>
          </div>
        </section>

        {sent.length ? (
          <section aria-label="Terkirim sesi ini" className="overflow-hidden rounded-xl border border-line bg-white">
            <div className="flex items-center justify-between gap-3 border-b border-line bg-emerald-50 px-4 py-2.5">
              <p className="text-xs text-emerald-700">Terkirim Sesi Ini</p>
              <p className="text-xs text-emerald-700">
                {sent.length} paket · {formatNumber(sessionUnits)} unit
              </p>
            </div>
            <ul className="max-h-44 divide-y divide-stone-50 overflow-y-auto">
              {sent.map((entry) => (
                <li key={entry.id} className="flex items-center gap-3 px-4 py-2.5">
                  <span className="inline-flex size-6 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                    <Icons.check className="size-3" aria-hidden="true" />
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-mono text-xs font-semibold text-ink">{entry.tracking_number}</p>
                    <p className="truncate text-[11px] text-stone-400">{[entry.code, entry.marketplace].filter(Boolean).join(" · ")}</p>
                  </div>
                  <span className={cn("shrink-0 text-[11px] font-semibold", entry.shipped ? "text-emerald-600" : "text-amber-600")}>
                    {entry.shipped ? `${entry.units} unit` : "menunggu setuju"}
                  </span>
                  <span className="shrink-0 font-mono text-[11px] text-stone-400">{entry.at}</span>
                </li>
              ))}
            </ul>
          </section>
        ) : null}
      </Can>

      {filters}

      {!rows.length ? (
        <div className="rounded-xl border border-line bg-white">
          <EmptyState
            icon={Icons.circleCheck}
            title="Tidak ada paket menunggu"
            description="Semua paket yang sudah discan sudah diproses. Paket baru muncul di sini begitu selesai discan di QC Kemas."
            action={
              can("outbounds.scan") ? (
                <Button asChild variant="primary">
                  <Link href="/outbounds/marketplace">
                    <Icons.search /> Buka QC Kemas
                  </Link>
                </Button>
              ) : null
            }
          />
        </div>
      ) : (
        <>
          <div className="sticky top-14 z-20 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-line bg-white/95 px-4 py-2 backdrop-blur">
            <label className="flex cursor-pointer items-center gap-2.5 text-sm text-stone-700">
              <input
                type="checkbox"
                checked={allChosen}
                disabled={!available.length}
                onChange={() => setSelected(allChosen ? [] : [...available])}
                className="size-4 rounded border-stone-300 disabled:opacity-40"
              />
              {chosen.length ? `${chosen.length} paket dipilih` : `Pilih semua (${available.length} paket)`}
            </label>
            <Can ability="outbounds.post">
              <Button variant="primary" disabled={!chosen.length || action.isPending} onClick={process}>
                {canApprove ? <Icons.check /> : <Icons.clock />}
                {canApprove ? "Proses & Kirim" : "Ajukan Persetujuan"}
              </Button>
            </Can>
          </div>

          <div className="overflow-hidden rounded-xl border border-line bg-white">
            {!available.length ? (
              <EmptyState icon={Icons.circleCheck} title="Semua paket di halaman ini sudah dikirim" description="Muat ulang halaman untuk melihat paket berikutnya dari antrean." />
            ) : null}
            <ul className="divide-y divide-stone-50">
              {rows
                .filter((row) => !sentIds.includes(row.id))
                .map((row) => {
                  const cancelled = Boolean(row.is_order_cancelled);
                  const units = formatNumber(row.items_sum_quantity ?? 0);
                  const isChosen = chosen.includes(row.id);
                  return (
                    <li key={row.id} className={cn("flex items-start gap-3 px-4 py-3 transition", cancelled ? "bg-rose-50/60" : "hover:bg-stone-50/50", isChosen && "bg-stone-50/70")}>
                      <label className={cn("flex min-w-0 flex-1 items-start gap-3", cancelled ? "cursor-default" : "cursor-pointer")}>
                        <input
                          type="checkbox"
                          checked={isChosen}
                          disabled={cancelled}
                          onChange={(event) => toggle(row.id, event.target.checked)}
                          aria-label={`Pilih ${row.code}`}
                          className="mt-1 size-4 shrink-0 rounded border-stone-300 disabled:opacity-40"
                        />
                        <div className="min-w-0 flex-1">
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="font-mono text-sm font-semibold text-ink">{row.code}</span>
                            {row.marketplace ? <Badge tone="info">{row.marketplace}</Badge> : null}
                            {cancelled ? (
                              <Badge tone="danger">
                                <Icons.circleX className="size-3" aria-hidden="true" /> Dibatalkan pembeli
                              </Badge>
                            ) : (
                              <Badge tone="success">
                                <Icons.check className="size-3" aria-hidden="true" /> {units} unit discan
                              </Badge>
                            )}
                          </div>
                          <p className="mt-1 truncate font-mono text-xs text-stone-500">{row.packing_code ?? row.tracking_number}</p>
                          {cancelled ? <p className="text-xs font-medium text-rose-700">Kembalikan {units} unit ke rak, lalu hapus dokumen ini.</p> : null}
                          <p className="truncate text-xs text-stone-400">
                            {row.recipient} · {row.items_count ?? 0} SKU · discan {formatRelative(row.resi_verified_at)}
                            {row.user ? ` · oleh ${row.user.name}` : ""}
                          </p>
                        </div>
                      </label>
                      {cancelled ? (
                        <Can ability="outbounds.delete">
                          <Button variant="secondary" size="sm" className="shrink-0" loading={discard.isPending} onClick={() => discardCancelled(row)}>
                            Sudah dikembalikan, hapus
                          </Button>
                        </Can>
                      ) : null}
                      <Button asChild variant="ghost" size="icon-sm" className="shrink-0 text-stone-400">
                        <Link href={`/outbounds/detail?id=${row.id}`} aria-label={`Detail dokumen ${row.code}`} title="Detail dokumen">
                          <Icons.eye />
                        </Link>
                      </Button>
                    </li>
                  );
                })}
            </ul>
            <Pagination meta={data.outbounds.meta} onPageChange={onPage} label="paket" />
          </div>
        </>
      )}
    </div>
  );
}

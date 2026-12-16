"use client";

/**
 * Layar daftar & hasil stok opname (opnames/show.blade + opname-counter.js).
 *
 * Selama sesi berjalan, saldo tercatat dan selisih hanya dikirim server
 * kepada yang berwenang menyetujui; yang lain melihat "Terhitung/Belum".
 */

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { Can, useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { announce, unlockAudio } from "@/components/adjustments/scan-tools";
import { ApprovalActions, ApprovalStatus, Blockers, InfoRow, differenceClass, signed } from "@/components/adjustments/shared";
import { Sku } from "@/components/domain/product";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { EmptyState } from "@/components/ui/feedback";
import { FilterChips } from "@/components/ui/filters";
import { Pagination } from "@/components/ui/pagination";
import { StatCard, StatGrid } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { ApiError, getJson, send } from "@/lib/api";
import { formatDateTime, formatNumber, formatTime } from "@/lib/format";
import type { Paginated } from "@/lib/types";
import { cn } from "@/lib/utils";
import { stationError } from "./station";
import type { Opname, OpnameItem, OpnameProgress, StationCard } from "./types";

export interface OpnameShow {
  opname: Opname;
  items: Paginated<OpnameItem>;
  maySeeVariance: boolean;
  summary: { total: number; counted: number; matched?: number; variance?: number; system_units?: number; counted_units?: number; surplus?: number; shortage?: number };
  progressPercentage: number;
  postingBlockers: string[];
  accuracy: { records: number; units: number; absolute_variance: number } | null;
  contributors: Array<{ name: string; counted: number; variance?: number; last_at: string | null }>;
}

type Get = (key: string) => string;
type Update = (changes: Record<string, string | number | null>, options?: { resetPage?: boolean; replace?: boolean }) => void;

/* ------------------------------------------------------------ header -- */

export function OpnameActions({ opname }: { opname: Opname }) {
  const { can } = useSession();
  const confirm = useConfirm();
  const submit = useAdminAction({ followRedirect: false });

  if (!opname.is_editable) {
    return (
      <>
        <Can ability="opnames.export">
          <Button asChild variant="secondary">
            <a href={`/admin/opnames/${opname.id}/export`} download>
              <Icons.download /> Unduh Excel
            </a>
          </Button>
        </Can>
        <ApprovalActions doc={opname} prefix="opnames" />
      </>
    );
  }

  const approver = can("opnames.approve");
  const onSubmit = async () => {
    if (approver) {
      const ok = await confirm({ title: "Terapkan hasil hitung ini?", description: "Saldo stok langsung disamakan dengan hasil hitung dan tidak bisa dibatalkan.", confirmLabel: "Ya, terapkan" });
      if (!ok) return;
    }
    submit.mutate({ method: "POST", path: `/admin/opnames/${opname.id}/submit` });
  };

  return (
    <>
      <Can ability="opnames.update">
        <Button asChild variant="secondary">
          <Link href={`/opnames/detail/station?id=${opname.id}`}>
            <Icons.search /> Stasiun Hitung
          </Link>
        </Button>
      </Can>
      <Can ability="opnames.post">
        <Button onClick={onSubmit} loading={submit.isPending}>
          {approver ? <Icons.check /> : <Icons.clock />}
          {approver ? "Setujui & Ubah Stok" : "Ajukan Persetujuan"}
        </Button>
      </Can>
    </>
  );
}

/* -------------------------------------------------------------- isi --- */

export function OpnameBody({ data, get, update, reload }: { data: OpnameShow; get: Get; update: Update; reload: () => void }) {
  const { opname, summary, maySeeVariance: reveal } = data;
  const total = summary.total;
  const counted = summary.counted;

  return (
    <div className="space-y-5">
      <StatGrid>
        <StatCard label="Progres Hitung" value={`${formatNumber(counted)}/${formatNumber(total)}`} hint={`${data.progressPercentage}% SKU sudah dihitung`} icon={<Icons.circleCheck />} />
        <StatCard label="Belum Dihitung" value={formatNumber(total - counted)} hint="Barisnya tidak akan mengubah stok" icon={<Icons.clock />} />
        {reveal ? (
          <>
            <StatCard label="Lebih" value={`+${formatNumber(summary.surplus)}`} hint={`${formatNumber(summary.variance)} SKU berselisih`} icon={<Icons.trendingUp />} tone={summary.surplus ? "success" : "neutral"} />
            <StatCard label="Kurang" value={`-${formatNumber(summary.shortage)}`} hint="Unit yang hilang dari catatan" icon={<Icons.warning />} tone={summary.shortage ? "danger" : "neutral"} />
          </>
        ) : (
          <>
            <StatCard label="Petugas" value={formatNumber(data.contributors.length)} hint="Mengerjakan sesi ini" icon={<Icons.users />} />
            <StatCard label="Selisih" value="-" hint="Terbuka setelah hasil diajukan" icon={<Icons.lock />} />
          </>
        )}
      </StatGrid>

      <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <div className="min-w-0 lg:col-span-2">
          {opname.is_editable ? <OpnameCounter key={data.summary.counted} data={data} get={get} update={update} reload={reload} /> : <LockedResults data={data} get={get} update={update} />}
        </div>
        <div className="space-y-5">
          <StatusCard data={data} />
          {data.contributors.length > 0 ? <ContributorsCard data={data} /> : null}
        </div>
      </div>
    </div>
  );
}

/* ----------------------------------------------------- penghitungan --- */

interface RowState {
  type: "saved" | "error";
  message: string;
}

function OpnameCounter({ data, get, update, reload }: { data: OpnameShow; get: Get; update: Update; reload: () => void }) {
  const { can } = useSession();
  const { opname, maySeeVariance: reveal } = data;
  const items = data.items.data;
  const editable = can("opnames.update");
  const base = `/admin/opnames/${opname.id}`;

  // Ketikan dan nilai awal per baris. Nilai awal ikut dikirim supaya hitungan
  // rekan yang masuk sejak halaman dibuka tidak tertimpa diam-diam.
  const [edits, setEdits] = useState<Record<number, { counted: string; damaged: string }>>({});
  const [baselines, setBaselines] = useState<Record<number, { counted: string; damaged: string }>>({});
  const [cards, setCards] = useState<Record<number, StationCard>>({});
  const [state, setState] = useState<Record<number, RowState>>({});
  const [highlighted, setHighlighted] = useState<number | null>(null);
  const [code, setCode] = useState("");
  const [message, setMessage] = useState<{ type: "info" | "error"; text: string }>({ type: "info", text: "" });
  const [settled, setSettled] = useState(data.summary.counted);
  const [fresh, setFresh] = useState<OpnameProgress | null>(null);
  const inputs = useRef<Record<number, HTMLInputElement | null>>({});
  const timers = useRef<Record<number, number>>({});
  const bulk = useAdminAction({ followRedirect: false, onSuccess: () => clearLocal() });

  const serverValue = (item: OpnameItem) => ({ counted: item.counted_quantity === null ? "" : String(item.counted_quantity), damaged: item.damaged_quantity ? String(item.damaged_quantity) : "" });
  const valueOf = (item: OpnameItem) => edits[item.id] ?? serverValue(item);
  const baselineOf = (item: OpnameItem) => baselines[item.id] ?? serverValue(item);
  const isTouched = (item: OpnameItem) => {
    const v = valueOf(item);
    const b = baselineOf(item);
    return v.counted !== b.counted || v.damaged !== b.damaged;
  };

  function clearLocal() {
    setEdits({});
    setBaselines({});
    setCards({});
    setSettled(data.summary.counted);
    setFresh(null);
  }

  // Penyegaran berkala: hanya mengabarkan bahwa isinya berubah. Memuat ulang
  // sendiri akan menghapus angka yang sedang diketik petugas.
  useEffect(() => {
    let polling = false;
    const refresh = async () => {
      if (document.hidden || polling) return;
      polling = true;
      try {
        const payload = await getJson<{ progress: OpnameProgress }>(`${base}/station/progress`);
        setFresh(payload.progress);
      } catch {
        // Penyegaran berikutnya mencoba lagi.
      } finally {
        polling = false;
      }
    };
    const timer = window.setInterval(refresh, 10000);
    const onVisibility = () => {
      if (!document.hidden) void refresh();
    };
    document.addEventListener("visibilitychange", onVisibility);
    const rowTimers = timers.current;
    return () => {
      window.clearInterval(timer);
      document.removeEventListener("visibilitychange", onVisibility);
      Object.values(rowTimers).forEach((t) => window.clearTimeout(t));
    };
  }, [base]);

  const behind = fresh ? fresh.counted - settled : 0;
  const names = fresh ? fresh.counters.map((c) => c.name).join(", ") : "";
  const liveNote = !fresh
    ? ""
    : behind > 0
      ? `${behind} baris lagi dihitung rekan sejak halaman ini dibuka${names ? ` · ${names}` : ""}.`
      : `Hitungan sesi ini baru berubah di layar rekan${names ? ` · ${names}` : ""}.`;

  const flash = (id: number, type: RowState["type"], text: string, timeout = 4000) => {
    window.clearTimeout(timers.current[id]);
    setState((prev) => ({ ...prev, [id]: { type, message: text } }));
    timers.current[id] = window.setTimeout(() => {
      setState((prev) => {
        const next = { ...prev };
        delete next[id];
        return next;
      });
    }, timeout);
  };

  const autosave = async (item: OpnameItem) => {
    if (!editable || !isTouched(item)) return;
    const value = valueOf(item);
    const baseline = baselineOf(item);
    try {
      const payload = (await send("POST", `${base}/station/count`, {
        product_id: item.product_id,
        counted: value.counted === "" ? null : Number(value.counted),
        damaged: value.damaged === "" ? 0 : Number(value.damaged),
        baseline: baseline.counted === "" ? null : Number(baseline.counted),
      })) as unknown as { item: StationCard; progress: OpnameProgress };
      const saved = { counted: payload.item.counted === null ? "" : String(payload.item.counted), damaged: payload.item.damaged ? String(payload.item.damaged) : "" };
      setBaselines((prev) => ({ ...prev, [item.id]: saved }));
      setEdits((prev) => ({ ...prev, [item.id]: saved }));
      setCards((prev) => ({ ...prev, [item.id]: payload.item }));
      flash(item.id, "saved", "Tersimpan.");
      announce("item");
      setSettled(payload.progress.counted);
      setFresh(payload.progress);
    } catch (error) {
      if (error instanceof ApiError && error.status === 409) {
        const body = (error.body ?? {}) as { message?: string; item?: StationCard; progress?: OpnameProgress };
        if (body.progress) {
          setSettled(body.progress.counted);
          setFresh(body.progress);
        }
        if (body.item) {
          const rival = { counted: body.item.counted === null ? "" : String(body.item.counted), damaged: body.item.damaged ? String(body.item.damaged) : "" };
          // Ketikan petugas dibiarkan; nilai awalnya disamakan dengan angka rekan,
          // jadi menyimpan sekali lagi berarti menimpanya dengan sengaja.
          setBaselines((prev) => ({ ...prev, [item.id]: rival }));
          setCards((prev) => ({ ...prev, [item.id]: body.item! }));
        }
        flash(item.id, "error", `${body.message ?? "Baris ini baru saja dihitung petugas lain."} Simpan sekali lagi untuk menimpanya.`, 12000);
        announce("rejected");
        return;
      }
      flash(item.id, "error", stationError(error, "Baris ini gagal disimpan."), 12000);
      announce("error");
    }
  };

  const saveAll = () => {
    const touched = items.filter(isTouched);
    const counts: Record<number, number | null> = {};
    const damagedMap: Record<number, number | null> = {};
    const baselineMap: Record<number, number | null> = {};
    touched.forEach((item) => {
      const v = valueOf(item);
      const b = baselineOf(item);
      counts[item.id] = v.counted === "" ? null : Number(v.counted);
      damagedMap[item.id] = v.damaged === "" ? null : Number(v.damaged);
      baselineMap[item.id] = b.counted === "" ? null : Number(b.counted);
    });
    bulk.mutate({ method: "POST", path: `${base}/count`, body: { counts, damaged: damagedMap, baseline: baselineMap } });
  };

  const jump = () => {
    unlockAudio();
    const value = code.trim().toUpperCase();
    if (!value) return;
    const row = items.find((i) => i.product && (i.product.sku.toUpperCase() === value || (i.product.barcode ?? "").toUpperCase() === value));
    if (!row) {
      setMessage({ type: "info", text: `${value} tidak ada di halaman ini, dicari ke seluruh sesi…` });
      setCode("");
      update({ search: value });
      return;
    }
    setHighlighted(row.id);
    setMessage({ type: "info", text: `${value}: isi jumlah hasil hitungnya.` });
    announce("item");
    setCode("");
    const el = inputs.current[row.id];
    el?.scrollIntoView({ behavior: "smooth", block: "center" });
    window.setTimeout(() => {
      el?.focus();
      el?.select();
    }, 150);
  };

  const setValue = (item: OpnameItem, field: "counted" | "damaged", value: string) => setEdits((prev) => ({ ...prev, [item.id]: { ...valueOf(item), [field]: value } }));

  const filter = get("filter");
  const search = get("search");

  return (
    <div className="space-y-4">
      <Card className="p-3">
        <form
          onSubmit={(e) => {
            e.preventDefault();
            jump();
          }}
        >
          <div className="relative">
            <Icons.search className="pointer-events-none absolute left-3 top-1/2 size-[18px] -translate-y-1/2 text-stone-500" aria-hidden="true" />
            <input
              value={code}
              onChange={(e) => setCode(e.target.value)}
              type="text"
              autoComplete="off"
              autoCapitalize="off"
              spellCheck={false}
              aria-label="Lompat ke barang"
              placeholder="Scan barcode atau ketik SKU untuk melompat…"
              className="block h-11 w-full rounded-lg border border-line bg-white pl-10 pr-4 font-mono text-sm text-ink outline-none placeholder:font-sans focus:border-ink focus:ring-2 focus:ring-ink/10"
            />
          </div>
        </form>
        <p className={cn("mt-2 min-h-4 text-[11px]", message.type === "error" ? "text-red-600" : "text-stone-500")} aria-live="polite">
          {message.text || "Tidak ada di halaman ini? Pencariannya dilanjutkan ke seluruh sesi."}
        </p>
      </Card>

      {behind !== 0 && fresh ? (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-orange-100 px-4 py-2.5 text-xs text-orange-800" role="status">
          <span className="flex items-start gap-2">
            <Icons.users className="mt-px size-3.5 shrink-0" aria-hidden="true" />
            <span>{liveNote}</span>
          </span>
          <button
            type="button"
            className="font-semibold text-amber-900 underline underline-offset-2"
            onClick={() => {
              clearLocal();
              reload();
            }}
          >
            Muat ulang
          </button>
        </div>
      ) : null}

      {search ? (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-stone-100 px-4 py-2.5 text-xs text-stone-600">
          <span>Disaring untuk &ldquo;{search}&rdquo;</span>
          <button type="button" className="font-medium text-ink underline underline-offset-2" onClick={() => update({ search: null })}>
            Tampilkan semua
          </button>
        </div>
      ) : null}

      <Card className="overflow-hidden">
        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3 sm:px-5">
          <FilterChips
            label="Saring baris"
            value={filter}
            onChange={(value) => update({ filter: value })}
            chips={[{ value: "", label: "Semua" }, { value: "uncounted", label: "Belum dihitung" }, ...(reveal ? [{ value: "variance", label: "Berselisih" }] : [])]}
          />
          <Can ability="opnames.update">
            <Button onClick={saveAll} loading={bulk.isPending}>
              <Icons.check /> Simpan Hitungan
            </Button>
          </Can>
        </div>

        {items.length === 0 ? (
          <EmptyState icon={Icons.circleCheck} title="Tidak ada baris pada saringan ini" description="Ganti saringan di atas untuk melihat baris lainnya." />
        ) : (
          <ul className="divide-y divide-stone-100">
            {items.map((item) => {
              const value = valueOf(item);
              const rowState = state[item.id];
              const card = cards[item.id];
              const countedAt = card ? card.counted_at : item.counted_at ? formatTime(item.counted_at) : null;
              const countedBy = card ? card.counted_by : item.counter?.name;
              const isCounted = card ? card.counted !== null : item.is_counted;
              return (
                <li
                  key={item.id}
                  className={cn(
                    "px-4 py-3.5 transition sm:px-5",
                    highlighted === item.id && "bg-amber-50",
                    rowState?.type === "saved" && "bg-emerald-50",
                    rowState?.type === "error" && "bg-red-50",
                  )}
                >
                  <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:gap-4">
                    <div className="min-w-0 flex-1">
                      {item.product ? <Sku value={item.product.sku} /> : null}
                      <p className="mt-1 truncate text-sm font-medium text-ink">{item.product?.name ?? "Barang dihapus"}</p>
                      <p className="text-[11px] text-stone-400">
                        {item.product?.location ? `Rak ${item.product.location} · ` : ""}satuan {item.product?.unit}
                        {countedAt ? ` · dihitung ${countedAt}${countedBy ? ` oleh ${countedBy}` : ""}` : ""}
                      </p>
                      {rowState ? (
                        <p role="status" className={cn("mt-1 text-[11px] font-medium", rowState.type === "saved" ? "text-emerald-600" : "text-red-600")}>
                          {rowState.message}
                        </p>
                      ) : null}
                    </div>
                    <div className="flex items-center gap-3">
                      <div className="w-20 shrink-0 text-right sm:w-24">
                        {reveal ? (
                          <span
                            className={cn(
                              "inline-flex rounded-lg px-2 py-1 text-sm font-semibold tabular",
                              !item.is_counted ? "bg-stone-50 text-stone-300" : item.difference === 0 ? "bg-stone-50 text-stone-500" : (item.difference ?? 0) > 0 ? "bg-emerald-50 text-emerald-700" : "bg-red-50 text-red-700",
                            )}
                          >
                            {item.is_counted ? signed(item.difference) : "-"}
                          </span>
                        ) : (
                          <span className={cn("inline-flex rounded-lg px-2 py-1 text-[11px] font-medium", isCounted ? "bg-emerald-50 text-emerald-700" : "bg-stone-50 text-stone-400")}>{isCounted ? "Terhitung" : "Belum"}</span>
                        )}
                      </div>
                      <div className="flex flex-1 gap-2 sm:flex-none">
                        <div className="flex-1 sm:w-24 sm:flex-none">
                          <label htmlFor={`count-${item.id}`} className="mb-1 block text-center text-[11px] text-stone-400">
                            Bagus
                          </label>
                          <input
                            id={`count-${item.id}`}
                            ref={(el) => {
                              inputs.current[item.id] = el;
                            }}
                            type="number"
                            min={0}
                            max={999999}
                            inputMode="numeric"
                            placeholder="-"
                            value={value.counted}
                            disabled={!editable}
                            onChange={(e) => setValue(item, "counted", e.target.value)}
                            onBlur={() => void autosave(item)}
                            onKeyDown={(e) => {
                              if (e.key === "Enter") {
                                e.preventDefault();
                                void autosave(item);
                              }
                            }}
                            className="h-12 w-full rounded-lg border border-line bg-white text-center text-base font-semibold text-ink tabular outline-none focus:border-ink focus:ring-2 focus:ring-ink/10 disabled:bg-stone-50 sm:h-11 sm:text-sm"
                          />
                        </div>
                        <div className="flex-1 sm:w-24 sm:flex-none">
                          <label htmlFor={`damaged-${item.id}`} className="mb-1 block text-center text-[11px] text-red-400">
                            Rusak
                          </label>
                          <input
                            id={`damaged-${item.id}`}
                            type="number"
                            min={0}
                            max={999999}
                            inputMode="numeric"
                            placeholder="0"
                            value={value.damaged}
                            disabled={!editable}
                            onChange={(e) => setValue(item, "damaged", e.target.value)}
                            onBlur={() => void autosave(item)}
                            onKeyDown={(e) => {
                              if (e.key === "Enter") {
                                e.preventDefault();
                                void autosave(item);
                              }
                            }}
                            className="h-12 w-full rounded-lg border border-line bg-white text-center text-base font-semibold text-red-700 tabular outline-none placeholder:font-normal focus:border-ink focus:ring-2 focus:ring-ink/10 disabled:bg-stone-50 sm:h-11 sm:text-sm"
                          />
                        </div>
                      </div>
                    </div>
                  </div>
                </li>
              );
            })}
          </ul>
        )}
        <Pagination meta={data.items.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="baris" />
      </Card>
    </div>
  );
}

/* --------------------------------------------------- hasil terkunci --- */

function SortHeader({ label, sortKey, get, update, first = "asc", title }: { label: string; sortKey: string; get: Get; update: Update; first?: "asc" | "desc"; title?: string }) {
  const active = get("sort") === sortKey;
  const dir = active ? (get("dir") === "asc" ? "asc" : "desc") : null;
  const next = active ? (dir === "asc" ? "desc" : "asc") : first;
  const Icon = dir === "asc" ? Icons.arrowUp : dir === "desc" ? Icons.arrowDown : Icons.sort;
  return (
    <button type="button" title={title} onClick={() => update({ sort: sortKey, dir: next }, { resetPage: false })} className="inline-flex items-center gap-1 font-medium hover:text-ink" aria-sort={dir === "asc" ? "ascending" : dir === "desc" ? "descending" : undefined}>
      {label}
      <Icon className={cn("size-3", !active && "text-stone-300")} aria-hidden="true" />
    </button>
  );
}

function LockedResults({ data, get, update }: { data: OpnameShow; get: Get; update: Update }) {
  const items = data.items.data;
  const reveal = data.maySeeVariance;
  return (
    <Card className="overflow-hidden">
      <CardHeader title="Hasil Hitung" description={`${formatNumber(data.summary.counted)} dari ${formatNumber(data.summary.total)} SKU dihitung`} />
      <ul className="divide-y divide-stone-100 md:hidden">
        {items.map((item) => (
          <li key={item.id} className="px-4 py-3">
            <p className="text-sm font-medium text-ink">{item.product?.name}</p>
            {item.product ? (
              <div className="mt-1">
                <Sku value={item.product.sku} />
              </div>
            ) : null}
            <dl className="mt-2 grid grid-cols-3 gap-2 text-xs">
              {reveal ? (
                <div>
                  <dt className="text-stone-400">Tercatat</dt>
                  <dd className="text-stone-600 tabular">{formatNumber(item.system_quantity)}</dd>
                </div>
              ) : null}
              <div>
                <dt className="text-stone-400">Hitung</dt>
                <dd className="font-semibold text-ink tabular">{item.is_counted ? formatNumber(item.counted_quantity) : "-"}</dd>
              </div>
              {reveal ? (
                <div>
                  <dt className="text-stone-400">Selisih</dt>
                  <dd className={cn("font-semibold tabular", differenceClass(item.difference))}>{item.is_counted ? signed(item.difference) : "-"}</dd>
                  <ItemNotes item={item} />
                </div>
              ) : null}
            </dl>
            <p className="mt-1 text-[11px] text-stone-400">
              {item.counter?.name ?? "-"}
              {item.counted_at ? ` · ${formatDateTime(item.counted_at)}` : ""}
            </p>
          </li>
        ))}
      </ul>
      <div className="hidden overflow-x-auto md:block">
        <table className="w-full text-sm">
          <caption className="sr-only">Hasil hitung opname</caption>
          <thead className="bg-stone-50 text-xs text-stone-500">
            <tr>
              <th scope="col" className="px-5 py-2.5 text-left">
                <SortHeader label="Barang" sortKey="product" get={get} update={update} />
              </th>
              {reveal ? (
                <th scope="col" className="px-3 py-2.5 text-right">
                  <SortHeader label="Tercatat" sortKey="system" first="desc" get={get} update={update} title="Stok menurut sistem saat sesi dibuka." />
                </th>
              ) : null}
              <th scope="col" className="px-3 py-2.5 text-right">
                <SortHeader label="Hitung" sortKey="counted" first="desc" get={get} update={update} title="Hasil hitung fisik di rak." />
              </th>
              {reveal ? (
                <th scope="col" className="px-3 py-2.5 text-right">
                  <SortHeader label="Selisih" sortKey="difference" get={get} update={update} title="Hitung dikurangi tercatat. Minus berarti barang kurang dari catatan." />
                </th>
              ) : null}
              <th scope="col" className="px-5 py-2.5 text-left font-medium">
                Dihitung Oleh
              </th>
            </tr>
          </thead>
          <tbody className="divide-y divide-stone-100">
            {items.map((item) => (
              <tr key={item.id}>
                <td className="px-5 py-3">
                  <p className="font-medium text-ink">{item.product?.name}</p>
                  {item.product ? (
                    <div className="mt-1">
                      <Sku value={item.product.sku} />
                    </div>
                  ) : null}
                </td>
                {reveal ? <td className="px-3 py-3 text-right text-stone-500 tabular">{formatNumber(item.system_quantity)}</td> : null}
                <td className="px-3 py-3 text-right font-semibold text-ink tabular">{item.is_counted ? formatNumber(item.counted_quantity) : "-"}</td>
                {reveal ? (
                  <td className="px-3 py-3 text-right">
                    <span className={cn("font-semibold tabular", item.difference === 0 || item.difference === null ? "text-stone-400" : differenceClass(item.difference))}>{item.is_counted ? signed(item.difference) : "-"}</span>
                    <ItemNotes item={item} />
                  </td>
                ) : null}
                <td className="px-5 py-3">
                  <p className="text-xs text-stone-600">{item.counter?.name ?? "-"}</p>
                  {item.counted_at ? <p className="text-[11px] text-stone-400">{formatDateTime(item.counted_at)}</p> : null}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <Pagination meta={data.items.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="baris" />
    </Card>
  );
}

function ItemNotes({ item }: { item: OpnameItem }) {
  return (
    <>
      {item.applied_differently ? <p className="text-[11px] text-amber-600">dibukukan {item.applied_difference}</p> : null}
      {item.damaged_quantity > 0 ? <p className="text-[11px] font-medium text-red-600">{formatNumber(item.damaged_quantity)} rusak</p> : null}
    </>
  );
}

/* ----------------------------------------------------------- samping -- */

function StatusCard({ data }: { data: OpnameShow }) {
  const { opname, summary, accuracy, maySeeVariance: reveal } = data;
  const uncounted = summary.total - summary.counted;
  const tone = accuracy ? (accuracy.records >= 95 ? "emerald" : accuracy.records >= 80 ? "amber" : "red") : "stone";
  return (
    <Card>
      <CardHeader title="Status Sesi" />
      <CardBody className="space-y-5">
        <ApprovalStatus doc={opname} />
        {opname.is_editable ? <Blockers items={data.postingBlockers} /> : null}
        <dl className="space-y-3">
          {opname.warehouse ? <InfoRow label="Gudang">{opname.warehouse.name}</InfoRow> : null}
          <InfoRow label="Cakupan">{opname.scope_label}</InfoRow>
          <InfoRow label="Barang dipotret">{formatNumber(summary.total)} SKU</InfoRow>
          {reveal ? <InfoRow label="Berselisih">{formatNumber(summary.variance)} SKU</InfoRow> : null}
          <InfoRow label="Dibuka oleh">{opname.user?.name ?? "-"}</InfoRow>
        </dl>

        {!reveal ? (
          <p className="flex items-start gap-2 border-t border-line pt-4 text-[11px] leading-relaxed text-stone-500">
            <Icons.lock className="mt-px size-3.5 shrink-0" aria-hidden="true" />
            <span>Saldo tercatat dan selisihnya disembunyikan selama sesi berjalan, supaya hasil hitung benar-benar berasal dari rak. Angkanya terbuka setelah hasil diajukan untuk disetujui.</span>
          </p>
        ) : null}

        {reveal && accuracy && summary.counted > 0 ? (
          <div className="border-t border-line pt-4">
            <div className="flex items-baseline justify-between gap-3">
              <p className="text-xs text-stone-400">Akurasi Catatan</p>
              <p className={cn("text-2xl font-semibold", { emerald: "text-emerald-600", amber: "text-amber-600", red: "text-red-600", stone: "text-stone-600" }[tone])}>{accuracy.records}%</p>
            </div>
            <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-stone-100" role="progressbar" aria-valuenow={accuracy.records} aria-valuemin={0} aria-valuemax={100} aria-label="Akurasi catatan">
              <div className={cn("h-full rounded-full", { emerald: "bg-emerald-500", amber: "bg-amber-500", red: "bg-red-500", stone: "bg-stone-400" }[tone])} style={{ width: `${accuracy.records}%` }} />
            </div>
            <p className="mt-1.5 text-[11px] leading-relaxed text-stone-400">
              {formatNumber(summary.matched)} dari {formatNumber(summary.counted)} SKU yang dihitung sudah sesuai catatan.
            </p>
            <dl className="mt-3 space-y-2 text-xs">
              <InfoRow label="Akurasi per unit">{accuracy.units}%</InfoRow>
              <InfoRow label="Tercatat vs ditemukan">
                {formatNumber(summary.system_units)} → {formatNumber(summary.counted_units)} unit
              </InfoRow>
              <InfoRow label="Total meleset">{formatNumber(accuracy.absolute_variance)} unit</InfoRow>
            </dl>
          </div>
        ) : null}

        {opname.is_editable && uncounted > 0 ? (
          <p className="flex items-start gap-2 rounded-xl bg-amber-50 px-3 py-2.5 text-[11px] leading-relaxed text-amber-800 ring-1 ring-inset ring-amber-200">
            <Icons.warning className="mt-px size-3.5 shrink-0" aria-hidden="true" />
            <span>{formatNumber(uncounted)} SKU belum dihitung. Barisnya dilewati saat hasil diterapkan, stoknya dibiarkan apa adanya, bukan dianggap nol.</span>
          </p>
        ) : null}

        {opname.note ? <p className="border-t border-line pt-4 text-xs leading-relaxed text-stone-500">{opname.note}</p> : null}
      </CardBody>
    </Card>
  );
}

function ContributorsCard({ data }: { data: OpnameShow }) {
  const counted = data.summary.counted;
  return (
    <Card>
      <CardHeader title="Petugas yang Menghitung" description={`${data.contributors.length} orang mengerjakan sesi ini`} />
      <CardBody>
        <ul className="divide-y divide-stone-100">
          {data.contributors.map((c) => (
            <li key={c.name} className="flex items-center gap-3 py-3 first:pt-0 last:pb-0">
              <span className="inline-flex size-8 shrink-0 items-center justify-center rounded-full bg-stone-100 text-[11px] font-semibold uppercase text-stone-600" aria-hidden="true">
                {c.name
                  .split(/\s+/)
                  .slice(0, 2)
                  .map((p) => p[0])
                  .join("")}
              </span>
              <div className="min-w-0 flex-1">
                <p className="truncate text-sm font-medium text-ink">{c.name}</p>
                <p className="text-[11px] text-stone-400">
                  {formatNumber(c.counted)} SKU dihitung
                  {c.variance !== undefined ? ` · ${formatNumber(c.variance)} berselisih` : ""}
                  {c.last_at ? ` · terakhir ${c.last_at.slice(11, 16)}` : ""}
                </p>
              </div>
              <span className="shrink-0 rounded-lg bg-stone-50 px-2 py-1 text-xs font-semibold text-stone-700 tabular">{counted > 0 ? Math.round((c.counted / counted) * 100) : 0}%</span>
            </li>
          ))}
        </ul>
      </CardBody>
    </Card>
  );
}

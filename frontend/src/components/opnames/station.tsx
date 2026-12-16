"use client";

/**
 * Stasiun hitung stok opname (opnames/station.blade + opname-station.js).
 *
 *   scan/ketik SKU → kartunya terbuka → ketik jumlah → Enter → SKU berikutnya
 *
 * Fokus tetap di satu kolom: pemindai barcode berperilaku seperti papan
 * ketik, jadi jumlahnya diketik ke kolom yang sama dengan kodenya. Kolom di
 * kartu hanya untuk yang memakai sentuhan. Saldo tercatat tidak pernah
 * dikirim server ke layar ini.
 */

import Link from "next/link";
import { useCallback, useEffect, useRef, useState } from "react";
import { Icons } from "@/components/icons";
import { CameraScanButton, announce, cameraState, timestamp, unlockAudio, type FeedbackKind } from "@/components/adjustments/scan-tools";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { ApiError, getJson, send } from "@/lib/api";
import { cn } from "@/lib/utils";
import type { Opname, OpnameProgress, StationCard } from "./types";

const QUANTITY_ONLY = /^(\d{1,4})(?:\s*[rR](\d{1,4}))?$/;
const LARGE_QUANTITY = /^\d{1,6}$/;
const LIVE_INTERVAL = 10000;

interface LookupResult {
  status: "ready" | "out_of_scope";
  message: string;
  item: StationCard;
  quick?: { counted: number | null; damaged: number };
  progress: OpnameProgress;
}

interface CountResult {
  saved: boolean;
  conflict: boolean;
  message: string;
  item: StationCard;
  progress: OpnameProgress;
}

interface HistoryEntry {
  id: number;
  sku: string;
  name: string;
  counted: number | null;
  damaged: number;
  unit: string;
  at: string;
}

/** Pesan galat endpoint JSON stasiun (422 errors.code dan sejenisnya). */
export function stationError(error: unknown, fallback = "Gagal diproses."): string {
  if (error instanceof ApiError) {
    const errors = error.errors ?? {};
    return errors.code?.[0] ?? errors.counted?.[0] ?? errors.damaged?.[0] ?? error.message ?? fallback;
  }
  return fallback;
}

export function OpnameStation({ opname, initialProgress }: { opname: Opname; initialProgress: OpnameProgress }) {
  const base = `/admin/opnames/${opname.id}/station`;
  const input = useRef<HTMLInputElement>(null);

  const [code, setCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [feedback, setFeedback] = useState<{ type: "success" | "error"; message: string } | null>(null);
  const [progress, setProgress] = useState<OpnameProgress>(initialProgress);
  const [card, setCard] = useState<StationCard | null>(null);
  const [status, setStatus] = useState<"ready" | "out_of_scope" | null>(null);
  const [conflict, setConflict] = useState<string | null>(null);
  const [counted, setCounted] = useState("");
  const [damaged, setDamaged] = useState("");
  const [history, setHistory] = useState<HistoryEntry[]>([]);
  const [taken, setTaken] = useState<string | null>(null);
  const [polling, setPolling] = useState(false);

  // Nilai terkini untuk penyegaran berkala (interval tidak ikut dirender ulang).
  const live = useRef({ card, busy, polling: false, taken });
  useEffect(() => {
    live.current.card = card;
    live.current.busy = busy;
    live.current.taken = taken;
  }, [card, busy, taken]);

  const outOfScope = status === "out_of_scope";

  const focusInput = useCallback(() => {
    if (cameraState.open) return;
    window.setTimeout(() => input.current?.focus(), 0);
  }, []);

  const report = (type: "success" | "error", message: string, sound?: FeedbackKind) => {
    setFeedback({ type, message });
    announce(sound ?? (type === "success" ? "item" : "error"));
  };

  const reset = () => {
    setCard(null);
    setStatus(null);
    setConflict(null);
    setTaken(null);
    setCounted("");
    setDamaged("");
    setCode("");
  };

  /* ------------------------------------------------------------ live -- */

  const watch = useCallback((item: StationCard | null) => {
    const current = live.current.card;
    if (!item || !current || item.product_id !== current.product_id || item.counted === current.counted || item.counted_by_me) {
      setTaken(null);
      return;
    }
    const by = item.counted_by ?? "petugas lain";
    const message =
      item.counted === null
        ? `${by} baru saja mengosongkan hitungan barang ini.`
        : `${by} baru saja menghitung barang ini ${item.counted}${item.counted_at ? ` pukul ${item.counted_at}` : ""}.`;
    if (live.current.taken !== message) announce("rejected");
    setTaken(message);
  }, []);

  useEffect(() => {
    const refresh = async () => {
      if (document.hidden || live.current.busy || live.current.polling) return;
      live.current.polling = true;
      setPolling(true);
      try {
        const current = live.current.card;
        const payload = await getJson<{ progress: OpnameProgress; item: StationCard | null }>(`${base}/progress`, current ? { product_id: current.product_id } : undefined);
        setProgress(payload.progress);
        watch(payload.item);
      } catch {
        // Jaringan gudang putus-putus; penyegaran berikutnya mencoba lagi.
      } finally {
        live.current.polling = false;
        setPolling(false);
      }
    };
    const timer = window.setInterval(refresh, LIVE_INTERVAL);
    const onVisibility = () => {
      if (!document.hidden) void refresh();
    };
    document.addEventListener("visibilitychange", onVisibility);
    return () => {
      window.clearInterval(timer);
      document.removeEventListener("visibilitychange", onVisibility);
    };
  }, [base, watch]);

  useEffect(() => {
    focusInput();
  }, [focusInput]);

  /* ------------------------------------------------------- simpan ----- */

  const save = async (options: { force?: boolean; values?: { counted: string; damaged: string }; target?: StationCard; scope?: string | null } = {}) => {
    const current = options.target ?? card;
    if (!current || (busy && !options.target)) return;
    const values = options.values ?? { counted, damaged };
    const countedValue = values.counted === "" ? null : Math.max(0, Number(values.counted) || 0);
    const damagedValue = values.damaged === "" ? 0 : Math.max(0, Number(values.damaged) || 0);
    const adopting = (options.scope ?? status) === "out_of_scope";

    setBusy(true);
    setFeedback(null);
    try {
      const payload = (await send("POST", `${base}/count`, {
        product_id: current.product_id,
        counted: countedValue,
        damaged: damagedValue,
        baseline: current.counted,
        force: options.force ?? false,
        adopt: adopting,
      })) as unknown as CountResult;
      setProgress(payload.progress);
      setHistory((prev) =>
        [
          { id: payload.item.product_id, sku: payload.item.sku, name: payload.item.name, counted: countedValue, damaged: damagedValue, unit: payload.item.unit, at: timestamp() },
          ...prev.filter((e) => e.id !== payload.item.product_id),
        ].slice(0, 10),
      );
      report("success", payload.message, "item");
      reset();
    } catch (error) {
      if (error instanceof ApiError && error.status === 409) {
        const body = (error.body ?? {}) as Partial<CountResult>;
        if (body.progress) setProgress(body.progress);
        if (body.item) setCard(body.item);
        setStatus("ready");
        setConflict(body.message ?? "Baris ini baru saja dihitung petugas lain.");
        setTaken(null);
        announce("rejected");
        return;
      }
      report("error", stationError(error), "error");
    } finally {
      setBusy(false);
      focusInput();
    }
  };

  const open = (payload: LookupResult) => {
    setCard(payload.item);
    setStatus(payload.status);
    setConflict(null);
    setTaken(null);
    const quick = payload.quick;
    const hasQuick = quick?.counted !== null && quick?.counted !== undefined;
    const next = {
      counted: hasQuick ? String(quick!.counted) : payload.item.counted === null ? "" : String(payload.item.counted),
      damaged: hasQuick ? (quick!.damaged ? String(quick!.damaged) : "") : payload.item.damaged ? String(payload.item.damaged) : "",
    };
    setCounted(next.counted);
    setDamaged(next.damaged);
    announce("item");
    return next;
  };

  const lookup = async (value: string) => {
    setBusy(true);
    setFeedback(null);
    let autosave: null | { target: StationCard; values: { counted: string; damaged: string }; scope: string } = null;
    try {
      const payload = (await send("POST", `${base}/lookup`, { code: value })) as unknown as LookupResult;
      setProgress(payload.progress);
      const values = open(payload);
      if (payload.status !== "out_of_scope" && payload.quick?.counted !== null && payload.quick?.counted !== undefined) {
        autosave = { target: payload.item, values, scope: payload.status };
      }
    } catch (error) {
      if (card && LARGE_QUANTITY.test(value)) {
        setCounted(value);
        autosave = { target: card, values: { counted: value, damaged }, scope: status ?? "ready" };
      } else {
        report("error", stationError(error), "rejected");
      }
    } finally {
      setBusy(false);
      setCode("");
      focusInput();
    }
    if (autosave) await save({ target: autosave.target, values: autosave.values, scope: autosave.scope });
  };

  const submit = async (raw = code.trim()) => {
    unlockAudio();
    if (busy) return;
    if (!raw) {
      if (card) await save();
      return;
    }
    const quantity = card ? raw.match(QUANTITY_ONLY) : null;
    if (quantity) {
      const values = { counted: quantity[1], damaged: quantity[2] ?? "" };
      setCounted(values.counted);
      setDamaged(values.damaged);
      setCode("");
      await save({ values });
      return;
    }
    await lookup(raw);
  };

  const keepTheirs = () => {
    if (!card) return;
    report("success", `${card.sku} dibiarkan seperti hitungan rekan.`, "item");
    reset();
    focusInput();
  };

  /* ------------------------------------------------------- tampilan --- */

  const title = !card ? "Scan atau ketik SKU barang" : outOfScope ? "Barang di luar cakupan sesi" : `Berapa isi rak untuk ${card.sku}?`;
  const hint = conflict
    ? conflict
    : taken
      ? `${taken} Simpan tetap akan menanyakan lebih dulu.`
      : !card
        ? `${progress.remaining} SKU lagi. Ketik "SKU 12" untuk langsung menyimpan jumlahnya.`
        : outOfScope
          ? "Isi jumlahnya, lalu barisnya ditambahkan ke sesi ini."
          : card.counted === null
            ? "Ketik jumlahnya lalu tekan Enter."
            : `Sudah dihitung ${card.counted_by_me ? "Anda" : (card.counted_by ?? "petugas lain")} ${card.counted_at ?? ""}, angka baru menggantikannya.`;

  return (
    <div className="mx-auto w-full max-w-3xl space-y-4">
      <Card className="overflow-hidden">
        <div className="px-4 pt-6 text-center sm:px-10">
          <span className="inline-flex rounded-full bg-stone-100 px-2.5 py-0.5 text-xs font-medium text-stone-700 tabular">
            {progress.counted} dari {progress.total} SKU dihitung
          </span>
          <h2 className="mt-3 text-xl font-semibold text-ink sm:text-2xl" aria-live="polite">
            {title}
          </h2>
          <p className={cn("mx-auto mt-2 max-w-md text-sm leading-relaxed", conflict ? "text-orange-700" : "text-stone-500")}>{hint}</p>
        </div>

        <div className="p-4 sm:p-8 sm:pt-6">
          <div className="flex items-stretch gap-2">
            <CameraScanButton
              title={card ? `Isi jumlah untuk ${card.sku}` : "Scan barcode barang"}
              hint={`${progress.remaining} SKU lagi belum dihitung.`}
              onDetected={(detected) => void submit(detected.trim())}
              disabled={busy}
              className="h-14"
            />
            <form
              className="min-w-0 flex-1"
              onSubmit={(e) => {
                e.preventDefault();
                void submit();
              }}
            >
              <div className="relative">
                <Icons.search className="pointer-events-none absolute left-4 top-1/2 size-5 -translate-y-1/2 text-stone-500" aria-hidden="true" />
                <input
                  ref={input}
                  value={code}
                  onChange={(e) => setCode(e.target.value)}
                  type="text"
                  autoComplete="off"
                  autoCapitalize="off"
                  spellCheck={false}
                  disabled={busy}
                  aria-label={card ? `Jumlah untuk ${card.sku}` : "Kode barang"}
                  placeholder={card ? "Ketik jumlah lalu Enter…" : "Scan barcode atau ketik SKU…"}
                  className="block h-14 w-full rounded-lg border border-line bg-white pl-12 pr-24 font-mono text-lg text-ink outline-none placeholder:font-sans placeholder:text-sm focus:border-ink focus:ring-2 focus:ring-ink/10 disabled:opacity-60"
                />
                <div className="absolute inset-y-0 right-0 flex items-center pr-2">
                  <Button type="submit" disabled={busy} loading={busy} className="h-10 px-4">
                    {card ? "Simpan" : "Cari"}
                  </Button>
                </div>
              </div>
            </form>
          </div>

          {card ? (
            <div className="mt-4 rounded-lg border border-line bg-stone-50 p-4">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="font-mono text-sm font-semibold text-ink">{card.sku}</p>
                  <p className="mt-0.5 text-sm text-stone-600">{card.name}</p>
                  <div className="mt-2 flex flex-wrap items-center gap-1.5">
                    {card.location ? (
                      <Badge tone="neutral">
                        <Icons.package className="size-3" aria-hidden="true" /> {card.location}
                      </Badge>
                    ) : null}
                    {card.category ? <Badge tone="neutral">{card.category}</Badge> : null}
                  </div>
                </div>
                <Button
                  variant="ghost"
                  onClick={() => {
                    reset();
                    focusInput();
                  }}
                >
                  Batal
                </Button>
              </div>

              {outOfScope ? (
                <p className="mt-4 flex items-start gap-2 rounded-lg bg-orange-100 px-3 py-2.5 text-xs leading-relaxed text-orange-800">
                  <Icons.warning className="mt-px size-4 shrink-0" aria-hidden="true" />
                  <span>Barang ini di luar cakupan sesi. Menyimpan hitungannya sekaligus menambahkan barisnya ke sesi ini.</span>
                </p>
              ) : null}

              {taken && !conflict ? (
                <p role="status" className="mt-4 flex items-start gap-2 rounded-lg bg-orange-100 px-3 py-2.5 text-xs leading-relaxed text-orange-800">
                  <Icons.users className="mt-px size-4 shrink-0" aria-hidden="true" />
                  <span>{taken}</span>
                </p>
              ) : null}

              {conflict ? (
                <div role="alert" className="mt-4 rounded-lg bg-orange-100 p-3">
                  <p className="text-xs leading-relaxed text-orange-800">{conflict}</p>
                  <div className="mt-3 flex flex-wrap gap-2">
                    <Button
                      className="bg-orange-500 text-white hover:bg-orange-600"
                      onClick={() => {
                        setConflict(null);
                        void save({ force: true });
                      }}
                    >
                      Timpa dengan {counted === "" ? "kosong" : counted}
                    </Button>
                    <Button variant="secondary" onClick={keepTheirs}>
                      Pakai angka rekan
                    </Button>
                  </div>
                </div>
              ) : null}

              <div className="mt-4 flex gap-3">
                <div className="flex-1">
                  <label htmlFor="station-counted" className="mb-1 block text-[13px] font-medium text-stone-700">
                    Bagus
                  </label>
                  <Input
                    id="station-counted"
                    type="number"
                    min={0}
                    max={999999}
                    inputMode="numeric"
                    placeholder="-"
                    value={counted}
                    onChange={(e) => setCounted(e.target.value)}
                    onKeyDown={(e) => {
                      if (e.key === "Enter") {
                        e.preventDefault();
                        void save();
                      }
                    }}
                    className="h-11 bg-white text-center text-base font-semibold tabular"
                  />
                </div>
                <div className="flex-1">
                  <label htmlFor="station-damaged" className="mb-1 block text-[13px] font-medium text-red-600">
                    Rusak
                  </label>
                  <Input
                    id="station-damaged"
                    type="number"
                    min={0}
                    max={999999}
                    inputMode="numeric"
                    placeholder="0"
                    value={damaged}
                    onChange={(e) => setDamaged(e.target.value)}
                    onKeyDown={(e) => {
                      if (e.key === "Enter") {
                        e.preventDefault();
                        void save();
                      }
                    }}
                    className="h-11 bg-white text-center text-base font-semibold text-red-600 tabular"
                  />
                </div>
                <div className="flex items-end">
                  <Button onClick={() => void save()} disabled={busy} className="h-11 px-4 sm:px-5">
                    <Icons.check /> {outOfScope ? "Tambah & Simpan" : "Simpan"}
                  </Button>
                </div>
              </div>
            </div>
          ) : null}

          {feedback ? (
            <div role="status" className={cn("mt-4 flex items-start gap-3 rounded-lg p-3.5", feedback.type === "success" ? "bg-emerald-100" : "bg-red-100")}>
              {feedback.type === "success" ? (
                <Icons.circleCheck className="mt-0.5 size-4 shrink-0 text-emerald-700" aria-hidden="true" />
              ) : (
                <Icons.circleX className="mt-0.5 size-4 shrink-0 text-red-600" aria-hidden="true" />
              )}
              <p className={cn("text-sm", feedback.type === "success" ? "text-emerald-800" : "text-red-700")}>{feedback.message}</p>
            </div>
          ) : null}

          <div className="mt-6">
            <div className="flex items-baseline justify-between gap-3 text-xs text-stone-500">
              <span>Kemajuan sesi</span>
              <span className="tabular">{progress.percentage}%</span>
            </div>
            <div className="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-stone-100" role="progressbar" aria-valuenow={progress.percentage} aria-valuemin={0} aria-valuemax={100} aria-label="Kemajuan sesi">
              <div className="h-full rounded-full bg-blue-500 transition-all duration-500" style={{ width: `${progress.percentage}%` }} />
            </div>
            <p className="mt-2 text-[11px] text-stone-500">
              Anda menghitung {progress.mine} SKU · {progress.remaining} belum dihitung siapa pun
            </p>
          </div>
        </div>
      </Card>

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <Card>
          <CardHeader title="Baru Saja Dihitung" description="Tekan barisnya untuk menghitung ulang" />
          <CardBody>
            {history.length === 0 ? (
              <p className="py-6 text-center text-xs text-stone-400">Belum ada barang yang dihitung di layar ini.</p>
            ) : (
              <ul className="divide-y divide-stone-100">
                {history.map((entry) => (
                  <li key={entry.id}>
                    <button
                      type="button"
                      onClick={() => void submit(entry.sku)}
                      className="-mx-2 flex w-[calc(100%+1rem)] items-center gap-3 rounded-md px-2 py-2.5 text-left transition hover:bg-stone-50"
                    >
                      <div className="min-w-0 flex-1">
                        <p className="font-mono text-xs font-semibold text-ink">{entry.sku}</p>
                        <p className="truncate text-[11px] text-stone-400">{entry.name}</p>
                      </div>
                      <div className="shrink-0 text-right">
                        <p className="text-sm font-semibold text-ink tabular">
                          {entry.counted === null ? "-" : entry.counted} <span className="text-[11px] font-normal text-stone-400">{entry.unit}</span>
                        </p>
                        <p className="text-[10px] text-stone-400">
                          {entry.at}
                          {entry.damaged > 0 ? <span className="text-red-500"> · {entry.damaged} rusak</span> : null}
                        </p>
                      </div>
                    </button>
                  </li>
                ))}
              </ul>
            )}
          </CardBody>
        </Card>

        <Card>
          <CardHeader
            title="Petugas di Sesi Ini"
            description="Ikut berubah saat rekan menghitung"
            action={
              <span className={cn("inline-flex items-center gap-1.5 text-[11px] font-medium", polling ? "text-emerald-700" : "text-stone-400")}>
                <span className="relative flex size-2">
                  {polling ? <span className="absolute inline-flex size-full animate-ping rounded-full bg-emerald-400 opacity-75" /> : null}
                  <span className={cn("relative inline-flex size-2 rounded-full", polling ? "bg-emerald-500" : "bg-stone-300")} />
                </span>
                Langsung
              </span>
            }
          />
          <CardBody>
            {progress.counters.length === 0 ? (
              <p className="py-6 text-center text-xs text-stone-400">Belum ada yang menghitung di sesi ini.</p>
            ) : (
              <ul className="divide-y divide-stone-100">
                {progress.counters.map((counter) => (
                  <li key={counter.name} className="flex items-center gap-3 py-3">
                    <span className="inline-flex size-7 shrink-0 items-center justify-center rounded-full bg-blue-100 text-[11px] font-medium uppercase text-blue-700" aria-hidden="true">
                      {counter.name.slice(0, 2)}
                    </span>
                    <p className="min-w-0 flex-1 truncate text-sm font-medium text-ink">{counter.name}</p>
                    <span className="rounded-full bg-stone-100 px-2 py-0.5 text-xs text-stone-700 tabular">{counter.counted} SKU</span>
                  </li>
                ))}
              </ul>
            )}
            <p className="mt-4 border-t border-line pt-3 text-[11px] leading-relaxed text-stone-400">
              Angkanya disegarkan sendiri tiap sepuluh detik selama layar ini terlihat. Bila rekan menghitung barang yang sedang Anda pegang, kabarnya muncul di kartu sebelum Anda sempat mengetik.
            </p>
          </CardBody>
        </Card>
      </div>

      <p className="text-center text-xs text-stone-500">
        Selesai menghitung?{" "}
        <Link href={`/opnames/detail?id=${opname.id}`} className="font-medium text-ink underline underline-offset-2">
          Buka daftar hasil
        </Link>{" "}
        untuk memeriksa sisa yang belum dihitung dan mengajukannya.
      </p>
    </div>
  );
}

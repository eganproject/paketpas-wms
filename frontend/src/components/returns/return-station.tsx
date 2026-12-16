"use client";

/**
 * Stasiun retur marketplace (admin/returns/marketplace + resources/js/return-station.js).
 *
 * Satu layar dipakai berulang tanpa berpindah halaman:
 *   scan resi, periksa isi paket, terima, lalu menunggu resi berikutnya.
 *
 * Resi yang tidak ada di pesanan toko tidak menghentikan alur: dokumennya dibentuk
 * begitu barang pertama discan. Operator hanya mengisi rusak dan hilang,
 * layak jual dihitung dari sisanya.
 */

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { CameraScanButton, announce, cameraState, timestamp, unlockAudio, type FeedbackKind } from "@/components/adjustments/scan-tools";
import { StatusBadge, type ApprovalDoc } from "@/components/adjustments/shared";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { ApiError, send } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

type Stage = "resi" | "collect" | "review" | "finishing";
type Tone = "success" | "warning" | "error";

interface StationDocument {
  id: number;
  code: string;
  tracking_number: string | null;
  marketplace: string | null;
  sender: string | null;
  order_number: string | null;
}

interface PayloadItem {
  id: number;
  sku: string;
  name: string;
  barcode: string | null;
  unit: string;
  quantity: number;
  good: number;
  damaged: number;
}

interface StationItem extends PayloadItem {
  damagedInput: number | "";
  missingInput: number | "";
}

interface ForeignEntry {
  id: number;
  description: string;
  quantity: number;
  photo_url: string | null;
}

interface StationPayload {
  found?: boolean;
  tracking_number?: string;
  message?: string;
  warning?: string | null;
  return?: StationDocument;
  items?: PayloadItem[];
  foreign?: ForeignEntry[];
  scanned?: { sku: string; name: string; quantity: number; unit: string };
  candidates?: Array<{ sku: string; name: string; unit: string }>;
}

interface Completed {
  id: number;
  code: string;
  tracking_number: string | null;
  good: number;
  damaged: number;
  missing: number;
  foreign: number;
  at: string;
}

interface HistoryEntry {
  id: number;
  type: Tone;
  message: string;
  code: string;
  at: string;
}

export interface PendingReturn extends ApprovalDoc {
  tracking_number: string | null;
  sender: string;
}

const STEPS = [
  { number: 1, label: "Resi" },
  { number: 2, label: "Periksa" },
  { number: 3, label: "Terima" },
];

const STEP_OF: Record<Stage, number> = { resi: 1, collect: 1, review: 2, finishing: 3 };

let sequence = 0;
const nextId = () => {
  sequence += 1;
  return sequence;
};

const n = (v: number | "" | null | undefined) => Number(v || 0);
const goodOf = (item: StationItem) => Math.max(0, item.quantity - n(item.damagedInput) - n(item.missingInput));
const overChecked = (item: StationItem) => n(item.damagedInput) + n(item.missingInput) > item.quantity;

/** URL foto dari server bisa absolut; dipakai relatif terhadap host yang sedang dibuka. */
function localUrl(url: string | null): string | null {
  if (!url) return null;
  try {
    const parsed = new URL(url, "http://local");
    return `${parsed.pathname}${parsed.search}`;
  } catch {
    return url;
  }
}

function messageOf(error: unknown): string {
  if (error instanceof ApiError) return error.errors?.code?.[0] ?? error.message ?? "Permintaan gagal diproses.";
  return "Permintaan gagal diproses.";
}

export function ReturnStation({ reasons, pending }: { reasons: string[]; pending: PendingReturn[] }) {
  const { can } = useSession();
  const canFinish = can("returns.post");
  const input = useRef<HTMLInputElement>(null);
  const description = useRef<HTMLInputElement>(null);
  const photo = useRef<HTMLInputElement>(null);
  const continueTimer = useRef<ReturnType<typeof setTimeout> | null>(null);

  const [stage, setStage] = useState<Stage>("resi");
  const [code, setCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [feedback, setFeedback] = useState<{ type: Tone; message: string } | null>(null);
  const [doc, setDoc] = useState<StationDocument | null>(null);
  const [items, setItems] = useState<StationItem[]>([]);
  const [foreign, setForeign] = useState<ForeignEntry[]>([]);
  const [reason, setReason] = useState("");
  const [manualEntry, setManualEntry] = useState(false);
  const [pendingTracking, setPendingTracking] = useState("");
  const [candidates, setCandidates] = useState<NonNullable<StationPayload["candidates"]>>([]);
  const [foreignForm, setForeignForm] = useState({ open: false, description: "", quantity: 1 as number | "", photoName: "" });
  const [completed, setCompleted] = useState<Completed[]>([]);
  const [history, setHistory] = useState<HistoryEntry[]>([]);
  const [autoContinue, setAutoContinue] = useState(true);
  const [bulk, setBulk] = useState<number | "">(1);

  useEffect(() => {
    input.current?.focus();
    return () => {
      if (continueTimer.current) clearTimeout(continueTimer.current);
    };
  }, []);

  const focusInput = () => {
    // Saat memindai lewat kamera, fokus ke kolom teks memunculkan papan ketik.
    if (cameraState.open) return;
    requestAnimationFrame(() => input.current?.focus());
  };

  const report = (type: Tone, message: string, scanned: string, sound?: FeedbackKind) => {
    setFeedback({ type, message });
    if (scanned) {
      const entry = { id: nextId(), type, message, code: scanned, at: timestamp() };
      setHistory((list) => [entry, ...list].slice(0, 6));
    }
    announce(sound ?? (type === "success" ? "item" : "error"));
  };

  /** Pindah ke tahap periksa dengan isi dari server; hasil periksa yang sudah diketik dipertahankan. */
  const adopt = (payload: StationPayload, preserve = false) => {
    setItems((current) => {
      const previous = preserve ? new Map(current.map((item) => [item.id, item])) : new Map<number, StationItem>();
      return (payload.items ?? []).map((item) => {
        const old = previous.get(item.id);
        return {
          ...item,
          damagedInput: old ? old.damagedInput : (item.damaged ?? 0),
          missingInput: old ? old.missingInput : Math.max(0, item.quantity - (item.good ?? item.quantity) - (item.damaged ?? 0)),
        };
      });
    });
    setForeign(payload.foreign ?? []);
    setDoc(payload.return ?? null);
    setPendingTracking("");
    if (!preserve) setReason("");
    setStage("review");
  };

  const reset = () => {
    if (continueTimer.current) clearTimeout(continueTimer.current);
    setStage("resi");
    setDoc(null);
    setItems([]);
    setManualEntry(false);
    setCandidates([]);
    setForeign([]);
    setForeignForm((f) => ({ ...f, open: false }));
    setPendingTracking("");
    setReason("");
    setCode("");
    focusInput();
  };

  const startPackage = async (scanned: string) => {
    const payload = (await send("POST", "/admin/returns/marketplace", { code: scanned })) as StationPayload;

    // Resi tidak ada di pesanan toko: isinya diinput sendiri, mulai dari barang pertama.
    if (!payload.found) {
      setManualEntry(true);
      setPendingTracking(payload.tracking_number ?? scanned);
      setStage("collect");
      report("error", payload.message ?? "Resi tidak ada di pesanan toko.", scanned, "rejected");
      return;
    }

    setManualEntry(false);
    adopt(payload);

    if (payload.warning) {
      report("warning", payload.warning, scanned, "resi");
      return;
    }
    report("success", `Paket dibuka · ${payload.items?.length ?? 0} baris`, scanned, "resi");
  };

  const scanItem = async (scanned: string) => {
    if (!manualEntry) {
      report("error", "Isi paket sudah ditentukan resi. Kosongkan kolom lalu tekan Enter untuk menerima.", scanned);
      return;
    }

    const quantity = Math.max(1, Number(bulk) || 1);
    const payload = (
      doc
        ? await send("POST", `/admin/returns/marketplace/${doc.id}/item`, { code: scanned, quantity })
        : await send("POST", "/admin/returns/marketplace/manual", { tracking_number: pendingTracking, code: scanned, quantity })
    ) as StationPayload;

    // Kata yang diketik cocok dengan beberapa nama barang: operator memilih salah satu.
    if (payload.candidates) {
      setCandidates(payload.candidates);
      report("warning", payload.message ?? "Pilih barang yang dimaksud.", scanned);
      return;
    }

    setBulk(1);
    setCandidates([]);
    adopt(payload, true);
    const info = payload.scanned;
    report("success", info ? `${info.sku} · ${info.quantity} ${info.unit}` : "Barang ditambahkan.", scanned, "item");
  };

  const finish = async () => {
    if (!items.length && !foreign.length) {
      setFeedback({ type: "error", message: "Belum ada barang pada paket ini." });
      announce("error");
      return;
    }
    if (items.some(overChecked)) {
      setFeedback({ type: "error", message: "Rusak + hilang melebihi jumlah pada resi. Perbaiki dulu." });
      announce("error");
      return;
    }
    if (!canFinish) {
      setFeedback({ type: "success", message: "Isi paket sudah dicatat. Minta petugas berwenang untuk menerimanya." });
      return;
    }
    if (!doc) return;

    setStage("finishing");
    setBusy(true);
    try {
      const payload = (await send("POST", `/admin/returns/marketplace/${doc.id}/finish`, {
        reason: reason || null,
        items: Object.fromEntries(items.map((item) => [item.id, { good: goodOf(item), damaged: n(item.damagedInput), expected: Number(item.quantity || 0) }])),
      })) as unknown as Omit<Completed, "id" | "at"> & { message: string };

      const entry: Completed = {
        id: nextId(),
        code: payload.code,
        tracking_number: payload.tracking_number,
        good: Number(payload.good ?? 0),
        damaged: Number(payload.damaged ?? 0),
        missing: Number(payload.missing ?? 0),
        foreign: Number(payload.foreign ?? 0),
        at: timestamp(),
      };
      setCompleted((list) => [entry, ...list]);
      setFeedback({ type: "success", message: payload.message });
      announce("complete");
      if (autoContinue) continueTimer.current = setTimeout(reset, 1400);
      else setStage("finishing");
    } catch (error) {
      setStage("review");
      report("error", messageOf(error), "");
    } finally {
      setBusy(false);
      focusInput();
    }
  };

  const submit = async (raw = code) => {
    unlockAudio();
    if (busy || stage === "finishing") return;
    const value = raw.trim();
    if (!value) {
      if (stage === "review") await finish();
      return;
    }
    setBusy(true);
    setFeedback(null);
    try {
      if (stage === "resi") await startPackage(value);
      else await scanItem(value);
    } catch (error) {
      report("error", messageOf(error), value);
    } finally {
      setBusy(false);
      setCode("");
      focusInput();
    }
  };

  const mutateDocument = async (path: string, method: "POST" | "DELETE", body?: unknown, afterwards?: (payload: StationPayload) => void) => {
    if (busy) return;
    setBusy(true);
    try {
      const payload = (await send(method, path, body)) as StationPayload;
      adopt(payload, true);
      afterwards?.(payload);
    } catch (error) {
      report("error", messageOf(error), "");
    } finally {
      setBusy(false);
      focusInput();
    }
  };

  const removeItem = (item: StationItem) => {
    if (!doc) return;
    void mutateDocument(`/admin/returns/marketplace/${doc.id}/item/${item.id}`, "DELETE", undefined, (payload) => {
      if (!(payload.items ?? []).length && !(payload.foreign ?? []).length) {
        report("success", "Baris terakhir dihapus. Scan barang lagi untuk melanjutkan.", "");
      }
    });
  };

  const removeForeign = (entry: ForeignEntry) => {
    if (!doc) return;
    void mutateDocument(`/admin/returns/marketplace/${doc.id}/foreign/${entry.id}`, "DELETE");
  };

  const openForeign = () => {
    setForeignForm({ open: true, description: "", quantity: 1, photoName: "" });
    if (photo.current) photo.current.value = "";
    requestAnimationFrame(() => description.current?.focus());
  };

  const closeForeign = () => {
    setForeignForm((f) => ({ ...f, open: false }));
    focusInput();
  };

  const saveForeign = () => {
    const text = foreignForm.description.trim();
    if (!text) {
      report("error", 'Tulis keterangan barangnya, mis. "kaos hitam merek lain".', "");
      return;
    }
    const body = new FormData();
    body.append("description", text);
    body.append("quantity", String(Math.max(1, Number(foreignForm.quantity) || 1)));
    if (doc) body.append("return_id", String(doc.id));
    else if (pendingTracking) body.append("tracking_number", pendingTracking);
    const file = photo.current?.files?.[0];
    if (file) body.append("photo", file);
    void mutateDocument("/admin/returns/marketplace/foreign", "POST", body, () => {
      setForeignForm((f) => ({ ...f, open: false }));
      report("warning", `Bukan milik kita · ${text} · tidak masuk stok`, text);
    });
  };

  const updateItem = (id: number, changes: Partial<StationItem>) => setItems((list) => list.map((item) => (item.id === id ? { ...item, ...changes } : item)));

  /* ----------------------------------------------------------- turunan */

  const step = STEP_OF[stage];
  const hasProblem = items.some(overChecked);
  const canReceive = items.length > 0 && !hasProblem;
  const canRecordForeign = stage === "collect" || stage === "review";
  const totalUnits = items.reduce((t, i) => t + Number(i.quantity || 0), 0);
  const goodUnits = items.reduce((t, i) => t + goodOf(i), 0);
  const damagedUnits = items.reduce((t, i) => t + n(i.damagedInput), 0);
  const missingUnits = items.reduce((t, i) => t + n(i.missingInput), 0);
  const foreignUnits = foreign.reduce((t, f) => t + Number(f.quantity || 0), 0);
  const session = {
    packages: completed.length,
    good: completed.reduce((t, e) => t + e.good, 0),
    damaged: completed.reduce((t, e) => t + e.damaged, 0),
    missing: completed.reduce((t, e) => t + e.missing, 0),
  };

  const title = {
    resi: "Scan resi paket retur",
    collect: "Scan barang di dalam paket",
    review: manualEntry ? "Scan & periksa barang" : "Periksa kondisi barang",
    finishing: "Retur diterima",
  }[stage];
  const hint = {
    resi: "Arahkan scanner ke label resi pada paket yang dikembalikan.",
    collect: "Resi tidak ada di pesanan toko. Scan barang pertama, dokumennya langsung dibuat.",
    review: manualEntry ? "Scan barang berikutnya, atau tekan Enter pada kolom kosong untuk menerima." : "Isi jumlah rusak dan hilang bila ada. Sisanya dihitung layak jual.",
    finishing: autoContinue ? "Bersiap untuk resi berikutnya…" : "Tekan Lanjut untuk paket berikutnya.",
  }[stage];
  const placeholder = {
    resi: "Scan atau ketik nomor resi retur…",
    collect: "Scan barcode, ketik SKU, atau ketik nama barang…",
    review: manualEntry ? "Scan barang lain / ketik nama, atau Enter untuk menerima…" : "Tekan Enter untuk menerima paket ini…",
    finishing: "",
  }[stage];
  const actionLabel = { resi: "Cari", collect: "Tambah", review: manualEntry ? "Tambah" : "Terima", finishing: "" }[stage];

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <ol className="flex items-center gap-1.5" aria-label="Langkah">
          {STEPS.map((s, index) => (
            <li key={s.number} className="flex items-center gap-1.5">
              {index > 0 ? <span aria-hidden="true" className="h-px w-4 shrink-0 bg-stone-200" /> : null}
              <span
                className={cn(
                  "inline-flex size-5 items-center justify-center rounded-full text-[11px] font-medium",
                  step > s.number ? "bg-emerald-600 text-white" : step === s.number ? "bg-ink text-white" : "bg-stone-100 text-stone-500",
                )}
                aria-current={step === s.number ? "step" : undefined}
              >
                {step > s.number ? <Icons.check className="size-3" aria-hidden="true" /> : s.number}
              </span>
              <span className={cn("text-sm", step === s.number ? "font-medium text-ink" : "text-stone-500")}>{s.label}</span>
            </li>
          ))}
        </ol>
        <dl className="flex items-center gap-4 text-right" aria-label="Hasil sesi ini">
          {[
            { value: session.packages, label: "paket", tone: "text-ink" },
            { value: session.good, label: "layak", tone: "text-emerald-700" },
            { value: session.damaged, label: "rusak", tone: "text-red-600" },
            { value: session.missing, label: "hilang", tone: "text-orange-600" },
          ].map((s) => (
            <div key={s.label} className="flex flex-col-reverse">
              <dt className="text-[11px] text-stone-500">{s.label}</dt>
              <dd className={cn("text-base font-semibold leading-tight tabular", s.tone)}>{formatNumber(s.value)}</dd>
            </div>
          ))}
        </dl>
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
        <div className="lg:col-span-5">
          <div className="space-y-4 lg:sticky lg:top-24">
            <Card className={cn("overflow-hidden", stage === "finishing" && "border-emerald-500 ring-1 ring-emerald-500")}>
              <div className="px-4 pt-4 sm:px-5">
                <p className="flex h-5 items-center gap-2 text-xs text-stone-500">
                  <span>{manualEntry ? "Input manual" : `Langkah ${step} dari 3`}</span>
                  {doc ? <span className="truncate font-mono text-stone-400">{doc.code}</span> : null}
                </p>
                <h2 className="mt-1 text-lg font-semibold text-ink sm:text-xl" aria-live="polite">
                  {title}
                </h2>
                <p className="mt-0.5 min-h-8 text-xs leading-4 text-stone-500">{hint}</p>
              </div>

              <div className="flex items-stretch gap-2 px-4 pt-3 sm:px-5">
                <CameraScanButton
                  title={stage === "resi" ? "Scan label resi retur" : manualEntry ? "Scan barang di dalam paket" : "Periksa isi paket"}
                  hint={stage === "resi" ? "Arahkan ke label resi pada paket yang dikembalikan." : `${items.length} baris · ${totalUnits} unit tercatat pada paket ini.`}
                  onDetected={(detected) => void submit(detected)}
                  disabled={busy || stage === "finishing"}
                  className="h-12"
                />
                {manualEntry && stage !== "resi" ? (
                  <label className="flex shrink-0 items-center gap-1 self-stretch rounded-lg bg-stone-100 px-2" title="Jumlah yang ditambahkan sekali scan">
                    <span className="text-sm text-stone-500" aria-hidden="true">
                      ×
                    </span>
                    <span className="sr-only">Jumlah sekali scan</span>
                    <input
                      type="number"
                      min={1}
                      max={9999}
                      inputMode="numeric"
                      value={bulk}
                      onChange={(e) => setBulk(e.target.value === "" ? "" : Number(e.target.value))}
                      className="w-10 border-0 bg-transparent p-0 text-center text-base font-semibold text-ink outline-none"
                    />
                  </label>
                ) : null}
                <form
                  className="min-w-0 flex-1"
                  onSubmit={(e) => {
                    e.preventDefault();
                    void submit();
                  }}
                >
                  <div className="relative">
                    <Icons.search className="pointer-events-none absolute left-3 top-1/2 size-[18px] -translate-y-1/2 text-stone-500" aria-hidden="true" />
                    <input
                      ref={input}
                      value={code}
                      onChange={(e) => setCode(e.target.value)}
                      type="text"
                      autoComplete="off"
                      autoCapitalize="off"
                      spellCheck={false}
                      disabled={busy || stage === "finishing"}
                      placeholder={placeholder}
                      aria-label={title}
                      className="block h-12 w-full rounded-lg border border-line bg-white pl-10 pr-24 font-mono text-base text-ink outline-none placeholder:font-sans placeholder:text-sm focus:border-ink focus:ring-2 focus:ring-ink/10 disabled:opacity-50"
                    />
                    <div className="absolute inset-y-0 right-0 flex items-center pr-1.5">
                      <Button type="submit" className="h-9 px-3.5" disabled={busy || stage === "finishing"} loading={busy}>
                        {actionLabel || "…"}
                      </Button>
                    </div>
                  </div>
                </form>
              </div>

              <div className="px-4 pb-4 pt-3 sm:px-5">
                <div
                  role={feedback?.type === "error" ? "alert" : "status"}
                  className={cn(
                    "flex min-h-[3.25rem] w-full items-center gap-2.5 rounded-lg px-3 py-2",
                    feedback ? (feedback.type === "success" ? "bg-emerald-100" : feedback.type === "warning" ? "bg-amber-100" : "bg-red-100") : "bg-stone-50",
                  )}
                >
                  {feedback?.type === "success" ? <Icons.circleCheck className="size-4 shrink-0 text-emerald-700" aria-hidden="true" /> : null}
                  {feedback?.type === "error" ? <Icons.circleX className="size-4 shrink-0 text-red-600" aria-hidden="true" /> : null}
                  {feedback?.type === "warning" ? <Icons.warning className="size-4 shrink-0 text-amber-700" aria-hidden="true" /> : null}
                  <p
                    className={cn(
                      "text-sm leading-5",
                      feedback ? (feedback.type === "success" ? "text-emerald-800" : feedback.type === "warning" ? "text-amber-800" : "text-red-700") : "text-stone-400",
                    )}
                  >
                    {feedback ? feedback.message : "Hasil scan muncul di sini."}
                  </p>
                </div>
              </div>
            </Card>

            <Card className="flex min-h-16 items-center gap-3 px-4 py-3">
              {doc || pendingTracking ? (
                <>
                  <div className="flex min-w-0 flex-1 items-center gap-3">
                    <span className="inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-blue-100 text-blue-700">
                      <Icons.returnArrow className="size-4" aria-hidden="true" />
                    </span>
                    <div className="min-w-0">
                      <p className="truncate font-mono text-xs font-semibold text-ink">{doc ? doc.tracking_number || "Tanpa resi" : pendingTracking}</p>
                      <p className="truncate text-[11px] text-stone-400">
                        {doc ? [doc.marketplace, doc.sender, doc.order_number].filter(Boolean).join(" · ") : "Belum ada di pesanan toko"}
                      </p>
                    </div>
                  </div>
                  <Button variant="ghost" size="icon-sm" onClick={reset} aria-label="Batalkan paket ini" title="Batalkan paket ini">
                    <Icons.close />
                  </Button>
                </>
              ) : (
                <p className="flex items-center gap-2 text-xs text-stone-400">
                  <Icons.info className="size-4 shrink-0 text-stone-300" aria-hidden="true" />
                  Paket yang sedang dikerjakan tampil di sini.
                </p>
              )}
            </Card>

            <label className="flex cursor-pointer items-center gap-2 px-1 text-sm text-stone-600">
              <input type="checkbox" checked={autoContinue} onChange={(e) => setAutoContinue(e.target.checked)} className="size-4 rounded border-stone-300" />
              Lanjut otomatis ke resi berikutnya
            </label>
          </div>
        </div>

        <div className="lg:col-span-7">
          <Card className="flex max-h-[75vh] flex-col overflow-hidden lg:h-[34rem] lg:max-h-none">
            <div className="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3 sm:px-5">
              <div className="min-w-0">
                <p className="text-base font-semibold text-ink">Isi Paket</p>
                <p className="truncate text-xs text-stone-500">
                  {doc
                    ? `${items.length} baris · ${formatNumber(totalUnits)} unit${manualEntry ? " discan" : " pada resi"}`
                    : stage === "collect"
                      ? "Menunggu barang pertama discan"
                      : "Menunggu resi discan"}
                </p>
              </div>
              <div className="flex shrink-0 items-center gap-2">
                {canRecordForeign ? (
                  <Button variant="secondary" size="sm" onClick={openForeign} disabled={busy} className="text-amber-800" title="Catat barang di paket ini yang bukan barang kita. Tidak masuk stok.">
                    <Icons.warning />
                    <span className="hidden sm:inline">Bukan barang kita</span>
                    <span className="sm:hidden">Barang asing</span>
                  </Button>
                ) : null}
                {doc && items.length ? (
                  <Button variant="secondary" size="sm" className="text-emerald-800" onClick={() => setItems((list) => list.map((i) => ({ ...i, damagedInput: 0, missingInput: 0 })))}>
                    <Icons.check /> Semua utuh
                  </Button>
                ) : null}
              </div>
            </div>

            {foreignForm.open ? (
              <form
                className="shrink-0 space-y-2.5 border-b border-amber-200 bg-amber-50 px-4 py-3 sm:px-5"
                onSubmit={(e) => {
                  e.preventDefault();
                  saveForeign();
                }}
              >
                <div className="flex items-center justify-between gap-2">
                  <p className="text-xs font-semibold text-amber-900">Barang bukan milik kita</p>
                  <button type="button" onClick={closeForeign} className="text-xs text-stone-500 underline-offset-4 hover:underline">
                    Batal
                  </button>
                </div>
                <div className="flex gap-2">
                  <input
                    ref={description}
                    value={foreignForm.description}
                    onChange={(e) => setForeignForm((f) => ({ ...f, description: e.target.value }))}
                    type="text"
                    maxLength={255}
                    aria-label="Keterangan barang"
                    placeholder="Keterangan, mis. kaos hitam merek lain"
                    className="h-10 min-w-0 flex-1 rounded-lg border border-line bg-white px-3 text-sm outline-none focus:border-ink focus:ring-2 focus:ring-ink/10"
                  />
                  <input
                    value={foreignForm.quantity}
                    onChange={(e) => setForeignForm((f) => ({ ...f, quantity: e.target.value === "" ? "" : Number(e.target.value) }))}
                    type="number"
                    min={1}
                    max={9999}
                    inputMode="numeric"
                    aria-label="Jumlah"
                    title="Jumlah"
                    className="h-10 w-20 rounded-lg border border-line bg-white px-2 text-center text-sm outline-none focus:border-ink focus:ring-2 focus:ring-ink/10"
                  />
                </div>
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <label className="inline-flex h-9 cursor-pointer items-center gap-1.5 rounded-lg border border-line bg-white px-3 text-sm text-stone-700 focus-within:ring-2 focus-within:ring-ink/20 hover:bg-stone-50">
                    <Icons.camera className="size-3.5" aria-hidden="true" />
                    <span className="max-w-[12rem] truncate">{foreignForm.photoName || "Ambil / pilih foto"}</span>
                    <input
                      ref={photo}
                      type="file"
                      accept="image/*"
                      capture="environment"
                      className="sr-only"
                      onChange={(e) => {
                        const name = e.target.files?.[0]?.name ?? "";
                        setForeignForm((f) => ({ ...f, photoName: name }));
                      }}
                    />
                  </label>
                  <Button type="submit" size="sm" disabled={busy} loading={busy}>
                    Simpan
                  </Button>
                </div>
                <p className="text-[11px] text-amber-800">Dicatat sebagai bukti klaim ke marketplace. Tidak menambah stok dan tidak dihitung hilang.</p>
              </form>
            ) : null}

            {candidates.length ? (
              <div className="shrink-0 border-b border-line bg-amber-50 px-4 py-3 sm:px-5">
                <div className="flex items-center justify-between gap-2">
                  <p className="text-xs font-medium text-stone-700">Pilih barang yang dimaksud</p>
                  <button
                    type="button"
                    onClick={() => {
                      setCandidates([]);
                      focusInput();
                    }}
                    className="text-xs text-stone-500 underline-offset-4 hover:underline"
                  >
                    Tutup
                  </button>
                </div>
                <ul className="mt-2 grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                  {candidates.map((candidate) => (
                    <li key={candidate.sku}>
                      <button
                        type="button"
                        disabled={busy}
                        onClick={() => {
                          setCandidates([]);
                          void submit(candidate.sku);
                        }}
                        className="flex w-full min-w-0 flex-col items-start rounded-lg bg-white px-3 py-2 text-left ring-1 ring-stone-100 transition hover:ring-blue-400 disabled:opacity-50"
                      >
                        <span className="w-full truncate text-sm font-medium text-ink">{candidate.name}</span>
                        <span className="font-mono text-[11px] text-stone-500">SKU {candidate.sku}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              </div>
            ) : null}

            <div className="min-h-0 flex-1 overflow-y-auto">
              {!doc ? (
                <div className="flex h-full flex-col items-center justify-center px-6 py-16 text-center">
                  <span className={cn("inline-flex size-12 items-center justify-center rounded-xl", stage === "collect" ? "bg-blue-100 text-blue-700" : "text-stone-300")}>
                    {stage === "collect" ? <Icons.package className="size-5" aria-hidden="true" /> : <Icons.returnArrow className="size-5" aria-hidden="true" />}
                  </span>
                  <p className="mt-3 text-sm font-medium text-ink">{stage === "collect" ? "Scan barang pertama" : "Belum ada paket aktif"}</p>
                  <p className="mt-1 max-w-xs text-xs leading-relaxed text-stone-500">
                    {stage === "collect"
                      ? "Dokumen retur langsung dibuat begitu barang pertama discan. Barcode, SKU, maupun nama barang sama-sama diterima."
                      : "Scan resi retur pada panel di samping. Bila resinya tidak ada di pesanan toko, barangnya bisa discan sendiri."}
                  </p>
                </div>
              ) : (
                <ul className="divide-y divide-stone-100">
                  {items.map((item) => {
                    const good = goodOf(item);
                    const quantity = Number(item.quantity || 0) || 1;
                    const problem = overChecked(item);
                    return (
                      <li key={item.id} className={cn("px-4 py-3 sm:px-5", problem && "bg-red-50")}>
                        <div className="flex items-start justify-between gap-3">
                          <div className="min-w-0 flex-1">
                            <span className="inline-flex max-w-full items-center gap-1 rounded-md bg-stone-100 px-1.5 py-px font-mono text-[11px] leading-4 text-stone-700">
                              <span className="opacity-60">SKU</span>
                              <span className="truncate">{item.sku}</span>
                            </span>
                            <p className="mt-0.5 truncate text-sm font-medium text-ink">{item.name}</p>
                          </div>
                          <div className="flex shrink-0 items-center gap-1">
                            {!manualEntry ? (
                              <span className="rounded-full bg-stone-100 px-2 py-0.5 text-xs text-stone-700">
                                {item.quantity} {item.unit} di resi
                              </span>
                            ) : (
                              <>
                                <label className="flex items-center gap-1.5 rounded-lg bg-stone-100 px-2 py-1" title="Jumlah yang seharusnya dikembalikan pembeli">
                                  <span className="text-[11px] text-stone-400">seharusnya</span>
                                  <input
                                    type="number"
                                    min={1}
                                    max={999}
                                    value={item.quantity}
                                    aria-label={`Jumlah seharusnya ${item.sku}`}
                                    onChange={(e) => updateItem(item.id, { quantity: e.target.value === "" ? 0 : Number(e.target.value) })}
                                    className="w-10 border-0 bg-transparent p-0 text-center text-sm font-semibold text-ink outline-none"
                                  />
                                  <span className="text-[11px] text-stone-400">{item.unit}</span>
                                </label>
                                <Button variant="ghost" size="icon-sm" disabled={busy} onClick={() => removeItem(item)} aria-label={`Hapus baris ${item.sku}`} className="hover:text-red-600">
                                  <Icons.trash />
                                </Button>
                              </>
                            )}
                          </div>
                        </div>

                        <div className="mt-2 flex h-1.5 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
                          <div className="bg-emerald-500 transition-all" style={{ width: `${(good / quantity) * 100}%` }} />
                          <div className="bg-red-500 transition-all" style={{ width: `${Math.min(100, (n(item.damagedInput) / quantity) * 100)}%` }} />
                          <div className="bg-orange-500 transition-all" style={{ width: `${Math.min(100, (n(item.missingInput) / quantity) * 100)}%` }} />
                        </div>

                        <div className="mt-2.5 flex flex-wrap items-end gap-2">
                          <div className="flex min-w-0 flex-1 items-center gap-2">
                            <div className="w-16 shrink-0 rounded-lg bg-emerald-100 px-2 py-1 text-center">
                              <p className="text-sm font-semibold leading-tight text-emerald-700 tabular">{good}</p>
                              <p className="text-[11px] text-emerald-800">layak</p>
                            </div>
                            <label className="w-16 shrink-0">
                              <span className="block text-center text-[11px] text-stone-500">rusak</span>
                              <input
                                type="number"
                                min={0}
                                max={item.quantity}
                                inputMode="numeric"
                                value={item.damagedInput}
                                onChange={(e) => updateItem(item.id, { damagedInput: e.target.value === "" ? "" : Number(e.target.value) })}
                                className="mt-0.5 h-9 w-full rounded-lg border border-line bg-white px-1 text-center font-semibold text-red-600 outline-none focus:border-ink focus:ring-2 focus:ring-ink/10"
                              />
                            </label>
                            <label className="w-16 shrink-0">
                              <span className="block text-center text-[11px] text-stone-500">hilang</span>
                              <input
                                type="number"
                                min={0}
                                max={item.quantity}
                                inputMode="numeric"
                                value={item.missingInput}
                                onChange={(e) => updateItem(item.id, { missingInput: e.target.value === "" ? "" : Number(e.target.value) })}
                                className="mt-0.5 h-9 w-full rounded-lg border border-line bg-white px-1 text-center font-semibold text-orange-600 outline-none focus:border-ink focus:ring-2 focus:ring-ink/10"
                              />
                            </label>
                          </div>
                          <div className="flex shrink-0 items-center gap-1" role="group" aria-label={`Kondisi cepat ${item.sku}`}>
                            {[
                              { label: "Utuh", title: "Semuanya utuh", active: good === item.quantity, tone: "bg-emerald-600 text-white", changes: { damagedInput: 0, missingInput: 0 } },
                              { label: "Rusak", title: "Semuanya rusak", active: n(item.damagedInput) === item.quantity, tone: "bg-red-500 text-white", changes: { damagedInput: item.quantity, missingInput: 0 } },
                              { label: "Hilang", title: "Semuanya hilang", active: n(item.missingInput) === item.quantity, tone: "bg-orange-500 text-white", changes: { damagedInput: 0, missingInput: item.quantity } },
                            ].map((quick) => (
                              <button
                                key={quick.label}
                                type="button"
                                title={quick.title}
                                aria-pressed={quick.active}
                                onClick={() => updateItem(item.id, quick.changes)}
                                className={cn("h-8 rounded-md px-2.5 text-xs font-medium transition", quick.active ? quick.tone : "bg-stone-100 text-stone-700 hover:bg-stone-200")}
                              >
                                {quick.label}
                              </button>
                            ))}
                          </div>
                        </div>

                        {problem ? (
                          <p className="mt-2 flex items-center gap-1.5 text-[11px] font-medium text-red-600" role="alert">
                            <Icons.warning className="size-3.5 shrink-0" aria-hidden="true" />
                            Rusak + hilang melebihi jumlah pada resi.
                          </p>
                        ) : null}
                      </li>
                    );
                  })}
                </ul>
              )}

              {doc && foreign.length ? (
                <div className="border-t border-amber-200 bg-amber-50/60">
                  <p className="px-4 pt-3 text-xs font-semibold text-amber-900 sm:px-5">Bukan milik kita · {formatNumber(foreignUnits)} unit · tidak masuk stok</p>
                  <ul className="divide-y divide-amber-100">
                    {foreign.map((entry) => {
                      const url = localUrl(entry.photo_url);
                      return (
                        <li key={entry.id} className="flex items-center gap-3 px-4 py-2.5 sm:px-5">
                          {url ? (
                            <a href={url} target="_blank" rel="noopener" className="shrink-0">
                              <img src={url} alt={`Foto ${entry.description}`} className="size-10 rounded-lg object-cover ring-1 ring-amber-200" />
                            </a>
                          ) : (
                            <span className="inline-flex size-10 shrink-0 items-center justify-center rounded-lg bg-white text-amber-600 ring-1 ring-amber-200">
                              <Icons.camera className="size-4" aria-hidden="true" />
                            </span>
                          )}
                          <p className="min-w-0 flex-1 truncate text-sm text-ink">{entry.description}</p>
                          <span className="shrink-0 text-sm font-semibold text-ink tabular">{entry.quantity} unit</span>
                          <Button variant="ghost" size="icon-sm" disabled={busy} onClick={() => removeForeign(entry)} aria-label={`Hapus ${entry.description}`} className="hover:text-red-600">
                            <Icons.trash />
                          </Button>
                        </li>
                      );
                    })}
                  </ul>
                </div>
              ) : null}
            </div>

            <div className="shrink-0 border-t border-line bg-white px-4 py-3">
              {doc ? (
                <div className="mb-2 flex flex-wrap items-center justify-between gap-2 text-xs">
                  <div className="flex flex-wrap items-center gap-3">
                    <span className="font-medium text-emerald-700">{formatNumber(goodUnits)} layak jual</span>
                    {damagedUnits > 0 ? <span className="font-medium text-red-600">{formatNumber(damagedUnits)} rusak</span> : null}
                    {missingUnits > 0 ? <span className="font-medium text-orange-600">{formatNumber(missingUnits)} hilang</span> : null}
                    {foreignUnits > 0 ? <span className="font-medium text-amber-700">{formatNumber(foreignUnits)} bukan milik kita</span> : null}
                  </div>
                  <select
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                    aria-label="Alasan retur"
                    className="h-8 rounded-lg border border-line bg-white py-0 pl-2 pr-7 text-xs text-stone-700"
                  >
                    <option value="">Alasan retur (opsional)</option>
                    {reasons.map((r) => (
                      <option key={r} value={r}>
                        {r}
                      </option>
                    ))}
                  </select>
                </div>
              ) : null}
              <Button
                size="lg"
                className={cn("w-full", stage === "finishing" && "bg-emerald-600 hover:bg-emerald-700")}
                disabled={busy || (stage !== "finishing" && !canReceive)}
                onClick={() => (stage === "finishing" ? reset() : void finish())}
              >
                {stage === "finishing" ? <Icons.chevronRight /> : <Icons.check />}
                {stage === "finishing" ? "Lanjut ke Resi Berikutnya" : "Terima Retur"}
                {stage !== "finishing" && canReceive ? <span className="text-white/50">· Enter</span> : null}
              </Button>
            </div>
          </Card>
        </div>
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Card className="flex h-56 flex-col overflow-hidden">
          <p className="shrink-0 border-b border-line px-4 py-2.5 text-sm font-semibold text-ink">Diterima Sesi Ini</p>
          <div className="min-h-0 flex-1 overflow-y-auto">
            {!completed.length ? (
              <p className="px-5 py-10 text-center text-xs text-stone-400">Belum ada paket yang diterima.</p>
            ) : (
              <ul className="divide-y divide-stone-100">
                {completed.map((entry) => (
                  <li key={entry.id} className="flex items-center gap-3 px-4 py-2.5">
                    <span className="inline-flex size-6 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                      <Icons.check className="size-3" aria-hidden="true" />
                    </span>
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-mono text-xs font-semibold text-ink">{entry.code}</p>
                      <p className="truncate font-mono text-[11px] text-stone-400">{entry.tracking_number}</p>
                    </div>
                    <div className="flex shrink-0 items-center gap-1.5 text-[11px] font-semibold tabular">
                      <span className="text-emerald-700" title="Layak jual">
                        {entry.good}
                      </span>
                      {entry.damaged > 0 ? (
                        <span className="text-red-600" title="Rusak">
                          /{entry.damaged}
                        </span>
                      ) : null}
                      {entry.missing > 0 ? (
                        <span className="text-orange-600" title="Hilang">
                          /{entry.missing}
                        </span>
                      ) : null}
                      {entry.foreign > 0 ? (
                        <span className="text-amber-700" title="Barang bukan milik kita">
                          +{entry.foreign} asing
                        </span>
                      ) : null}
                    </div>
                    <span className="shrink-0 font-mono text-[11px] text-stone-400">{entry.at}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </Card>

        <Card className="flex h-56 flex-col overflow-hidden">
          <p className="shrink-0 border-b border-line px-4 py-2.5 text-sm font-semibold text-ink">Scan Terakhir</p>
          <div className="min-h-0 flex-1 overflow-y-auto">
            {!history.length ? (
              <p className="px-5 py-10 text-center text-xs text-stone-400">Riwayat scan muncul di sini.</p>
            ) : (
              <ul className="divide-y divide-stone-100">
                {history.map((entry) => (
                  <li key={entry.id} className="flex items-center gap-3 px-4 py-2.5">
                    <span
                      className={cn(
                        "inline-flex size-6 shrink-0 items-center justify-center rounded-full",
                        entry.type === "success" ? "bg-emerald-100 text-emerald-700" : entry.type === "warning" ? "bg-amber-100 text-amber-700" : "bg-red-100 text-red-700",
                      )}
                    >
                      {entry.type === "success" ? (
                        <Icons.check className="size-3" aria-label="Berhasil" />
                      ) : entry.type === "warning" ? (
                        <Icons.warning className="size-3" aria-label="Perhatian" />
                      ) : (
                        <Icons.close className="size-3" aria-label="Gagal" />
                      )}
                    </span>
                    <div className="min-w-0 flex-1">
                      <p className="truncate text-xs text-stone-700">{entry.message}</p>
                      <p className="truncate font-mono text-[11px] text-stone-400">{entry.code}</p>
                    </div>
                    <span className="shrink-0 font-mono text-[11px] text-stone-400">{entry.at}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </Card>
      </div>

      {pending.length ? (
        <Card className="overflow-hidden">
          <p className="border-b border-line px-4 py-2.5 text-sm font-semibold text-ink">Belum Selesai</p>
          <ul className="divide-y divide-stone-100">
            {pending.map((draft) => (
              <li key={draft.id}>
                <Link href={`/returns/detail?id=${draft.id}`} className="flex items-center gap-3 px-4 py-2.5 transition hover:bg-stone-50">
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-mono text-xs font-semibold text-ink">{draft.tracking_number || "Tanpa resi"}</p>
                    <p className="truncate text-[11px] text-stone-400">
                      {draft.code} · {draft.sender}
                    </p>
                  </div>
                  <StatusBadge doc={draft} />
                  <Icons.chevronRight className="size-4 shrink-0 text-stone-300" aria-hidden="true" />
                </Link>
              </li>
            ))}
          </ul>
        </Card>
      ) : null}

      <p className="text-center text-xs text-stone-500">
        <Link href="/returns" className="text-stone-700 underline-offset-4 hover:underline">
          Daftar penerimaan retur
        </Link>
        {" · "}
        <Link href="/returns/create" className="text-stone-700 underline-offset-4 hover:underline">
          Buat dokumen retur manual
        </Link>
      </p>
    </div>
  );
}

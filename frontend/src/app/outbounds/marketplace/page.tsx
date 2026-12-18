"use client";

import Link from "next/link";
import { useCallback, useEffect, useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { Can } from "@/components/session";
import { Icons } from "@/components/icons";
import { CameraScanner } from "@/components/outbounds/camera-scanner";
import { cameraState, scanError, signal, timestamp, type ScanSound } from "@/components/outbounds/scan-feedback";
import { ScanHistory, type HistoryEntry } from "@/components/outbounds/scan-input";
import type { OutboundRow, ScanProgress } from "@/components/outbounds/types";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { useConfirm } from "@/components/ui/confirm";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { request } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

interface StationData {
  pending: OutboundRow[];
  handoverCount: number;
  /** Dibuka dari dokumen yang resinya sudah discan: langsung dilanjutkan. */
  resume?: string | null;
  /** Dibuka dari dokumen yang resinya belum discan: operator harus scan label ini. */
  expected?: string | null;
  /** Pengaturan Modul: false = setiap barang wajib discan satu per satu. */
  allowQuantity?: boolean;
}

interface PackageItem {
  id: number;
  sku: string;
  name: string;
  barcode: string | null;
  image_url: string | null;
  unit: string | null;
  stock: number | null;
  quantity: number;
}

interface PackagePayload {
  outbound: { id: number; code: string; tracking_number: string | null; marketplace: string | null; recipient: string | null; order_number: string | null };
  items: PackageItem[];
  bundles: Array<{ sku: string | null; name: string | null; quantity: number }>;
  progress: ScanProgress;
  /** Slot sortir bila resi ini ikut picking gelombang. */
  pick_batch?: { batch_id: number; code: string; slot: number; sorted: boolean } | null;
}

interface Completed {
  id: number;
  code: string;
  tracking_number: string | null;
  units: number;
  at: string;
}

type Stage = "resi" | "item" | "done";
type Entry = { code: string; quantity: number };

const STEPS: Array<[number, string]> = [
  [1, "Resi"],
  [2, "Barang"],
  [3, "Selesai"],
];

/** QC Kemas: pesanan marketplace dan Penjualan Manual. */
export default function MarketplaceStationPage() {
  const { get } = useQueryState();
  const opened = get("outbound");
  const { data, error, refetch } = useAdminPage<StationData>("/admin/outbounds/marketplace", opened ? { outbound: opened } : undefined);
  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;
  if (!data) return <PageSkeleton />;
  return <Station data={data} />;
}

function Station({ data }: { data: StationData }) {
  const queryClient = useQueryClient();
  const confirm = useConfirm();
  const [stage, setStage] = useState<Stage>("resi");
  const [code, setCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [feedback, setFeedback] = useState<{ type: "success" | "error"; message: string } | null>(null);
  const [pkg, setPkg] = useState<PackagePayload | null>(null);
  const [progress, setProgress] = useState<ScanProgress | null>(null);
  const [completed, setCompleted] = useState<Completed[]>([]);
  const [history, setHistory] = useState<HistoryEntry[]>([]);
  const [autoContinue, setAutoContinue] = useState(true);
  const [bulk, setBulk] = useState("1");
  const input = useRef<HTMLInputElement>(null);
  const queue = useRef<Entry[]>([]);
  const busyRef = useRef(false);
  const stageRef = useRef<Stage>("resi");
  const pkgRef = useRef<PackagePayload | null>(null);
  const autoRef = useRef(autoContinue);
  const timer = useRef<number | null>(null);

  useEffect(() => {
    autoRef.current = autoContinue;
  }, [autoContinue]);

  const changeStage = (next: Stage) => {
    stageRef.current = next;
    setStage(next);
  };

  const focusInput = useCallback(() => {
    if (cameraState.open) return;
    requestAnimationFrame(() => input.current?.focus());
  }, []);

  useEffect(() => {
    focusInput();
    return () => {
      if (timer.current) window.clearTimeout(timer.current);
    };
  }, [focusInput]);

  const report = useCallback((type: "success" | "error", message: string, scanned: string, sound: ScanSound) => {
    setFeedback({ type, message });
    setHistory((entries) => [{ id: Date.now() + Math.random(), type, message, code: scanned, at: timestamp() }, ...entries].slice(0, 6));
    signal(sound);
  }, []);

  const reset = useCallback(() => {
    if (timer.current) window.clearTimeout(timer.current);
    timer.current = null;
    changeStage("resi");
    queue.current = [];
    pkgRef.current = null;
    setPkg(null);
    setProgress(null);
    setCode("");
    focusInput();
  }, [focusInput]);

  const completePackage = useCallback(
    (finished: ScanProgress) => {
      const current = pkgRef.current;
      changeStage("done");
      if (current) {
        setCompleted((entries) => [
          { id: Date.now(), code: current.outbound.code, tracking_number: current.outbound.tracking_number ?? current.outbound.code, units: finished.total, at: timestamp() },
          ...entries,
        ]);
      }
      setFeedback({ type: "success", message: `Paket lengkap · ${finished.total} unit` });
      signal("complete");
      // Antrean serah terima dan daftar tertunda di halaman lain ikut segar.
      void queryClient.invalidateQueries({ queryKey: ["admin"] });
      if (autoRef.current) timer.current = window.setTimeout(reset, 1200);
    },
    [queryClient, reset],
  );

  const scanItem = useCallback(
    async (scanned: string, quantity: number) => {
      const current = pkgRef.current;
      if (!current) return;
      const result = await request<{ message: string; progress: ScanProgress }>("POST", `/admin/outbounds/${current.outbound.id}/scan/item`, { code: scanned, quantity });
      setBulk("1");
      setProgress(result.progress);
      report("success", result.message, scanned, "item");
      if (result.progress.ready) completePackage(result.progress);
    },
    [completePackage, report],
  );

  const startPackage = useCallback(
    async (scanned: string) => {
      const payload = await request<PackagePayload>("POST", "/admin/outbounds/marketplace", { code: scanned });
      pkgRef.current = payload;
      setPkg(payload);
      setProgress(payload.progress);
      changeStage("item");
      report("success", `Paket dibuka · ${payload.progress.total} unit`, scanned, "resi");
    },
    [report],
  );

  /** Satu scan: resi membuka paket, sisanya menambah unit barang. */
  const runOne = useCallback(
    async (entry: Entry) => {
      const wasResi = stageRef.current === "resi";
      try {
        if (wasResi) await startPackage(entry.code);
        else await scanItem(entry.code, entry.quantity);
      } catch (err) {
        // Resi ditolak berbunyi lain dari barang yang salah discan.
        report("error", scanError(err, "Permintaan gagal diproses."), entry.code, wasResi ? "rejected" : "error");
      }
    },
    [report, scanItem, startPackage],
  );

  /** Kirim scan lalu sisa antreannya satu per satu. */
  const process = useCallback(
    async (first: Entry | null, task?: () => Promise<void>) => {
      busyRef.current = true;
      setBusy(true);
      setFeedback(null);
      try {
        if (task) await task();
        let next: Entry | null | undefined = first;
        while (next) {
          await runOne(next);
          // Paket sudah lengkap: sisa antrean pasti ditolak server, jadi dibuang.
          if (stageRef.current === "done") queue.current = [];
          next = queue.current.shift();
        }
      } finally {
        busyRef.current = false;
        setBusy(false);
        focusInput();
      }
    },
    [focusInput, runOne],
  );

  const submit = (value?: string) => {
    const scanned = (value ?? code).trim();
    if (!scanned || stageRef.current === "done") return;
    // Pengali dibaca saat scan terjadi, bukan saat dikirim.
    const entry = { code: scanned, quantity: data.allowQuantity === false ? 1 : Math.max(1, Number(bulk) || 1) };
    setCode("");
    if (busyRef.current) {
      queue.current.push(entry);
      return;
    }
    void process(entry);
  };

  // Dibuka dari dokumen yang sudah discan sebagian: lanjutkan resinya.
  const resumed = useRef(false);
  useEffect(() => {
    if (resumed.current || !data.resume) return;
    resumed.current = true;
    void process({ code: data.resume, quantity: 1 });
  }, [data.resume, process]);

  const fillLine = (line: Line) => {
    const remaining = line.quantity - line.scanned;
    if (busyRef.current || remaining < 1) return;
    void process(queue.current.shift() ?? null, async () => {
      try {
        await scanItem(line.sku, remaining);
      } catch (err) {
        report("error", scanError(err, "Permintaan gagal diproses."), line.sku, "error");
      }
    });
  };

  /**
   * Unit yang ketahuan rusak saat dikemas: satu klik memindahkannya ke stok
   * karantina, lalu petugas mengambil unit pengganti dari rak.
   */
  const markDamaged = async (line: Line) => {
    const current = pkgRef.current;
    if (!current || busyRef.current) return;
    const ok = await confirm({
      title: `Pindahkan 1 ${line.unit ?? "unit"} ${line.name} ke karantina?`,
      description: "Stok layak jual berkurang 1 dan unitnya tercatat di Stok Karantina. Ambil unit pengganti dari rak untuk paket ini.",
      confirmLabel: "Ya, pindahkan",
    });
    if (!ok) {
      focusInput();
      return;
    }
    busyRef.current = true;
    setBusy(true);
    try {
      const result = await request<{ message: string; item: { id: number; stock: number }; progress: ScanProgress }>("POST", `/admin/outbounds/${current.outbound.id}/scan/damaged`, {
        outbound_item_id: line.id,
        quantity: 1,
      });
      const next = { ...current, items: current.items.map((item) => (item.id === result.item.id ? { ...item, stock: result.item.stock } : item)) };
      pkgRef.current = next;
      setPkg(next);
      setProgress(result.progress);
      report("success", result.message, line.sku, "item");
      void queryClient.invalidateQueries({ queryKey: ["admin"] });
    } catch (err) {
      report("error", scanError(err, "Gagal memindahkan ke karantina."), line.sku, "error");
    } finally {
      busyRef.current = false;
      setBusy(false);
      focusInput();
    }
  };

  const step = { resi: 1, item: 2, done: 3 }[stage];
  const remaining = progress ? progress.total - progress.scanned : 0;
  const lines: Line[] = (pkg?.items ?? []).map((item) => {
    const p = progress?.items.find((row) => row.id === item.id);
    return { ...item, scanned: p?.scanned ?? 0, completed: p?.completed ?? false, short: (item.stock ?? 0) < item.quantity };
  });
  const shortages = lines.filter((line) => line.short);
  const sessionUnits = completed.reduce((sum, entry) => sum + entry.units, 0);
  const title = { resi: "Scan resi pesanan", item: "Scan barcode barang", done: "Paket lengkap" }[stage];
  const hint = {
    resi: "Arahkan scanner ke label resi pada paket, atau nomor dokumen Penjualan Manual. Isi pesanan muncul otomatis.",
    item: `Sisa ${remaining} unit lagi. Paket ditutup sendiri saat unit terakhir discan.`,
    done: autoContinue ? "Masuk antrean serah terima. Bersiap untuk resi berikutnya…" : "Masuk antrean serah terima. Tekan Lanjut untuk paket berikutnya.",
  }[stage];

  return (
    <div className="space-y-4">
      <PageHeader
        title={
          <span className="inline-flex flex-wrap items-center gap-3">
            QC Kemas
            <ol className="hidden items-center gap-1.5 text-sm font-normal md:flex" aria-label="Langkah">
              {STEPS.map(([number, label], index) => (
                <li key={number} className="flex items-center gap-1.5">
                  {index > 0 ? <span aria-hidden="true" className="h-px w-4 bg-stone-200" /> : null}
                  <span
                    className={cn(
                      "inline-flex size-5 items-center justify-center rounded-full text-[11px] font-medium",
                      step > number ? "bg-emerald-600 text-white" : step === number ? "bg-stone-900 text-white" : "bg-stone-100 text-stone-500",
                    )}
                  >
                    {step > number ? <Icons.check className="size-3" aria-hidden="true" /> : number}
                  </span>
                  <span className={step === number ? "font-medium text-ink" : "text-stone-500"} aria-current={step === number ? "step" : undefined}>
                    {label}
                  </span>
                </li>
              ))}
            </ol>
          </span>
        }
        summary="Scan resi, lalu scan barang satu per satu. Paket yang lengkap masuk antrean serah terima."
        actions={
          <>
            <div className="flex items-center gap-4 pr-1 text-right" aria-live="polite">
              <div>
                <p className="text-base font-semibold leading-tight text-ink tabular">{completed.length}</p>
                <p className="text-[11px] text-stone-500">paket</p>
              </div>
              <div>
                <p className="text-base font-semibold leading-tight text-emerald-700 tabular">{formatNumber(sessionUnits)}</p>
                <p className="text-[11px] text-stone-500">unit discan</p>
              </div>
            </div>
            <Button asChild variant="secondary">
              <Link href="/outbounds/handover">
                <Icons.truck /> Serah Terima Paket
                <span className="rounded-full bg-white px-1.5 text-[11px] font-medium tabular text-stone-700 ring-1 ring-line">{formatNumber(data.handoverCount)}</span>
              </Link>
            </Button>
          </>
        }
      />

      {data.expected && stage === "resi" ? (
        <div role="status" className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">
          Melanjutkan <span className="font-mono font-semibold">{data.expected}</span>. Scan label resinya (atau nomor dokumennya) untuk membuka barang yang harus dikemas.
        </div>
      ) : null}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
        <div className="lg:col-span-5">
          <div className="space-y-3 lg:sticky lg:top-24">
            <section
              aria-label="Panel scan"
              className={cn("flex flex-col overflow-hidden rounded-xl border bg-white transition-colors lg:h-[20rem]", stage === "done" ? "border-emerald-500 ring-1 ring-emerald-500" : "border-line")}
            >
              <div className="px-4 pt-4 sm:px-5">
                <p className="flex h-5 items-center gap-2 text-xs text-stone-500">
                  <span>Langkah {step} dari 3</span>
                  {pkg ? <span className="truncate font-mono text-stone-400">{pkg.outbound.code}</span> : null}
                </p>
                <h2 className={cn("mt-1 line-clamp-1 text-lg font-semibold sm:text-xl", stage === "done" ? "text-emerald-700" : "text-ink")}>{title}</h2>
                <p className="mt-0.5 min-h-8 text-xs leading-4 text-stone-500">{hint}</p>
              </div>

              <div className="flex items-stretch gap-2 px-4 pt-3 sm:px-5">
                <CameraScanner
                  onCode={(scanned) => submit(scanned)}
                  onClose={focusInput}
                  step={stage === "resi" ? 1 : 2}
                  title={stage === "resi" ? "Scan label resi" : progress?.ready ? "Paket lengkap" : "Scan barcode barang"}
                  hint={
                    stage === "resi"
                      ? "Arahkan ke label resi pada paket."
                      : progress?.ready
                        ? "Masuk antrean serah terima. Arahkan ke resi berikutnya."
                        : `Sisa ${remaining} unit lagi pada paket ini.`
                  }
                  lines={stage === "resi" ? [] : lines.map((line) => ({ id: line.id, sku: line.sku, scanned: line.scanned, quantity: line.quantity, completed: line.completed }))}
                  feedback={feedback}
                />

                {stage === "item" && data.allowQuantity !== false ? (
                  <label
                    className="flex shrink-0 items-center gap-1 self-stretch rounded-lg bg-stone-100 px-2"
                    title="Jumlah yang ditambahkan sekali scan. Berguna untuk barang yang dikirim banyak sekaligus. Kembali ke 1 setelah scan."
                  >
                    <span className="text-sm text-stone-500" aria-hidden="true">
                      ×
                    </span>
                    <span className="sr-only">Pengali scan</span>
                    <input
                      type="number"
                      min={1}
                      max={9999}
                      inputMode="numeric"
                      value={bulk}
                      onChange={(event) => setBulk(event.target.value)}
                      className="w-10 border-0 bg-transparent p-0 text-center text-base font-semibold text-ink focus:outline-none"
                    />
                  </label>
                ) : null}

                <form
                  className="min-w-0 flex-1"
                  role="search"
                  aria-label="Kolom scan"
                  onSubmit={(event) => {
                    event.preventDefault();
                    submit();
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
                      enterKeyHint="go"
                      disabled={stage === "done"}
                      aria-label={stage === "resi" ? "Nomor resi" : "Barcode atau SKU barang"}
                      placeholder={{ resi: "Scan atau ketik nomor resi…", item: "Scan barcode atau ketik SKU barang…", done: "" }[stage]}
                      className="block h-12 w-full rounded-lg border border-line bg-white pl-10 pr-24 font-mono text-base text-ink placeholder:font-sans placeholder:text-sm placeholder:text-stone-400 focus:border-stone-400 focus:outline-none focus:ring-2 focus:ring-stone-900/10 disabled:opacity-50"
                    />
                    <div className="absolute inset-y-0 right-0 flex items-center pr-1.5">
                      <button
                        type="submit"
                        disabled={stage === "done" || !code.trim()}
                        className="inline-flex h-9 items-center rounded-md bg-stone-900 px-3.5 text-sm font-medium text-white hover:bg-stone-800 disabled:opacity-40"
                      >
                        {busy ? <Icons.spinner className="size-4 animate-spin" aria-label="Memproses" /> : stage === "resi" ? "Cari" : "Proses"}
                      </button>
                    </div>
                  </div>
                </form>
              </div>

              <div className="mt-3 flex flex-1 items-start px-4 pb-4 sm:px-5" aria-live="assertive" role="status">
                <div
                  className={cn(
                    "flex min-h-[3.25rem] w-full items-center gap-2.5 rounded-lg px-3 py-2 transition",
                    feedback ? (feedback.type === "success" ? "bg-emerald-50" : "bg-rose-50") : "bg-stone-50",
                  )}
                >
                  {feedback?.type === "success" ? <Icons.circleCheck className="size-4 shrink-0 text-emerald-700" aria-hidden="true" /> : null}
                  {feedback?.type === "error" ? <Icons.circleX className="size-4 shrink-0 text-rose-600" aria-hidden="true" /> : null}
                  <p className={cn("text-sm leading-5", feedback ? (feedback.type === "success" ? "text-emerald-800" : "text-rose-700") : "text-stone-400")}>
                    {feedback ? feedback.message : "Hasil scan muncul di sini."}
                  </p>
                </div>
              </div>
            </section>

            <div className="flex h-16 items-center gap-3 rounded-xl border border-line bg-white px-4">
              {pkg ? (
                <>
                  <span className="inline-flex size-8 shrink-0 items-center justify-center rounded-lg bg-blue-100 text-blue-700">
                    <Icons.truck className="size-4" aria-hidden="true" />
                  </span>
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-mono text-xs font-semibold text-ink">{pkg.outbound.tracking_number ?? pkg.outbound.code}</p>
                    <p className="truncate text-[11px] text-stone-400">
                      {[pkg.outbound.marketplace, pkg.outbound.recipient, pkg.outbound.order_number].filter(Boolean).join(" · ")}
                    </p>
                  </div>
                  {pkg.pick_batch ? (
                    <span
                      className={cn(
                        "shrink-0 rounded-lg px-2.5 py-1 text-center leading-tight",
                        pkg.pick_batch.sorted ? "bg-emerald-100 text-emerald-800" : "bg-amber-100 text-amber-800",
                      )}
                      title={`Picking gelombang ${pkg.pick_batch.code}${pkg.pick_batch.sorted ? "" : " · belum lengkap disortir"}`}
                    >
                      <span className="block text-[10px] font-medium uppercase">Slot</span>
                      <span className="block font-mono text-lg font-bold">{pkg.pick_batch.slot}</span>
                    </span>
                  ) : null}
                  <Button variant="ghost" size="icon-sm" onClick={reset} aria-label="Lepas paket ini" title="Lepas paket ini">
                    <Icons.close />
                  </Button>
                </>
              ) : (
                <p className="flex items-center gap-2 text-xs text-stone-400">
                  <Icons.info className="size-4 shrink-0 text-stone-300" aria-hidden="true" />
                  Paket yang sedang dikerjakan tampil di sini.
                </p>
              )}
            </div>

            <label className="flex cursor-pointer items-start gap-2 px-1 text-sm text-stone-600">
              <input type="checkbox" checked={autoContinue} onChange={(event) => setAutoContinue(event.target.checked)} className="mt-0.5 size-4 rounded border-stone-300" />
              <span>
                Lanjut otomatis ke resi berikutnya
                <span className="block text-xs text-stone-400">Setelah satu paket lengkap discan, kolom scan langsung siap untuk resi berikutnya tanpa perlu klik apa pun.</span>
              </span>
            </label>
          </div>
        </div>

        <div className="lg:col-span-7">
          <section aria-label="Barang yang harus discan" className="flex max-h-[70vh] flex-col overflow-hidden rounded-xl border border-line bg-white lg:h-[32rem] lg:max-h-none">
            <div className="flex shrink-0 items-center justify-between gap-3 border-b border-line px-4 py-3 sm:px-5">
              <div className="min-w-0">
                <h2 className="text-base font-semibold text-ink">Barang yang Harus Discan</h2>
                <p className="truncate text-xs text-stone-500">
                  {progress ? `${lines.length} SKU · ${progress.scanned}/${progress.total} unit discan` : "Menunggu resi discan"}
                </p>
              </div>
              {progress ? <Badge tone="neutral">{progress.percentage}%</Badge> : null}
            </div>

            {pkg?.bundles.length ? (
              <div className="shrink-0 border-b border-blue-200 bg-blue-50 px-5 py-2.5 text-blue-800">
                <p className="text-xs text-blue-700">Isi paket yang dirakit</p>
                <ul className="mt-1.5 space-y-1">
                  {pkg.bundles.map((bundle, index) => (
                    <li key={`${bundle.sku}-${index}`} className="flex items-center justify-between gap-3 text-xs">
                      <span className="min-w-0 truncate">
                        <span className="font-mono text-blue-700">{bundle.sku}</span> <span className="text-blue-400">·</span> {bundle.name}
                      </span>
                      <span className="shrink-0 font-semibold">×{bundle.quantity}</span>
                    </li>
                  ))}
                </ul>
                <p className="mt-1.5 text-[11px] leading-relaxed text-blue-700">Yang discan tetap barangnya satu per satu, paketnya sendiri tidak punya barcode.</p>
              </div>
            ) : null}

            {shortages.length ? (
              <div className="shrink-0 border-b border-rose-200 bg-rose-50 px-5 py-2.5" role="alert">
                <p className="flex items-start gap-2 text-[11px] leading-relaxed text-rose-800">
                  <Icons.circleX className="mt-px size-3.5 shrink-0 text-rose-500" aria-hidden="true" />
                  <span>
                    <span className="font-semibold">Stok tidak mencukupi:</span> <span className="font-mono">{shortages.map((line) => line.sku).join(", ")}</span>. Barang ini tidak bisa
                    discan sampai stoknya dicatat lewat Penerimaan Barang.
                  </span>
                </p>
              </div>
            ) : null}

            <div className="min-h-0 flex-1 overflow-y-auto">
              {!progress ? (
                <div className="flex h-full flex-col items-center justify-center px-6 py-16 text-center">
                  <Icons.package className="size-10 text-stone-300" strokeWidth={1.25} aria-hidden="true" />
                  <p className="mt-3 text-sm font-medium text-ink">Belum ada paket aktif</p>
                  <p className="mt-1 max-w-xs text-xs leading-relaxed text-stone-500">Scan resi pesanan Shopee/TikTok, atau nomor dokumen Penjualan Manual. Daftar barangnya muncul otomatis.</p>
                </div>
              ) : (
                <ul className="divide-y divide-line">
                  {lines.map((line) => (
                    <li key={line.id} className={cn("px-4 py-3 transition sm:px-5", line.completed ? "bg-emerald-50" : line.short && "bg-rose-50")}>
                      <div className="flex items-start gap-3">
                        <span
                          className={cn(
                            "mt-0.5 inline-flex size-6 shrink-0 items-center justify-center rounded-full transition",
                            line.completed ? "bg-emerald-600 text-white" : line.short ? "bg-rose-100 text-rose-600" : "bg-stone-100 text-stone-400",
                          )}
                        >
                          {line.completed ? <Icons.check className="size-3" aria-label="Selesai" /> : null}
                        </span>
                        {line.image_url ? (
                          <a href={line.image_url} target="_blank" rel="noopener noreferrer" className="block size-14 shrink-0 overflow-hidden rounded-lg bg-stone-50 ring-1 ring-inset ring-line">
                            <img src={line.image_url} alt={line.name} className="size-full object-cover" />
                          </a>
                        ) : null}
                        <div className="min-w-0 flex-1">
                          <span className="inline-flex max-w-full items-center gap-1 rounded-md bg-stone-100 px-1.5 py-px font-mono text-[11px] leading-4 text-stone-700">
                            <span className="opacity-60">SKU</span>
                            <span className="truncate">{line.sku}</span>
                          </span>
                          <p className="mt-0.5 truncate text-sm font-medium text-ink">{line.name}</p>
                          <p className="flex flex-wrap items-center gap-x-1.5 text-[11px]">
                            <span className="truncate font-mono text-stone-400">{line.barcode ? `Barcode ${line.barcode}` : "Tanpa barcode, scan pakai SKU"}</span>
                            <span className="text-stone-200" aria-hidden="true">
                              ·
                            </span>
                            <span className={line.short ? "font-semibold text-rose-600" : "text-stone-400"}>
                              {line.short ? `stok ${line.stock ?? 0} ${line.unit ?? ""}, kurang ${line.quantity - (line.stock ?? 0)}` : `stok ${line.stock ?? 0} ${line.unit ?? ""}`}
                            </span>
                          </p>
                          <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-stone-100">
                            <div
                              className={cn("h-full rounded-full transition-all duration-300", line.completed ? "bg-emerald-500" : "bg-blue-500")}
                              style={{ width: `${Math.min(100, (line.scanned / Math.max(1, line.quantity)) * 100)}%` }}
                            />
                          </div>
                        </div>
                        <div className="flex shrink-0 flex-col items-end gap-1.5">
                          <p className="text-sm font-semibold text-ink tabular">
                            {line.scanned}
                            <span className="text-stone-300">/{line.quantity}</span>
                          </p>
                          <p className={cn("text-[11px]", line.completed ? "text-emerald-700" : "text-stone-500")}>{line.completed ? "selesai" : `sisa ${line.quantity - line.scanned}`}</p>
                          {!line.completed && !line.short && data.allowQuantity !== false ? (
                            <Button size="sm" variant="secondary" className="h-7 px-2 text-xs" disabled={busy} onClick={() => fillLine(line)}>
                              Tandai {line.quantity - line.scanned}
                            </Button>
                          ) : null}
                          {(line.stock ?? 0) > 0 ? (
                            <Button
                              size="sm"
                              variant="danger-outline"
                              className="h-7 px-2 text-xs"
                              disabled={busy}
                              aria-label={`Unit ${line.sku} rusak, pindah ke karantina`}
                              title="Unit ini rusak: pindahkan ke karantina, lalu ambil pengganti"
                              onClick={() => void markDamaged(line)}
                            >
                              Rusak
                            </Button>
                          ) : null}
                        </div>
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            <div className="shrink-0 border-t border-line bg-white px-4 py-3">
              <p className="mb-2 flex h-5 items-center text-xs">
                {progress ? (
                  <span className={shortages.length ? "font-medium text-rose-600" : "text-stone-500"}>
                    {shortages.length ? `${shortages.length} barang stoknya kurang` : progress.ready ? "Lengkap, masuk antrean serah terima" : `Sisa ${remaining} unit`}
                  </span>
                ) : null}
              </p>
              <Button
                type="button"
                size="lg"
                onClick={reset}
                disabled={busy || !pkg}
                variant={stage === "done" ? "primary" : "secondary"}
                className={cn("w-full", stage === "done" && "bg-emerald-600 text-white hover:bg-emerald-700")}
              >
                <Icons.chevronRight />
                {stage === "done" ? "Lanjut ke Resi Berikutnya" : "Lewati Paket Ini"}
              </Button>
            </div>
          </section>
        </div>
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <section aria-label="Selesai sesi ini" className="flex h-56 flex-col overflow-hidden rounded-xl border border-line bg-white">
          <div className="flex shrink-0 items-center justify-between gap-3 border-b border-line px-4 py-2.5">
            <h2 className="text-sm font-semibold text-ink">Selesai Sesi Ini</h2>
            <Link href="/outbounds/handover" className="text-xs text-stone-500 underline-offset-4 hover:text-ink hover:underline">
              Lihat antrean serah terima
            </Link>
          </div>
          <div className="min-h-0 flex-1 overflow-y-auto">
            {!completed.length ? (
              <p className="px-5 py-10 text-center text-xs text-stone-400">Belum ada paket yang selesai discan.</p>
            ) : (
              <ul className="divide-y divide-line">
                {completed.map((entry) => (
                  <li key={entry.id} className="flex items-center gap-3 px-4 py-2.5">
                    <span className="inline-flex size-6 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                      <Icons.check className="size-3" aria-hidden="true" />
                    </span>
                    <div className="min-w-0 flex-1">
                      <p className="truncate font-mono text-xs font-semibold text-ink">{entry.code}</p>
                      <p className="truncate font-mono text-[11px] text-stone-400">{entry.tracking_number}</p>
                    </div>
                    <span className="shrink-0 text-[11px] font-semibold text-emerald-700">{entry.units} unit</span>
                    <span className="shrink-0 font-mono text-[11px] text-stone-400">{entry.at}</span>
                  </li>
                ))}
              </ul>
            )}
          </div>
        </section>

        {history.length ? (
          <div className="h-56 overflow-y-auto rounded-xl">
            <ScanHistory entries={history} />
          </div>
        ) : (
          <section aria-label="Scan terakhir" className="flex h-56 flex-col overflow-hidden rounded-xl border border-line bg-white">
            <div className="shrink-0 border-b border-line px-4 py-2.5">
              <h2 className="text-sm font-semibold text-ink">Scan Terakhir</h2>
            </div>
            <p className="px-5 py-10 text-center text-xs text-stone-400">Riwayat scan muncul di sini.</p>
          </section>
        )}
      </div>

      {data.pending.length ? (
        <section aria-label="Belum selesai discan" className="overflow-hidden rounded-xl border border-line bg-white">
          <div className="border-b border-line px-4 py-2.5">
            <h2 className="text-sm font-semibold text-ink">Belum Selesai Discan</h2>
          </div>
          <ul className="divide-y divide-line">
            {data.pending.map((draft) => (
              <li key={draft.id}>
                <Link href={`/outbounds/detail/scan?id=${draft.id}`} className="flex items-center gap-3 px-4 py-2.5 transition hover:bg-stone-50">
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-mono text-xs font-semibold text-ink">{draft.packing_code ?? draft.tracking_number ?? draft.code}</p>
                    <p className="truncate text-[11px] text-stone-400">
                      {draft.code} · {draft.recipient}
                    </p>
                  </div>
                  <Badge tone={draft.is_resi_verified ? "warning" : "neutral"}>{draft.is_resi_verified ? "Scan barang" : "Perlu scan resi"}</Badge>
                  <Icons.chevronRight className="size-4 shrink-0 text-stone-300" aria-hidden="true" />
                </Link>
              </li>
            ))}
          </ul>
        </section>
      ) : null}

      <Can ability="imports.view">
        <p className="text-center text-xs text-stone-500">
          <Link href="/orders" className="text-stone-700 underline-offset-4 hover:underline">
            Daftar pesanan
          </Link>
        </p>
      </Can>
    </div>
  );
}

type Line = PackageItem & { scanned: number; completed: boolean; short: boolean };

"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { useEffect, useId, useRef, useState, type DragEvent } from "react";
import { Icons } from "@/components/icons";
import { checkImportFile, uploadImportFile } from "@/components/imports/upload";
import { Can } from "@/components/session";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { EmptyState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { adminToApp, linkHref } from "@/lib/routes";
import { cn } from "@/lib/utils";

type Spec = { hint: string; columns: Array<[string, string, boolean]> };

const SPECS: Record<string, Spec> = {
  "TikTok Shop": {
    hint: "Pesanan > Kelola Pesanan > Ekspor.",
    columns: [
      ["Tracking ID", "Wajib. Nomor resi, kunci pencocokan saat scan.", true],
      ["Seller SKU", "Wajib. Kunci ke master barang; bila kosong dipakai Variation.", true],
      ["Quantity", "Kuantitas per baris SKU.", false],
      ["Order ID", "Ditampilkan sebagai referensi.", false],
      ["Product Name, Variation", "Cadangan bila SKU belum terdaftar.", false],
      ["Normal or Pre-order, Created Time, Paid Time", "Dasar batas kirim: waktu bayar + lama PO barangnya (atau aturan Normal).", false],
      ["Delivery Option", "Instan / besok sampai ditandai prioritas.", false],
      ["Order Status, Shipping Provider Name, Buyer Message", "Informasi pelengkap.", false],
    ],
  },
  Shopee: {
    hint: "Seller Centre > Pesanan Saya > Export. Bahasa Indonesia atau Inggris.",
    columns: [
      ["No. Resi", "Wajib. Nomor resi, kunci pencocokan saat scan.", true],
      ["Nomor Referensi SKU", "Wajib. Kunci ke master barang; bila kosong dipakai SKU Induk.", true],
      ["Jumlah", "Kuantitas per baris SKU.", false],
      ["No. Pesanan", "Ditampilkan sebagai referensi.", false],
      ["Nama Produk, Nama Variasi", "Cadangan bila SKU belum terdaftar.", false],
      ["Pesanan Harus Dikirimkan Sebelum", "Batas kirim dari Shopee, dipakai apa adanya.", false],
      ["Opsi Pengiriman", "Ekspedisi; Instant / Same Day ditandai prioritas.", false],
      ["Status Pesanan, Total Harga Produk, Catatan dari Pembeli", "Status Batal ikut membatalkan resi. Harga untuk laporan omzet.", false],
    ],
  },
};

const STEPS = [
  "Berkas Excel dibaca langsung — tidak perlu diubah ke CSV lebih dulu. Asal berkas (TikTok Shop atau Shopee) dikenali dari judul kolomnya.",
  "Baris keterangan kolom dari TikTok otomatis dilewati.",
  "Beberapa baris dengan nomor resi sama digabung menjadi satu pesanan.",
  "Setiap SKU dicocokkan ke master barang. SKU yang belum ada ditandai.",
  "Resi yang sudah ada di sistem dilewati tanpa mengubah datanya, jadi berkas boleh diunggah beberapa kali sehari meski bertumpuk. Resi yang dipakai beberapa pesanan, atau pesanan yang sudah punya resi lain, dicegat sebagai gagal.",
  "Baris yang gagal (mis. resi kosong karena belum Atur Pengiriman) bisa diunduh beserta alasannya dari halaman detail import.",
  "Saat scan resi, sistem mengambil daftar barang dari data ini.",
];

function ImportUploadForm() {
  const router = useRouter();
  const inputId = useId();
  const errorId = useId();
  const inputRef = useRef<HTMLInputElement>(null);
  const [file, setFile] = useState<File | null>(null);
  const [drag, setDrag] = useState(false);
  const [busy, setBusy] = useState(false);
  const [phase, setPhase] = useState<"upload" | "process">("upload");
  const [percent, setPercent] = useState(0);
  const [error, setError] = useState("");

  // Peringatkan bila tab ditutup saat import masih berjalan.
  useEffect(() => {
    if (!busy) return;
    const guard = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      event.returnValue = "";
    };
    window.addEventListener("beforeunload", guard);
    return () => window.removeEventListener("beforeunload", guard);
  }, [busy]);

  const pick = (files: FileList | null | undefined) => {
    if (busy) return;
    setError("");
    setFile(files?.[0] ?? null);
  };

  const drop = (event: DragEvent<HTMLLabelElement>) => {
    event.preventDefault();
    setDrag(false);
    if (busy || !event.dataTransfer?.files?.length) return;
    pick(event.dataTransfer.files);
  };

  const fail = (message: string) => {
    setBusy(false);
    setError(message);
  };

  const submit = async () => {
    if (busy) return;
    const problem = checkImportFile(file);
    if (problem || !file) {
      setError(problem);
      return;
    }
    setError("");
    setBusy(true);
    setPhase("upload");
    setPercent(0);

    try {
      const { status, data } = await uploadImportFile(file, {
        onProgress: setPercent,
        onUploaded: () => setPhase("process"),
      });

      if (status >= 200 && status < 300 && data?.redirect) {
        setBusy(false);
        const app = adminToApp(data.redirect);
        if (app) router.push(linkHref(app));
        else window.location.assign(data.redirect);
        return;
      }
      if (status === 401 || status === 419) {
        setBusy(false);
        window.location.reload();
        return;
      }
      if (status === 422) {
        const messages = data?.errors ? Object.values(data.errors).flat() : [];
        fail(messages[0] ?? data?.message ?? "Berkas tidak dapat diimport.");
        return;
      }
      if (status === 413) {
        fail("Berkas terlalu besar untuk diterima server. Batas unggah di pengaturan PHP perlu dinaikkan.");
        return;
      }
      if (status === 403) {
        fail("Akun Anda tidak punya izin untuk mengimport resi.");
        return;
      }
      if (status === 423) {
        fail("Langganan sedang hanya-baca. Data bisa dilihat tetapi tidak bisa diubah.");
        return;
      }
      fail("Terjadi kesalahan di server saat memproses berkas. Cek riwayat import sebelum mengunggah ulang.");
    } catch {
      fail("Koneksi terputus saat mengunggah. Periksa jaringan lalu coba lagi.");
    }
  };

  return (
    <form
      noValidate
      onSubmit={(event) => {
        event.preventDefault();
        void submit();
      }}
    >
      <Card>
        <CardHeader title="Berkas Ekspor TikTok Shop / Shopee" description="Unggah langsung berkas Excel (.xlsx / .xls) hasil ekspor — CSV juga diterima. Maksimal 20 MB." />
        <CardBody>
          <label
            htmlFor={inputId}
            className={cn(
              "flex flex-col items-center justify-center rounded-2xl border-2 border-dashed px-6 py-12 text-center transition focus-within:ring-2 focus-within:ring-ink/30",
              busy ? "cursor-wait border-stone-200 opacity-60" : drag ? "cursor-pointer border-ink bg-stone-50" : "cursor-pointer border-stone-200 hover:border-stone-300 hover:bg-stone-50/50",
            )}
            onDragOver={(event) => {
              event.preventDefault();
              setDrag(!busy);
            }}
            onDragLeave={(event) => {
              event.preventDefault();
              setDrag(false);
            }}
            onDrop={drop}
          >
            <input
              ref={inputRef}
              id={inputId}
              type="file"
              name="file"
              accept=".xlsx,.xls,.csv,.txt"
              className="sr-only"
              disabled={busy}
              aria-invalid={error ? true : undefined}
              aria-describedby={error ? errorId : undefined}
              onChange={(event) => pick(event.target.files)}
            />
            <span className="inline-flex size-12 items-center justify-center rounded-lg bg-stone-100 text-stone-700">
              <Icons.spreadsheet className="size-6" aria-hidden="true" />
            </span>
            {file ? (
              <>
                <span className="mt-4 block break-all font-mono text-sm font-semibold text-ink">{file.name}</span>
                {!busy ? <span className="mt-1 block text-xs text-emerald-600">Berkas siap diimport</span> : null}
              </>
            ) : (
              <>
                <span className="mt-4 block text-sm font-semibold text-ink">Klik untuk memilih berkas Excel</span>
                <span className="mt-1 block text-xs text-stone-500">atau tarik berkasnya ke sini · .xlsx, .xls, .csv</span>
              </>
            )}
          </label>

          {busy ? (
            <div className="mt-4 rounded-xl border border-line bg-stone-50/60 p-4" role="status" aria-live="polite">
              <div className="flex items-center gap-3">
                <span className="size-4 shrink-0 animate-spin rounded-full border-2 border-ink border-t-transparent" aria-hidden="true" />
                <p className="text-sm font-semibold text-ink">
                  {phase === "upload" ? `Mengunggah berkas… ${percent}%` : "Memproses berkas — membaca resi dan mencocokkan SKU…"}
                </p>
              </div>
              <div
                className="mt-3 h-1.5 overflow-hidden rounded-full bg-stone-100"
                role="progressbar"
                aria-label="Kemajuan unggahan"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={phase === "upload" ? percent : 100}
              >
                <div className={cn("h-full rounded-full bg-ink transition-all duration-200", phase === "process" && "animate-pulse")} style={{ width: `${phase === "upload" ? percent : 100}%` }} />
              </div>
              <p className="mt-2 text-xs text-stone-500">Berkas besar bisa memakan waktu beberapa menit. Jangan tutup atau pindah halaman sampai selesai.</p>
            </div>
          ) : null}

          {error ? (
            <p id={errorId} role="alert" className="mt-3 text-sm text-red-600">
              {error}
            </p>
          ) : null}

          <div className="mt-5 flex flex-col gap-2 sm:flex-row">
            <Button type="submit" variant="primary" className="flex-1" disabled={busy}>
              <Icons.check /> {busy ? "Sedang Memproses…" : "Proses Berkas"}
            </Button>
            <Button asChild variant="secondary" className={cn("flex-1", busy && "pointer-events-none opacity-50")}>
              <Link href="/imports" aria-disabled={busy || undefined} tabIndex={busy ? -1 : undefined}>
                Batal
              </Link>
            </Button>
          </div>
        </CardBody>
      </Card>
    </form>
  );
}

export default function ImportCreatePage() {
  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/imports" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" aria-hidden="true" /> Import Resi
          </Link>
        }
        title="Import Berkas Resi"
        summary="Unggah hasil ekspor pesanan TikTok Shop atau Shopee. Asal berkas dikenali otomatis."
      />
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <Can
            ability="imports.create"
            fallback={<EmptyState icon={Icons.warning} title="Tidak ada akses" description="Akun Anda tidak punya izin untuk mengimport resi." />}
          >
            <ImportUploadForm />
          </Can>
        </div>
        <div className="space-y-6">
          {Object.entries(SPECS).map(([source, spec]) => (
            <Card key={source}>
              <CardHeader title={`Kolom yang Dibaca: ${source}`} description={`${spec.hint} Hanya kolom ini yang disimpan; data pembeli dan alamat tidak ikut masuk.`} />
              <CardBody>
                <ul className="space-y-2.5 text-sm">
                  {spec.columns.map(([column, desc, required]) => (
                    <li key={column} className="flex items-start gap-2.5">
                      {required ? (
                        <Icons.circleCheck className="mt-0.5 size-4 shrink-0 text-ink" aria-hidden="true" />
                      ) : (
                        <span className="mt-0.5 size-4 shrink-0 rounded-full border-2 border-stone-300" aria-hidden="true" />
                      )}
                      <span className="min-w-0">
                        <span className="block text-xs font-semibold text-ink">
                          {column}
                          {required ? <span className="ml-1 rounded bg-red-100 px-1 py-px text-[11px] font-medium text-red-700">wajib</span> : null}
                        </span>
                        <span className="block text-xs text-stone-500">{desc}</span>
                      </span>
                    </li>
                  ))}
                </ul>
              </CardBody>
            </Card>
          ))}
          <div className="rounded-2xl border border-line bg-stone-50/60 p-5">
            <p className="flex items-center gap-2 text-xs text-stone-400">
              <Icons.info className="size-3.5" aria-hidden="true" /> Cara kerja
            </p>
            <ol className="mt-3 space-y-2 text-xs leading-relaxed text-stone-600">
              {STEPS.map((step, index) => (
                <li key={index} className="flex gap-2">
                  <span className="font-semibold text-ink">{index + 1}.</span> {step}
                </li>
              ))}
            </ol>
          </div>
        </div>
      </div>
    </div>
  );
}

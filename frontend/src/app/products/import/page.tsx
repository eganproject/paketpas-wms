"use client";

import Link from "next/link";
import { useRef, useState, type DragEvent, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { BackLink } from "@/components/products/back-link";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { ErrorState } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { toFormData } from "@/lib/api";
import { formatDateTime, formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

interface ImportHistory {
  id: number;
  filename: string;
  created_at: string;
  created_count: number;
  updated_count: number;
  stock_adjusted_count: number;
  user: { id: number; name: string } | null;
}

const TEMPLATE_URL = "/admin/products/import/template";

const COLUMNS: Array<[string, string, boolean]> = [
  ["SKU", "Kode unik barang. SKU yang sudah ada akan diperbarui.", true],
  ["Nama Barang", "Nama barang sehari-hari.", true],
  ["Barcode", "Kode untuk scanner. Boleh kosong.", false],
  ["Kategori", "Filter, Pelumas, Kelistrikan, dsb.", false],
  ["Satuan", "pcs, box, set. Kosong dianggap pcs.", false],
  ["Lokasi Rak", "Contoh: A-02-01.", false],
  ["Stok Minimum", "Batas peringatan stok menipis.", false],
  ["Stok", "Stok saat ini. Selisihnya masuk kartu stok.", false],
  ["Nama Induk", "Untuk barang bervarian. Baris dengan induk sama digabung jadi satu Produk Varian.", false],
  ["Varian 1 / Varian 2", 'Nilai atribut, mis. Merah dan L. Judul boleh "Warna" dan "Ukuran".', false],
  ["HPP", "Harga pokok per satuan, mis. 45000. Kosong berarti HPP lama tidak diubah.", false],
  ["Isi per Koli", "Jumlah satuan dalam satu koli, mis. 24. Kosong berarti tidak diterima per koli.", false],
  ["Berat (gram), Panjang/Lebar/Tinggi (cm)", "Berat & ukuran satu satuan, untuk total berat, volume, dan berat volumetrik.", false],
  ["Berat Koli (gram), Panjang/Lebar/Tinggi Koli (cm)", "Berat & ukuran luar satu koli. Kosong: diperkirakan dari isi per koli.", false],
];

const STEPS = [
  "SKU jadi kuncinya — barang yang sudah ada diperbarui, bukan diduplikat.",
  "Kolom Stok bersifat opsional. Bila diisi, selisih dari stok saat ini dicatat sebagai pergerakan stok.",
  "Karena tercatat di kartu stok, penyesuaian ini tetap bisa ditelusuri.",
  "Bila ada baris yang gagal, seluruh berkas dibatalkan — tidak ada data setengah masuk.",
];

export default function ProductImportPage() {
  const { data, error, refetch } = useAdminPage<{ history: ImportHistory[] }>("/admin/products/import");
  const input = useRef<HTMLInputElement>(null);
  const [file, setFile] = useState<File | null>(null);
  const [drag, setDrag] = useState(false);
  const [fileErrors, setFileErrors] = useState<string[]>([]);
  const fileError = fileErrors.length > 0;
  const action = useAdminAction();

  const pick = (picked: File | null | undefined) => {
    setFile(picked ?? null);
    setFileErrors([]);
  };

  const submit = (event: FormEvent) => {
    event.preventDefault();
    if (!file) {
      setFileErrors(["Pilih berkas Excel yang akan diimport."]);
      return;
    }
    action.mutate(
      { method: "POST", path: "/admin/products/import", body: toFormData({ file }) },
      { onError: (e) => setFileErrors(e.isValidation ? (e.errors.file ?? Object.values(e.errors).flat()) : []) },
    );
  };

  const onDrop = (event: DragEvent) => {
    event.preventDefault();
    setDrag(false);
    pick(event.dataTransfer.files[0]);
  };

  return (
    <div className="space-y-5">
      <PageHeader
        back={<BackLink href="/products">Barang</BackLink>}
        title="Import Barang & Stok"
        summary="Tambah banyak barang sekaligus dari Excel, lengkap dengan stoknya."
        actions={
          <Button asChild variant="secondary">
            <a href={TEMPLATE_URL} download>
              <Icons.download /> Unduh Template
            </a>
          </Button>
        }
      />

      <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <div className="space-y-5 lg:col-span-2">
          <Card className="flex items-start gap-4 p-5">
            <span className="inline-flex size-7 shrink-0 items-center justify-center rounded-full bg-stone-100 text-xs font-semibold text-stone-700" aria-hidden="true">
              1
            </span>
            <div className="min-w-0 flex-1">
              <h2 className="text-sm font-semibold text-ink">Unduh template</h2>
              <p className="mt-0.5 text-sm text-stone-500">Berkas template sudah berisi judul kolom yang benar, dua baris contoh, dan lembar petunjuk pengisian.</p>
              <Button asChild variant="secondary" size="sm" className="mt-3">
                <a href={TEMPLATE_URL} download>
                  <Icons.spreadsheet /> Unduh Template Excel
                </a>
              </Button>
            </div>
          </Card>

          <form onSubmit={submit} noValidate>
            <Card className="overflow-hidden">
              <div className="flex items-start gap-4 border-b border-line p-5">
                <span className="inline-flex size-7 shrink-0 items-center justify-center rounded-full bg-stone-100 text-xs font-semibold text-stone-700" aria-hidden="true">
                  2
                </span>
                <div className="min-w-0 flex-1">
                  <h2 className="text-sm font-semibold text-ink">Unggah berkas yang sudah diisi</h2>
                  <p className="mt-0.5 text-sm text-stone-500">Format .xlsx, .xls, atau .csv — maksimal 20 MB.</p>
                </div>
              </div>
              <div className="p-5 sm:p-6">
                <label
                  onDragOver={(e) => {
                    e.preventDefault();
                    setDrag(true);
                  }}
                  onDragLeave={(e) => {
                    e.preventDefault();
                    setDrag(false);
                  }}
                  onDrop={onDrop}
                  className={cn(
                    "flex cursor-pointer flex-col items-center justify-center rounded-2xl border-2 border-dashed px-6 py-12 text-center transition focus-within:ring-2 focus-within:ring-brand-500",
                    drag ? "border-ink bg-stone-50" : fileError ? "border-red-300" : "border-stone-200 hover:border-stone-300 hover:bg-stone-50/50",
                  )}
                >
                  <input
                    ref={input}
                    type="file"
                    name="file"
                    accept=".xlsx,.xls,.csv,.txt"
                    className="sr-only"
                    aria-label="Berkas Excel"
                    aria-invalid={fileError ? true : undefined}
                    aria-describedby={fileError ? "import-file-error" : undefined}
                    onChange={(e) => pick(e.target.files?.[0])}
                  />
                  <span className="inline-flex size-12 items-center justify-center rounded-lg bg-stone-100 text-stone-700">
                    <Icons.spreadsheet className="size-6" aria-hidden="true" />
                  </span>
                  {file ? (
                    <>
                      <span className="mt-4 block font-mono text-sm font-semibold break-all text-ink">{file.name}</span>
                      <span className="mt-1 block text-xs text-emerald-600">Berkas siap diimport</span>
                    </>
                  ) : (
                    <>
                      <span className="mt-4 block text-sm font-semibold text-ink">Klik untuk memilih berkas Excel</span>
                      <span className="mt-1 block text-xs text-stone-500">atau tarik berkasnya ke sini · .xlsx, .xls, .csv</span>
                    </>
                  )}
                </label>
                {fileError ? (
                  <ul id="import-file-error" role="alert" className="mt-3 space-y-1 text-sm font-medium text-red-600">
                    {fileErrors.map((message) => (
                      <li key={message}>{message}</li>
                    ))}
                  </ul>
                ) : null}
                <div className="mt-5 flex flex-col gap-2 sm:flex-row">
                  <Button type="submit" variant="primary" className="flex-1" loading={action.isPending}>
                    <Icons.check /> Impor Sekarang
                  </Button>
                  <Button asChild variant="secondary" className="flex-1">
                    <Link href="/products">Batal</Link>
                  </Button>
                </div>
              </div>
            </Card>
          </form>

          {error ? (
            <ErrorState error={error} onRetry={() => refetch()} />
          ) : data && data.history.length ? (
            <Card className="overflow-hidden">
              <CardHeader title="Import Terakhir" />
              <ul className="divide-y divide-line">
                {data.history.map((item) => (
                  <li key={item.id} className="flex flex-wrap items-center gap-3 px-5 py-3.5">
                    <div className="min-w-0 flex-1">
                      <p className="truncate text-sm font-medium text-ink">{item.filename}</p>
                      <p className="text-[11px] text-stone-400">
                        {formatDateTime(item.created_at)}
                        {item.user ? ` · ${item.user.name}` : ""}
                      </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-1.5">
                      <Badge tone="success">{formatNumber(item.created_count)} baru</Badge>
                      <Badge tone="neutral">{formatNumber(item.updated_count)} diperbarui</Badge>
                      {item.stock_adjusted_count > 0 ? <Badge tone="warning">{formatNumber(item.stock_adjusted_count)} stok</Badge> : null}
                    </div>
                  </li>
                ))}
              </ul>
            </Card>
          ) : null}
        </div>

        <div className="space-y-5">
          <Card>
            <CardHeader title="Kolom Berkas" description="Nama kolom dikenali otomatis, urutannya bebas." />
            <CardBody>
              <ul className="space-y-2.5 text-sm">
                {COLUMNS.map(([column, description, required]) => (
                  <li key={column} className="flex items-start gap-2.5">
                    {required ? <Icons.circleCheck className="mt-0.5 size-4 shrink-0 text-ink" aria-hidden="true" /> : <span className="mt-0.5 size-4 shrink-0 rounded-full border-2 border-stone-300" aria-hidden="true" />}
                    <span className="min-w-0">
                      <span className="block text-xs font-semibold text-ink">
                        {column}
                        {required ? <span className="ml-1 rounded bg-red-100 px-1 py-px text-[11px] font-medium text-red-700">wajib</span> : null}
                      </span>
                      <span className="block text-xs text-stone-500">{description}</span>
                    </span>
                  </li>
                ))}
              </ul>
            </CardBody>
          </Card>
          <div className="rounded-[var(--radius-card)] border border-line bg-stone-50/60 p-5">
            <p className="flex items-center gap-2 text-xs text-stone-400">
              <Icons.info className="size-3.5" aria-hidden="true" /> Cara kerja
            </p>
            <ol className="mt-3 space-y-2 text-xs leading-relaxed text-stone-600">
              {STEPS.map((step, index) => (
                <li key={step} className="flex gap-2">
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

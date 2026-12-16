"use client";

import Link from "next/link";
import { useId, useState } from "react";
import { Icons } from "@/components/icons";
import { Can } from "@/components/session";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { ErrorState, PageSkeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { StatCard } from "@/components/ui/stat";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { toFormData } from "@/lib/api";
import { formatNumber } from "@/lib/format";
import { cn } from "@/lib/utils";

interface PriorityRow {
  tracking: string;
  order: string | null;
  skus: string;
  paid: string | null;
  note: string;
}

interface PriorityResult {
  filename: string;
  import_id: number;
  imported: number;
  marked: number;
  deadline: string;
  mismatch: PriorityRow[];
  mismatch_count: number;
  closed: PriorityRow[];
  closed_count: number;
  absent: string[];
  absent_count: number;
}

interface PriorityData {
  result: PriorityResult | null;
  openLocked: number;
  openMismatch: number;
}

const SECTIONS = [
  {
    key: "mismatch",
    title: "Beda dengan hitungan sistem",
    description: "Batas kirim resi ini sudah dikunci ke hari ini. Betulkan lama PO barangnya supaya pesanan berikutnya terhitung benar.",
    tone: "text-amber-800",
  },
  {
    key: "closed",
    title: "Di sistem sudah batal atau sudah dikirim",
    description: "TikTok masih meminta pesanan ini dikirim. Pastikan statusnya di TikTok.",
    tone: "text-rose-800",
  },
] as const;

function ResultRows({ rows, count, title, description, tone }: { rows: PriorityRow[]; count: number; title: string; description: string; tone: string }) {
  return (
    <Card className="overflow-hidden">
      <div className="border-b border-line px-4 py-3">
        <h2 className={cn("text-sm font-semibold", tone)}>
          {title} · {formatNumber(count)}
        </h2>
        <p className="mt-0.5 text-xs text-stone-500">{description}</p>
      </div>
      <div className="hidden overflow-x-auto md:block">
        <table className="w-full text-left text-sm">
          <thead className="bg-stone-50 text-xs text-stone-500">
            <tr>
              <th scope="col" className="px-4 py-2 font-medium">No. Resi</th>
              <th scope="col" className="px-4 py-2 font-medium">No. Pesanan</th>
              <th scope="col" className="px-4 py-2 font-medium">Barang</th>
              <th scope="col" className="px-4 py-2 font-medium">Dibayar</th>
              <th scope="col" className="px-4 py-2 font-medium">Keterangan</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-line">
            {rows.map((row) => (
              <tr key={`${row.tracking}-${row.order}`}>
                <td className="px-4 py-2.5 font-mono text-xs">{row.tracking}</td>
                <td className="px-4 py-2.5 font-mono text-xs text-stone-500">{row.order}</td>
                <td className="px-4 py-2.5 text-xs">{row.skus}</td>
                <td className="whitespace-nowrap px-4 py-2.5 text-xs text-stone-500">{row.paid}</td>
                <td className="px-4 py-2.5 text-xs text-stone-700">{row.note}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <ul className="divide-y divide-line md:hidden">
        {rows.map((row) => (
          <li key={`${row.tracking}-${row.order}`} className="space-y-1 px-4 py-3 text-xs">
            <p className="font-mono text-[13px] font-medium text-ink">{row.tracking}</p>
            <p className="text-stone-500">
              {row.order ? <span className="font-mono">{row.order}</span> : null}
              {row.paid ? ` · dibayar ${row.paid}` : ""}
            </p>
            <p>{row.skus}</p>
            <p className="text-stone-700">{row.note}</p>
          </li>
        ))}
      </ul>
      {count > rows.length ? <p className="border-t border-line px-4 py-2 text-xs text-stone-500">dan {formatNumber(count - rows.length)} resi lainnya.</p> : null}
    </Card>
  );
}

function PriorityResultView({ result }: { result: PriorityResult }) {
  return (
    <section className="space-y-4" aria-label={`Hasil berkas ${result.filename}`}>
      <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
        <StatCard label="Dikunci hari ini" value={formatNumber(result.marked)} icon={<Icons.clock />} tone="brand" hint={`Batas kirim ${result.deadline}`} />
        <StatCard
          label="Beda dengan sistem"
          value={formatNumber(result.mismatch_count)}
          icon={<Icons.warning />}
          tone={result.mismatch_count ? "warning" : "neutral"}
          hint="Hitungan sistem lebih lambat"
        />
        <StatCard label="Resi baru diimport" value={formatNumber(result.imported)} icon={<Icons.import />} hint="Belum ada di sistem sebelumnya" href={`/imports/detail?id=${result.import_id}`} />
        <StatCard label="Batal / sudah dikirim" value={formatNumber(result.closed_count)} icon={<Icons.circleX />} tone={result.closed_count ? "danger" : "neutral"} hint="Perlu dicek di TikTok" />
      </div>
      <p className="text-xs text-stone-500">
        Beda dengan sistem: resi yang menurut TikTok harus dikirim hari ini, tetapi menurut lama PO di sistem belum mendesak. Periksa lama PO barangnya.
      </p>

      {SECTIONS.map((section) =>
        result[`${section.key}_count`] > 0 ? (
          <ResultRows
            key={section.key}
            rows={result[section.key]}
            count={result[`${section.key}_count`]}
            title={section.title}
            description={section.description}
            tone={section.tone}
          />
        ) : null,
      )}

      {result.absent_count > 0 ? (
        <div className="rounded-xl border border-stone-200 bg-stone-50 p-4 text-xs text-stone-700">
          <p className="font-semibold text-ink">{formatNumber(result.absent_count)} pesanan belum punya resi</p>
          <p className="mt-1">
            Belum &quot;Atur Pengiriman&quot; di TikTok, jadi resinya belum terbit dan belum bisa masuk sistem. Order ID:{" "}
            <span className="break-words font-mono">
              {result.absent.slice(0, 50).join(", ")}
              {result.absent_count > 50 ? ", …" : ""}
            </span>
          </p>
        </div>
      ) : null}
    </section>
  );
}

function PriorityUpload({ onResult }: { onResult: (result: PriorityResult) => void }) {
  const inputId = useId();
  const errorId = useId();
  const [file, setFile] = useState<File | null>(null);
  const [error, setError] = useState("");
  const action = useAdminAction({
    followRedirect: false,
    toastErrors: true,
    onSuccess: (result) => {
      const payload = (result.flash as Record<string, unknown> | undefined)?.priority_result as PriorityResult | undefined;
      if (payload) onResult(payload);
      setFile(null);
    },
    onError: (e) => setError(e.errors.file?.[0] ?? (e.isValidation ? e.message : "")),
  });

  const submit = () => {
    if (!file) {
      setError("Pilih berkas dari TikTok lebih dulu.");
      return;
    }
    setError("");
    action.mutate({ method: "POST", path: "/admin/orders/priority", body: toFormData({ file }) });
  };

  return (
    <form
      noValidate
      onSubmit={(event) => {
        event.preventDefault();
        submit();
      }}
    >
      <Card>
        <CardHeader title="Berkas dari TikTok" description="Ekspor pesanan yang dicentang (.xlsx / .csv). Maksimal 20 MB." />
        <CardBody>
          <label
            htmlFor={inputId}
            className={cn(
              "flex cursor-pointer flex-col items-center justify-center rounded-2xl border-2 border-dashed border-stone-200 px-6 py-10 text-center transition hover:border-stone-300 hover:bg-stone-50/50 focus-within:ring-2 focus-within:ring-ink/30",
              action.isPending && "cursor-wait opacity-60",
            )}
          >
            <input
              id={inputId}
              type="file"
              name="file"
              accept=".xlsx,.xls,.csv,.txt"
              className="sr-only"
              disabled={action.isPending}
              aria-invalid={error ? true : undefined}
              aria-describedby={error ? errorId : undefined}
              onChange={(event) => {
                setError("");
                setFile(event.target.files?.[0] ?? null);
              }}
            />
            <Icons.spreadsheet className="size-6 text-stone-500" aria-hidden="true" />
            {file ? (
              <span className="mt-3 block break-all font-mono text-sm font-semibold text-ink">{file.name}</span>
            ) : (
              <span className="mt-3 block text-sm font-semibold text-ink">Klik untuk memilih berkas</span>
            )}
          </label>
          {action.isPending ? (
            <p className="mt-3 text-xs text-stone-500" role="status">
              Memproses berkas — mengimport resi baru dan mengunci batas kirim…
            </p>
          ) : null}
          {error ? (
            <p id={errorId} role="alert" className="mt-3 text-sm text-red-600">
              {error}
            </p>
          ) : null}
          <Button type="submit" variant="primary" className="mt-4 w-full" loading={action.isPending}>
            <Icons.check /> Kunci batas kirim ke hari ini
          </Button>
        </CardBody>
      </Card>
    </form>
  );
}

export default function OrderPriorityPage() {
  const { data, isLoading, error, refetch } = useAdminPage<PriorityData>("/admin/orders/priority", {});
  const [result, setResult] = useState<PriorityResult | null>(null);
  const shown = result ?? data?.result ?? null;

  if (error) return <ErrorState error={error} onRetry={() => refetch()} />;

  return (
    <div className="space-y-5">
      <PageHeader
        back={
          <Link href="/orders" className="inline-flex items-center gap-1 text-sm text-stone-500 hover:text-ink">
            <Icons.chevronLeft className="size-4" aria-hidden="true" /> Pesanan
          </Link>
        }
        title="Harus Dikirim Menurut TikTok"
        summary="Kunci batas kirim ke hari ini untuk pesanan yang di TikTok harus segera dikirim, dan temukan yang hitungan sistemnya meleset."
      />

      {shown ? <PriorityResultView result={shown} /> : null}

      <div className="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <Can ability="imports.create">
            <PriorityUpload onResult={setResult} />
          </Can>
        </div>
        <div className="space-y-4">
          <div className="rounded-2xl border border-line bg-stone-50/60 p-5">
            <p className="flex items-center gap-2 text-xs text-stone-400">
              <Icons.info className="size-3.5" aria-hidden="true" /> Cara pakai
            </p>
            <ol className="mt-3 space-y-2 text-xs leading-relaxed text-stone-600">
              <li>
                <span className="font-semibold text-ink">1.</span> Di TikTok, buka Pesanan → Untuk Dikirim, urutkan &quot;prioritas pengiriman&quot;.
              </li>
              <li>
                <span className="font-semibold text-ink">2.</span> Centang pesanan teratas yang harus dikirim hari ini, lalu ekspor yang dipilih.
              </li>
              <li>
                <span className="font-semibold text-ink">3.</span> Unggah di sini. Resi yang belum ada ikut diimport; resi yang sudah ada tidak diubah selain batas kirimnya.
              </li>
              <li>
                <span className="font-semibold text-ink">4.</span> Resi itu tampil paling atas di Pesanan dan Packing List Harian, ditandai Prioritas.
              </li>
            </ol>
          </div>
          {isLoading || !data ? (
            <PageSkeleton />
          ) : (
            <Card className="p-4 text-sm">
              <p className="text-xs text-stone-500">Saat ini belum dikirim</p>
              <p className="mt-1">
                <span className="font-semibold text-ink">{formatNumber(data.openLocked)}</span> resi dikunci menurut TikTok
              </p>
              <p>
                <span className="font-semibold text-amber-700">{formatNumber(data.openMismatch)}</span> beda dengan hitungan sistem
              </p>
              <div className="mt-3 flex flex-wrap gap-2">
                <Button asChild variant="secondary" size="sm">
                  <Link href="/orders?range=semua&deadline=mismatch&sort=deadline">Lihat yang beda</Link>
                </Button>
                <Button asChild variant="secondary" size="sm">
                  <Link href="/po-periods">Atur Lama PO</Link>
                </Button>
              </div>
            </Card>
          )}
        </div>
      </div>
    </div>
  );
}

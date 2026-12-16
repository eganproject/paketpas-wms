"use client";

import { useState } from "react";
import { useSession } from "@/components/session";
import { Icons } from "@/components/icons";
import { EditReleaseForm, UploadReleaseForm, formatMb, type ReleaseData } from "@/components/mobile-app/release-forms";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardBody, CardHeader } from "@/components/ui/card";
import { useConfirm } from "@/components/ui/confirm";
import { DataTable, type Column } from "@/components/ui/data-table";
import { EmptyState, ErrorState, PageSkeleton, Skeleton } from "@/components/ui/feedback";
import { PageHeader } from "@/components/ui/page-header";
import { Pagination } from "@/components/ui/pagination";
import { Sheet } from "@/components/ui/sheet";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useAdminPage } from "@/hooks/use-admin-page";
import { useQueryState } from "@/hooks/use-query-state";
import { formatDateTime } from "@/lib/format";
import type { Paginated } from "@/lib/types";

interface MobileAppIndex {
  releases: Paginated<ReleaseData>;
  latest: ReleaseData | null;
  requiredCode: number | null;
  downloadUrl: string;
  pageUrl: string;
  maxUploadMb: number;
  pageQrSvg?: string;
}

export default function MobileAppPage() {
  const { query, get, update, open } = useQueryState();
  const { session } = useSession();
  // mobile-app.* adalah kemampuan platform: hanya admin platform (Gate::before).
  const isPlatformAdmin = Boolean(session?.user.is_platform_admin);
  const { data, isLoading, isFetching, error, refetch } = useAdminPage<MobileAppIndex>("/admin/mobile-app", query);
  const confirm = useConfirm();
  const remove = useAdminAction({ followRedirect: false });
  const setOpen = (id: number | null) => update({ buka: id }, { resetPage: false, replace: false });
  const releases = data?.releases.data ?? [];
  const current = releases.find((r) => String(r.id) === open);

  const destroy = async (release: ReleaseData) => {
    const ok = await confirm({ title: "Hapus versi ini?", description: `APK versi ${release.version_name} dihapus dari server.`, confirmLabel: "Hapus", danger: true });
    if (ok) remove.mutate({ method: "DELETE", path: `/admin/mobile-app/${release.id}` }, { onSuccess: () => (open === String(release.id) ? setOpen(null) : undefined) });
  };

  const columns: Column<ReleaseData>[] = [
    {
      key: "version",
      header: "Versi",
      sortKey: "version",
      primary: true,
      cell: (r) => (
        <div>
          <div className="font-semibold text-ink">{r.version_name}</div>
          <div className="text-xs text-stone-400">Kode {r.version_code}</div>
          {data?.latest?.id === r.id ? (
            <Badge tone="success" className="mt-1">
              Ditawarkan
            </Badge>
          ) : null}
        </div>
      ),
    },
    { key: "notes", header: "Yang baru", hideOnMobile: true, cell: (r) => <span className="block max-w-xs text-xs whitespace-pre-line text-stone-600">{r.notes || "—"}</span> },
    { key: "size", header: "Ukuran", sortKey: "size", align: "right", cell: (r) => <span className="text-sm text-stone-700 tabular-nums">{formatMb(r.file_size)}</span> },
    {
      key: "uploaded",
      header: "Diunggah",
      sortKey: "uploaded",
      cell: (r) => (
        <div className="text-sm text-stone-700">
          {r.created_at ? formatDateTime(r.created_at) : "—"}
          <div className="text-xs text-stone-400">{r.uploader?.name ?? "Otomatis (GitHub)"}</div>
        </div>
      ),
    },
    {
      key: "required",
      header: <span title="Versi wajib: HP dengan versi lebih lama harus memperbarui dulu sebelum bisa memakai aplikasi.">Wajib</span>,
      mobileLabel: "Wajib",
      cell: (r) => (r.is_required ? <Badge tone="warning">Wajib</Badge> : <span className="text-stone-400">—</span>),
    },
    {
      key: "status",
      header: (
        <span title="Hanya versi aktif yang ditawarkan ke HP. Nonaktifkan versi yang bermasalah supaya HP kembali ditawari versi aktif sebelumnya (bila lebih baru dari yang terpasang).">
          Status
        </span>
      ),
      mobileLabel: "Status",
      sortKey: "status",
      cell: (r) => <Badge tone={r.is_active ? "success" : "danger"}>{r.is_active ? "Aktif" : "Nonaktif"}</Badge>,
    },
    {
      key: "actions",
      header: <span className="sr-only">Aksi</span>,
      align: "right",
      hideOnMobile: true,
      cell: (r) => (
        <div className="flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
          {isPlatformAdmin ? (
            <Button variant="ghost" size="icon-sm" aria-label={`Ubah versi ${r.version_name}`} title="Ubah" onClick={() => setOpen(r.id)}>
              <Icons.pencil />
            </Button>
          ) : null}
          <Button asChild variant="ghost" size="icon-sm">
            <a href={`/admin/mobile-app/${r.id}/download`} aria-label={`Unduh APK ${r.version_name}`} title="Unduh APK">
              <Icons.download />
            </a>
          </Button>
          {isPlatformAdmin ? (
            <Button variant="ghost" size="icon-sm" aria-label={`Hapus versi ${r.version_name}`} title="Hapus" onClick={() => destroy(r)}>
              <Icons.trash />
            </Button>
          ) : null}
        </div>
      ),
    },
  ];

  return (
    <div className="space-y-5">
      <PageHeader title="Aplikasi Android" summary="Unggah APK Paketpas Scan versi baru. HP yang sudah terpasang akan ditawari pembaruan saat aplikasinya dibuka." />
      {error ? (
        <Card>
          <ErrorState error={error} onRetry={() => refetch()} />
        </Card>
      ) : isLoading || !data ? (
        <PageSkeleton />
      ) : (
        <>
          <div className="grid gap-5 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)]">
            {isPlatformAdmin ? (
              <Card>
                <CardHeader
                  title="Unggah versi baru"
                  description="Nomor versi dibaca otomatis dari APK. Bila kiriman otomatis GitHub sudah diatur (DEPLOY.md bagian 9), APK baru masuk sendiri dan unggah manual tidak perlu."
                />
                <CardBody>
                  <UploadReleaseForm maxUploadMb={data.maxUploadMb} />
                </CardBody>
              </Card>
            ) : null}
            <div className="space-y-5">
              <LatestCard latest={data.latest} requiredCode={data.requiredCode} />
              <InstallCard data={data} />
            </div>
          </div>

          <Card className="overflow-hidden">
            <DataTable
              rows={releases}
              columns={columns}
              rowKey={(r) => r.id}
              loading={isFetching && !data}
              onRowClick={isPlatformAdmin ? (r) => setOpen(r.id) : undefined}
              activeKey={open ? Number(open) : null}
              sort={get("sort") ? { key: get("sort"), direction: get("dir") === "asc" ? "asc" : "desc" } : { key: "version", direction: "desc" }}
              onSortChange={(s) => update({ sort: s.key, dir: s.direction })}
              caption="Daftar versi APK"
              empty={<EmptyState icon={Icons.phone} title="Belum ada APK yang diunggah" description="Unggah APK Paketpas Scan di atas supaya HP bisa memperbarui aplikasinya dari server ini." />}
            />
            <Pagination meta={data.releases.meta} onPageChange={(page) => update({ page }, { resetPage: false })} label="versi" />
          </Card>

          <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <p className="font-semibold">Perhatian</p>
            <p className="mt-1 text-xs leading-5 text-amber-800">
              Android hanya mau menimpa aplikasi bila APK baru ditandatangani kunci yang sama. Android tetap meminta operator menekan <strong>Perbarui</strong>, dan
              pertama kali meminta izin &quot;Instal aplikasi tidak dikenal&quot;.
            </p>
          </div>
        </>
      )}

      <Sheet
        open={open !== null && isPlatformAdmin}
        onOpenChange={(value) => (!value ? setOpen(null) : undefined)}
        title={current ? `Versi ${current.version_name}` : "Versi APK"}
        breadcrumb={<>Aplikasi Android</>}
        footer={
          current ? (
            <div className="flex flex-wrap justify-end gap-2">
              <Button variant="danger-outline" loading={remove.isPending} onClick={() => destroy(current)}>
                <Icons.trash /> Hapus
              </Button>
              <Button asChild variant="secondary">
                <a href={`/admin/mobile-app/${current.id}/download`}>
                  <Icons.download /> Unduh APK
                </a>
              </Button>
            </div>
          ) : null
        }
      >
        {current ? (
          <div className="space-y-5">
            <dl className="grid grid-cols-2 gap-3 text-sm">
              <div>
                <dt className="text-xs text-stone-500">Kode versi</dt>
                <dd className="font-medium text-ink">{current.version_code}</dd>
              </div>
              <div>
                <dt className="text-xs text-stone-500">Ukuran</dt>
                <dd className="font-medium text-ink">{formatMb(current.file_size)}</dd>
              </div>
              <div>
                <dt className="text-xs text-stone-500">Diunggah</dt>
                <dd className="font-medium text-ink">{current.created_at ? formatDateTime(current.created_at) : "—"}</dd>
              </div>
              <div>
                <dt className="text-xs text-stone-500">Oleh</dt>
                <dd className="font-medium text-ink">{current.uploader?.name ?? "Otomatis (GitHub)"}</dd>
              </div>
            </dl>
            <EditReleaseForm key={`${current.id}:${current.updated_at ?? ""}`} release={current} />
          </div>
        ) : !data ? (
          <div className="space-y-3" aria-busy="true">
            <Skeleton className="h-6 w-1/2" />
            <Skeleton className="h-24" />
          </div>
        ) : (
          <EmptyState title="Versi tidak ditemukan di halaman ini" />
        )}
      </Sheet>
    </div>
  );
}

function LatestCard({ latest, requiredCode }: { latest: ReleaseData | null; requiredCode: number | null }) {
  return (
    <Card>
      <CardBody>
        <h2 className="text-sm font-semibold text-ink">Versi yang ditawarkan ke HP</h2>
        {latest ? (
          <>
            <p className="mt-2 text-2xl font-bold text-ink">{latest.version_name}</p>
            <p className="mt-1 text-xs text-stone-500">
              Kode {latest.version_code} · {formatMb(latest.file_size)} · diunggah {latest.created_at ? formatDateTime(latest.created_at) : "—"}
            </p>
            {requiredCode ? <p className="mt-2 text-xs text-amber-700">HP di bawah kode {requiredCode} wajib memperbarui.</p> : null}
          </>
        ) : (
          <p className="mt-2 text-sm text-stone-500">Belum ada APK aktif. Selama belum ada unggahan, HP memakai rilis dari GitHub (bila ada).</p>
        )}
      </CardBody>
    </Card>
  );
}

function InstallCard({ data }: { data: MobileAppIndex }) {
  const [copied, setCopied] = useState(false);
  const copy = () => {
    void navigator.clipboard?.writeText(data.pageUrl);
    setCopied(true);
    window.setTimeout(() => setCopied(false), 1500);
  };
  return (
    <Card>
      <CardBody>
        <h2 className="text-sm font-semibold text-ink" title="Scan QR ini dengan kamera HP baru (atau buka alamatnya di browser HP), lalu tekan Unduh APK. Tidak perlu login. Setelah terpasang, pembaruan berikutnya lewat aplikasi.">
          Pasang pertama kali
        </h2>
        <p className="mt-1 text-xs text-stone-500">
          Scan QR dengan kamera HP, tekan <b>Unduh APK</b>, lalu pasang berkasnya.
        </p>
        <div className="mt-3 flex flex-col gap-4 sm:flex-row sm:items-start">
          {data.pageQrSvg ? (
            <div className="w-32 shrink-0 overflow-hidden rounded-lg border border-line">
              <img src={`data:image/svg+xml;base64,${data.pageQrSvg}`} alt="QR halaman unduh aplikasi" className="block h-auto w-full" />
            </div>
          ) : null}
          <div className="min-w-0 flex-1 space-y-2">
            <div className="flex items-center gap-2">
              <code className="min-w-0 flex-1 truncate rounded-lg bg-stone-50 px-3 py-2 font-mono text-xs text-stone-800" title={data.pageUrl}>
                {data.pageUrl}
              </code>
              <Button type="button" variant="secondary" size="sm" onClick={copy}>
                <Icons.copy /> <span aria-live="polite">{copied ? "Tersalin" : "Salin"}</span>
              </Button>
            </div>
            <div className="flex flex-wrap gap-2">
              <Button asChild variant="secondary" size="sm">
                <a href={data.pageUrl} target="_blank" rel="noreferrer">
                  <Icons.external /> Buka halaman
                </a>
              </Button>
              {data.latest ? (
                <Button asChild variant="secondary" size="sm">
                  <a href={data.downloadUrl}>
                    <Icons.download /> Unduh APK
                  </a>
                </Button>
              ) : null}
            </div>
          </div>
        </div>
      </CardBody>
    </Card>
  );
}

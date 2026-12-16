"use client";

import { useRef, useState, type FormEvent } from "react";
import { Icons } from "@/components/icons";
import { Button } from "@/components/ui/button";
import { Field } from "@/components/ui/field";
import { Checkbox, Input, Textarea } from "@/components/ui/input";
import { useAdminAction } from "@/hooks/use-admin-action";
import { useForm } from "@/hooks/use-form";
import { toFormData } from "@/lib/api";

export interface ReleaseData {
  id: number;
  version_name: string;
  version_code: number;
  file_size: number;
  notes: string | null;
  is_required: boolean;
  is_active: boolean;
  created_at: string | null;
  updated_at?: string | null;
  uploader?: { id: number; name: string } | null;
}

const MB_FORMAT = new Intl.NumberFormat("id-ID", { minimumFractionDigits: 1, maximumFractionDigits: 1 });

/** Sama dengan number_format($bytes / 1048576, 1, ',', '.') . ' MB'. */
export function formatMb(bytes: number): string {
  return `${MB_FORMAT.format(bytes / 1048576)} MB`;
}

function ErrorText({ message }: { message?: string }) {
  return message ? (
    <p role="alert" className="mt-1 text-xs font-medium text-red-600">
      {message}
    </p>
  ) : null;
}

export function UploadReleaseForm({ maxUploadMb }: { maxUploadMb: number }) {
  const form = useForm({ notes: "", is_required: false });
  const [apk, setApk] = useState<File | null>(null);
  const fileRef = useRef<HTMLInputElement>(null);
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate(
      { method: "POST", path: "/admin/mobile-app", body: toFormData({ apk: apk ?? undefined, notes: form.values.notes, is_required: form.values.is_required }) },
      {
        onSuccess: () => {
          form.reset({ notes: "", is_required: false });
          setApk(null);
          if (fileRef.current) fileRef.current.value = "";
        },
        onError: (e) => form.setErrors(e.errors),
      },
    );
  };
  return (
    <form onSubmit={submit} noValidate className="space-y-4">
      <Field
        label="Berkas APK"
        required
        error={form.error("apk")}
        hint={`Berkas .apk Paketpas Scan. Batas upload server: ${maxUploadMb || "?"} MB. APK harus ditandatangani kunci yang sama dengan versi yang sudah terpasang di HP, kalau tidak Android menolak pembaruannya.`}
      >
        <Input ref={fileRef} type="file" accept=".apk,application/vnd.android.package-archive" onChange={(e) => setApk(e.target.files?.[0] ?? null)} />
      </Field>
      {maxUploadMb && maxUploadMb < 60 ? (
        <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs leading-5 text-amber-800">
          Batas upload server hanya {maxUploadMb} MB, sedangkan APK sekitar 30 MB. Naikkan <code>upload_max_filesize</code> dan <code>post_max_size</code> di php.ini (mis.
          100M), lalu restart server.
        </div>
      ) : null}
      <Field label="Yang baru" hint="Ditampilkan di jendela pembaruan di HP. Opsional." error={form.error("notes")}>
        <Textarea rows={3} maxLength={1000} value={form.values.notes} onChange={(e) => form.set("notes", e.target.value)} placeholder="mis. Scan resi lebih cepat, perbaikan foto absen." />
      </Field>
      <div>
        <Checkbox
          checked={form.values.is_required}
          onChange={(e) => form.set("is_required", e.target.checked)}
          label="Wajib diperbarui"
          description="HP dengan versi lebih lama tidak bisa memakai aplikasi sebelum memasang versi ini."
        />
        <ErrorText message={form.error("is_required")} />
      </div>
      <div className="flex justify-end">
        <Button type="submit" loading={action.isPending}>
          <Icons.upload /> {action.isPending ? "Mengunggah…" : "Unggah APK"}
        </Button>
      </div>
    </form>
  );
}

export function EditReleaseForm({ release }: { release: ReleaseData }) {
  const form = useForm({ notes: release.notes ?? "", is_required: release.is_required, is_active: release.is_active });
  const action = useAdminAction({ followRedirect: false });
  const submit = (event: FormEvent) => {
    event.preventDefault();
    action.mutate({ method: "PUT", path: `/admin/mobile-app/${release.id}`, body: form.values }, { onError: (e) => form.setErrors(e.errors) });
  };
  return (
    <form onSubmit={submit} noValidate className="space-y-4">
      <Field label="Yang baru" error={form.error("notes")}>
        <Textarea rows={3} maxLength={1000} value={form.values.notes} onChange={(e) => form.set("notes", e.target.value)} placeholder="Tanpa catatan" />
      </Field>
      <div>
        <Checkbox
          checked={form.values.is_required}
          onChange={(e) => form.set("is_required", e.target.checked)}
          label="Wajib"
          description="Versi wajib: HP dengan versi lebih lama harus memperbarui dulu sebelum bisa memakai aplikasi."
        />
        <ErrorText message={form.error("is_required")} />
      </div>
      <div>
        <Checkbox
          checked={form.values.is_active}
          onChange={(e) => form.set("is_active", e.target.checked)}
          label="Aktif"
          description="Hanya versi aktif yang ditawarkan ke HP. Nonaktifkan versi yang bermasalah supaya HP kembali ditawari versi aktif sebelumnya (bila lebih baru dari yang terpasang)."
        />
        <ErrorText message={form.error("is_active")} />
      </div>
      <Button type="submit" loading={action.isPending}>
        <Icons.check /> Simpan
      </Button>
    </form>
  );
}

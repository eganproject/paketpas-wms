/**
 * Unggah berkas resi lewat XMLHttpRequest (bukan fetch) supaya kemajuan
 * unggahan bisa ditampilkan, seperti resources/js/import-upload.js.
 * Dipisah ke modul sendiri supaya bisa di-mock di tes.
 */
export interface UploadResult {
  status: number;
  data: { redirect?: string; message?: string; errors?: Record<string, string[]> } | null;
}

export const MAX_IMPORT_MB = 20;
const EXTENSIONS = ["xlsx", "xls", "csv", "txt"];

/** Pemeriksaan ringan sebelum mengunggah; server tetap memeriksa ulang. */
export function checkImportFile(file: File | null | undefined): string {
  if (!file) return "Pilih berkas eksport TikTok Shop lebih dulu.";
  const extension = file.name.split(".").pop()?.toLowerCase() ?? "";
  if (!EXTENSIONS.includes(extension)) {
    return "Berkas harus berakhiran .xlsx, .xls, atau .csv — hasil eksport langsung dari TikTok Shop.";
  }
  if (file.size > MAX_IMPORT_MB * 1024 * 1024) return `Ukuran berkas melebihi ${MAX_IMPORT_MB} MB.`;
  return "";
}

function readCookie(name: string): string | null {
  const match = document.cookie.split("; ").find((row) => row.startsWith(`${name}=`));
  return match ? decodeURIComponent(match.slice(name.length + 1)) : null;
}

export function uploadImportFile(
  file: File,
  handlers: { onProgress?: (percent: number) => void; onUploaded?: () => void } = {},
  path = "/admin/imports",
): Promise<UploadResult> {
  return new Promise((resolve, reject) => {
    const body = new FormData();
    body.append("file", file);

    const xhr = new XMLHttpRequest();
    xhr.open("POST", path);
    xhr.setRequestHeader("Accept", "application/json");
    xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
    xhr.setRequestHeader("X-Paketpas-Client", "next");
    const xsrf = readCookie("XSRF-TOKEN");
    if (xsrf) xhr.setRequestHeader("X-XSRF-TOKEN", xsrf);
    xhr.withCredentials = true;

    xhr.upload.onprogress = (event) => {
      if (event.lengthComputable) handlers.onProgress?.(Math.round((event.loaded / event.total) * 100));
    };
    xhr.upload.onload = () => {
      handlers.onProgress?.(100);
      handlers.onUploaded?.();
    };
    xhr.onload = () => {
      let data: UploadResult["data"] = null;
      try {
        data = JSON.parse(xhr.responseText);
      } catch {
        // Bukan JSON; ditangani pemanggil berdasarkan status.
      }
      resolve({ status: xhr.status, data });
    };
    xhr.onerror = () => reject(new Error("network"));
    xhr.send(body);
  });
}

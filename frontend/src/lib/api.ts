import type { Flash, RedirectResponse, ValidationErrors, ViewResponse } from "./types";

/**
 * Klien HTTP ke Laravel. Semua permintaan memakai sesi login yang sama
 * dengan halaman Blade (cookie), token CSRF dari cookie XSRF-TOKEN, dan
 * header X-Paketpas-Client supaya controller admin menjawab JSON.
 */

export class ApiError extends Error {
  constructor(
    public status: number,
    message: string,
    public errors: ValidationErrors = {},
    public body: unknown = null,
  ) {
    super(message);
    this.name = "ApiError";
  }

  get isValidation() {
    return this.status === 422;
  }

  get isReadOnly() {
    return this.status === 423;
  }
}

const MESSAGES: Record<number, string> = {
  401: "Sesi berakhir. Silakan masuk lagi.",
  403: "Kamu tidak punya akses ke halaman atau tindakan ini.",
  404: "Data tidak ditemukan. Mungkin sudah dihapus.",
  419: "Halaman terlalu lama dibuka. Coba lagi.",
  423: "Langganan sedang hanya-baca. Data bisa dilihat tetapi tidak bisa diubah.",
  429: "Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.",
  500: "Terjadi galat di server. Coba lagi atau hubungi admin.",
};

type Listener = (error: ApiError) => void;
const listeners = new Set<Listener>();

/** Dipakai AppShell: 401 → halaman login, 423 → banner hanya-baca. */
export function onApiError(listener: Listener): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

function readCookie(name: string): string | null {
  if (typeof document === "undefined") return null;
  const match = document.cookie.split("; ").find((row) => row.startsWith(`${name}=`));
  return match ? decodeURIComponent(match.slice(name.length + 1)) : null;
}

export type Query = Record<string, string | number | boolean | null | undefined | Array<string | number>>;

export function buildUrl(path: string, query?: Query | URLSearchParams): string {
  const params = query instanceof URLSearchParams ? new URLSearchParams(query) : new URLSearchParams();
  if (query && !(query instanceof URLSearchParams)) {
    for (const [key, value] of Object.entries(query)) {
      if (value === null || value === undefined || value === "" || value === false) continue;
      if (Array.isArray(value)) {
        value.forEach((v) => params.append(`${key}[]`, String(v)));
      } else {
        params.set(key, value === true ? "1" : String(value));
      }
    }
  }
  const [base, existing] = path.split("?");
  const merged = new URLSearchParams(existing ?? "");
  params.forEach((value, key) => merged.append(key, value));
  const qs = merged.toString();
  return qs ? `${base}?${qs}` : base;
}

async function parse(response: Response): Promise<unknown> {
  const type = response.headers.get("Content-Type") ?? "";
  if (type.includes("application/json")) {
    return response.json();
  }
  const text = await response.text();
  return text;
}

export async function request<T>(method: string, path: string, body?: unknown, retry = true): Promise<T> {
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Paketpas-Client": "next",
    "X-Requested-With": "XMLHttpRequest",
  };
  const xsrf = readCookie("XSRF-TOKEN");
  if (xsrf) headers["X-XSRF-TOKEN"] = xsrf;

  let payload: BodyInit | undefined;
  let httpMethod = method.toUpperCase();

  if (body instanceof FormData) {
    // Laravel tidak membaca berkas pada PUT/PATCH multipart: kirim sebagai POST + _method.
    if (httpMethod !== "GET" && httpMethod !== "POST") {
      body.set("_method", httpMethod);
      httpMethod = "POST";
    }
    payload = body;
  } else if (body !== undefined) {
    headers["Content-Type"] = "application/json";
    payload = JSON.stringify(body);
  }

  const response = await fetch(path, { method: httpMethod, headers, body: payload, credentials: "same-origin" });

  // Token CSRF basi (halaman lama terbuka): ambil cookie baru lalu ulang sekali.
  if (response.status === 419 && retry) {
    await fetch("/admin/frontend/session", { headers, credentials: "same-origin" });
    return request<T>(method, path, body, false);
  }

  const data = await parse(response);

  if (!response.ok) {
    const json = (typeof data === "object" && data !== null ? data : {}) as { message?: string; errors?: ValidationErrors };
    const message =
      response.status === 422
        ? json.message || "Data belum benar."
        : json.message && response.status !== 500 && json.message !== "Server Error"
          ? json.message
          : MESSAGES[response.status] ?? `Permintaan gagal (${response.status}).`;
    const error = new ApiError(response.status, message, json.errors ?? {}, data);
    listeners.forEach((listener) => listener(error));
    throw error;
  }

  return data as T;
}

export function getView<T>(path: string, query?: Query | URLSearchParams): Promise<ViewResponse<T>> {
  return request<ViewResponse<T>>("GET", buildUrl(path, query));
}

export function getJson<T>(path: string, query?: Query | URLSearchParams): Promise<T> {
  return request<T>("GET", buildUrl(path, query));
}

export type ActionResult = Partial<RedirectResponse> & { flash?: Flash } & Record<string, unknown>;

export function send(method: "POST" | "PUT" | "PATCH" | "DELETE", path: string, body?: unknown): Promise<ActionResult> {
  return request<ActionResult>(method, path, body);
}

/** Objek biasa → FormData (untuk unggah berkas). Array jadi key[]; objek jadi key[sub]. */
export function toFormData(values: Record<string, unknown>, form = new FormData(), prefix = ""): FormData {
  for (const [rawKey, value] of Object.entries(values)) {
    const key = prefix ? `${prefix}[${rawKey}]` : rawKey;
    if (value === undefined) continue;
    if (value === null) {
      form.append(key, "");
    } else if (value instanceof Blob) {
      form.append(key, value);
    } else if (Array.isArray(value)) {
      value.forEach((item, index) => {
        if (item instanceof Blob) form.append(`${key}[]`, item);
        else if (typeof item === "object" && item !== null) toFormData(item as Record<string, unknown>, form, `${key}[${index}]`);
        else form.append(`${key}[]`, item === true ? "1" : item === false ? "0" : String(item ?? ""));
      });
    } else if (typeof value === "object") {
      toFormData(value as Record<string, unknown>, form, key);
    } else if (typeof value === "boolean") {
      form.append(key, value ? "1" : "0");
    } else {
      form.append(key, String(value));
    }
  }
  return form;
}

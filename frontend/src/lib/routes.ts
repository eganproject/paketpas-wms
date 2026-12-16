/**
 * Alamat tampilan baru (/app/...) mengikuti alamat halaman Blade (/admin/...).
 *
 * Build statis tidak bisa membuat halaman untuk setiap id, jadi bagian alamat
 * yang berupa id (angka) atau tanggal dipindah ke query `id`:
 *
 *   /admin/products              → /app/products
 *   /admin/products/5            → /app/products/detail?id=5
 *   /admin/products/5/edit       → /app/products/detail/edit?id=5
 *   /admin/orders/po-deadlines/2026-12-01 → /app/orders/po-deadlines/detail?id=2026-12-01
 *
 * Fungsi di sini dipakai untuk tautan, redirect dari Laravel, dan menu.
 */

export const APP_BASE = "/app";
export const ADMIN_BASE = "/admin";

const PARAM_SEGMENT = /^(\d+|\d{4}-\d{2}-\d{2})$/;

/** Halaman Blade yang belum punya pasangan di tampilan baru. */
const BLADE_ONLY: RegExp[] = [
  /\/(export|pdf|template|download|attachment|selfie|photo|surat-jalan|excel|failures|failures\/export)$/,
];

function splitUrl(url: string): { path: string; search: URLSearchParams; hash: string } {
  const parsed = new URL(url, "http://paketpas.local");
  return { path: parsed.pathname.replace(/\/+$/, "") || "/", search: parsed.searchParams, hash: parsed.hash };
}

function withQuery(path: string, search: URLSearchParams, hash = ""): string {
  const query = search.toString();
  return `${path}${query ? `?${query}` : ""}${hash}`;
}

/** True bila alamat ini file/unduhan yang harus dibuka langsung, bukan halaman. */
export function isDownload(adminPath: string): boolean {
  const { path } = splitUrl(adminPath);
  return BLADE_ONLY.some((pattern) => pattern.test(path));
}

/** /admin/... → /app/... (alamat Next.js, termasuk basePath). Null bila bukan halaman admin. */
export function adminToApp(adminUrl: string): string | null {
  const { path, search, hash } = splitUrl(adminUrl);

  if (path !== ADMIN_BASE && !path.startsWith(`${ADMIN_BASE}/`)) {
    return null;
  }
  if (isDownload(path)) {
    return null;
  }

  const segments = path.slice(ADMIN_BASE.length).split("/").filter(Boolean);
  const out: string[] = [];
  let id: string | null = null;

  for (const segment of segments) {
    if (id === null && PARAM_SEGMENT.test(segment)) {
      id = segment;
      out.push("detail");
    } else {
      out.push(segment);
    }
  }

  const params = new URLSearchParams(search);
  if (id !== null) {
    params.set("id", id);
  }

  return withQuery(`${APP_BASE}${out.length ? `/${out.join("/")}` : ""}`, params, hash);
}

/**
 * /app/... (dengan atau tanpa basePath) → /admin/... untuk mengambil data.
 * Kebalikan adminToApp.
 */
export function appToAdmin(appUrl: string): string {
  const { path, search } = splitUrl(appUrl);
  const withoutBase = path === APP_BASE ? "" : path.startsWith(`${APP_BASE}/`) ? path.slice(APP_BASE.length) : path;
  const params = new URLSearchParams(search);
  const id = params.get("id");
  params.delete("id");

  const segments = withoutBase.split("/").filter(Boolean).map((segment) => (segment === "detail" && id !== null ? id : segment));

  return withQuery(`${ADMIN_BASE}${segments.length ? `/${segments.join("/")}` : ""}`, params);
}

/**
 * Href untuk next/link. next/link menambahkan basePath sendiri, jadi "/app"
 * dibuang dari depan.
 */
export function linkHref(adminPathOrApp: string): string {
  const app = adminPathOrApp.startsWith(ADMIN_BASE) ? adminToApp(adminPathOrApp) : adminPathOrApp;
  if (app === null) {
    return adminPathOrApp;
  }
  if (app === APP_BASE) {
    return "/";
  }
  return app.startsWith(`${APP_BASE}/`) || app.startsWith(`${APP_BASE}?`) ? app.slice(APP_BASE.length) || "/" : app;
}

/** Alamat Blade untuk halaman yang sedang dibuka (tombol "Buka tampilan lama"). */
export function bladeUrl(appPathWithBase: string, search: string): string {
  return appToAdmin(`${appPathWithBase}${search ? `?${search.replace(/^\?/, "")}` : ""}`);
}

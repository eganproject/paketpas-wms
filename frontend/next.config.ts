import type { NextConfig } from "next";

/**
 * Tampilan admin dibangun sebagai berkas statis (output: export) sehingga
 * VPS tidak perlu menjalankan proses Node. Laravel menyajikan hasilnya di
 * /app dan semua data diambil dari controller admin yang sama (/admin/...).
 */
const isDev = process.env.NODE_ENV === "development";
const backend = process.env.PAKETPAS_BACKEND ?? "http://127.0.0.1:8000";

const nextConfig: NextConfig = {
  output: isDev ? undefined : "export",
  basePath: "/app",
  // Aset statis (/_next) dilayani langsung web server dari public/frontend-assets.
  // Sengaja bukan public/app: folder bernama sama dengan rute /app membuat
  // Apache/nginx/php -S menganggap /app sebuah direktori dan tidak meneruskannya ke Laravel.
  assetPrefix: isDev ? undefined : "/frontend-assets",
  trailingSlash: false,
  images: { unoptimized: true },
  reactStrictMode: true,
  poweredByHeader: false,
  // Saat pengembangan, permintaan data diteruskan ke Laravel (php artisan serve).
  ...(isDev
    ? {
        async rewrites() {
          return ["/admin/:path*", "/login", "/logout", "/storage/:path*", "/build/:path*", "/profile"].map(
            (source) => ({ source, destination: `${backend}${source}`, basePath: false as const }),
          );
        },
      }
    : {}),
};

export default nextConfig;

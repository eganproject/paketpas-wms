// Menyalin hasil `next build` (folder out/) ke tempat yang dibaca Laravel:
//  - storage/frontend      : semua berkas (HTML, .txt navigasi, aset), dibaca
//                            AppShellController hanya untuk pengguna yang login;
//  - public/frontend-assets/_next : aset statis bernama hash, langsung dilayani
//                            web server (lihat assetPrefix di next.config.ts).
// Berkas lama diganti utuh supaya tidak ada sisa build sebelumnya.
import { cpSync, existsSync, mkdirSync, renameSync, rmSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const here = dirname(fileURLToPath(import.meta.url));
const frontend = resolve(here, "..");
const laravel = resolve(frontend, "..");
const out = join(frontend, "out");

if (!existsSync(join(out, "index.html"))) {
  console.error("out/index.html tidak ada. Jalankan `next build` dulu.");
  process.exit(1);
}

function replaceDir(source, target) {
  const tmp = `${target}.baru`;
  rmSync(tmp, { recursive: true, force: true });
  mkdirSync(dirname(target), { recursive: true });
  cpSync(source, tmp, { recursive: true });
  rmSync(target, { recursive: true, force: true });
  renameSync(tmp, target);
}

replaceDir(out, join(laravel, "storage", "frontend"));
replaceDir(join(out, "_next"), join(laravel, "public", "frontend-assets", "_next"));
// Sisa susunan lama (public/app) bentrok dengan rute /app, jadi dibuang.
rmSync(join(laravel, "public", "app"), { recursive: true, force: true });

console.log("Build disalin ke storage/frontend dan public/frontend-assets/_next.");

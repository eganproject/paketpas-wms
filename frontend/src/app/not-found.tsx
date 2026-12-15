import Link from "next/link";

export default function NotFound() {
  return (
    <div className="flex flex-col items-center py-24 text-center">
      <p className="text-sm font-medium text-brand-600">404</p>
      <h1 className="mt-2 text-2xl font-semibold">Halaman tidak ditemukan</h1>
      <p className="mt-2 max-w-md text-sm text-stone-500">Alamat ini belum ada di tampilan baru. Coba buka dari menu, atau gunakan tampilan lama.</p>
      <Link href="/" className="mt-6 text-sm font-medium underline underline-offset-4">
        Kembali ke Beranda
      </Link>
    </div>
  );
}

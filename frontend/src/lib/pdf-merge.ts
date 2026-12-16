/**
 * Gabung beberapa PDF (label resi) menjadi satu, di peramban. pdf-lib
 * hanya dimuat saat dibutuhkan supaya halaman lain tidak ikut berat.
 */

export function base64ToBytes(base64: string): Uint8Array {
  const binary = atob(base64);
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i++) bytes[i] = binary.charCodeAt(i);
  return bytes;
}

export async function mergePdfs(parts: Uint8Array[]): Promise<Uint8Array> {
  if (parts.length === 0) throw new Error("Tidak ada PDF untuk digabung.");
  if (parts.length === 1) return parts[0];

  const { PDFDocument } = await import("pdf-lib");
  const merged = await PDFDocument.create();
  const docs = await Promise.all(parts.map((bytes) => PDFDocument.load(bytes, { ignoreEncryption: true })));

  for (const doc of docs) {
    const pages = await merged.copyPages(doc, doc.getPageIndices());
    pages.forEach((page) => merged.addPage(page));
  }

  return merged.save();
}

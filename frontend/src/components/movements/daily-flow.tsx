import { formatDate, formatNumber } from "@/lib/format";

export interface DailyFlowPoint {
  day: string;
  incoming: number;
  outgoing: number;
}

/**
 * Grafik batang ganda per hari: masuk (hijau, ke atas) dan keluar (merah, ke
 * bawah) dari garis nol yang sama, supaya hari dengan selisih besar langsung
 * terlihat. Angka lengkapnya tersedia untuk pembaca layar lewat tabel tersembunyi.
 */
export function DailyFlow({ data }: { data: DailyFlowPoint[] }) {
  const max = Math.max(1, ...data.map((d) => Math.max(d.incoming, d.outgoing)));
  const half = 56;

  return (
    <figure>
      <div className="flex items-stretch gap-px overflow-hidden" style={{ height: half * 2 + 1 }} aria-hidden="true">
        {data.map((d) => (
          <div key={d.day} className="group relative flex min-w-0 flex-1 flex-col" title={`${formatDate(d.day)} · masuk +${formatNumber(d.incoming)} · keluar −${formatNumber(d.outgoing)}`}>
            <div className="flex flex-1 items-end justify-center">
              <div className="w-full max-w-4 rounded-t-sm bg-emerald-500/80 group-hover:bg-emerald-600" style={{ height: `${(d.incoming / max) * 100}%` }} />
            </div>
            <div className="h-px bg-stone-200" />
            <div className="flex flex-1 items-start justify-center">
              <div className="w-full max-w-4 rounded-b-sm bg-red-400/80 group-hover:bg-red-500" style={{ height: `${(d.outgoing / max) * 100}%` }} />
            </div>
          </div>
        ))}
      </div>
      <figcaption className="mt-2 flex items-center justify-between gap-3 text-[11px] text-stone-400">
        <span>{formatDate(data[0]?.day)}</span>
        <span className="flex items-center gap-3">
          <span className="inline-flex items-center gap-1">
            <span className="size-2 rounded-sm bg-emerald-500" /> Masuk
          </span>
          <span className="inline-flex items-center gap-1">
            <span className="size-2 rounded-sm bg-red-400" /> Keluar
          </span>
        </span>
        <span>{formatDate(data[data.length - 1]?.day)}</span>
      </figcaption>
      <table className="sr-only">
        <caption>Barang masuk dan keluar per hari</caption>
        <thead>
          <tr>
            <th scope="col">Tanggal</th>
            <th scope="col">Masuk</th>
            <th scope="col">Keluar</th>
          </tr>
        </thead>
        <tbody>
          {data.map((d) => (
            <tr key={d.day}>
              <td>{formatDate(d.day)}</td>
              <td>{d.incoming}</td>
              <td>{d.outgoing}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </figure>
  );
}

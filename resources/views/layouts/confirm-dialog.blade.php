{{--
    Dialog konfirmasi bersama untuk tombol yang mengubah stok, uang, atau akses.

    Pakai dengan atribut pada tombol kirim (atau pada form-nya):
      data-confirm="Judul pertanyaan"
      data-confirm-text="Satu kalimat akibatnya"     (opsional)
      data-confirm-button="Ya, setujui"              (opsional)
      data-confirm-variant="danger"                  (opsional, bawaan primary)

    Dijalankan oleh resources/js/confirm.js. Tampilannya sama dengan
    x-ui.confirm-delete supaya semua pertanyaan konfirmasi terasa seragam.
--}}
<div data-confirm-dialog hidden class="fixed inset-0 z-[70] flex items-end justify-center p-3 sm:items-start sm:p-4 sm:pt-[15vh]" role="dialog" aria-modal="true" aria-labelledby="confirm-dialog-title">
    <div data-confirm-cancel class="fixed inset-0 bg-ink-950/30"></div>

    <div class="relative w-full max-w-md overflow-hidden rounded-xl bg-white shadow-lift">
        <div class="flex items-center justify-between gap-3 px-5 pt-4">
            <h3 id="confirm-dialog-title" data-confirm-title class="text-lg font-semibold text-ink-950"></h3>
            <button type="button" data-confirm-cancel class="btn btn-ghost btn-icon -mr-2 text-ink-500" aria-label="Tutup">
                <x-icon name="close" class="h-4 w-4" />
            </button>
        </div>
        <p data-confirm-text class="px-5 pb-5 pt-2 text-sm text-ink-600"></p>

        <div class="flex flex-col-reverse gap-2 border-t border-ink-100 bg-white px-5 py-3 sm:flex-row sm:justify-end">
            <button type="button" data-confirm-cancel class="btn btn-default">Batal</button>
            <button type="button" data-confirm-ok class="btn btn-primary w-full sm:w-auto"></button>
        </div>
    </div>
</div>

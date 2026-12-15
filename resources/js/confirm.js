/**
 * Konfirmasi sebelum mengirim form yang berdampak besar (mengubah stok,
 * menyetujui dokumen, mengunci akses, menghapus data).
 *
 * Tombol kirim atau form-nya diberi data-confirm="Judul". Kiriman ditahan,
 * dialog bersama (layouts/confirm-dialog) ditampilkan, dan baru dikirim ulang
 * bila pengguna menekan tombol konfirmasi. Didaftarkan pada fase capture agar
 * berjalan sebelum navigasi AJAX di navigation.js.
 */
const VARIANTS = { primary: 'btn-primary', danger: 'btn-danger' };

let pending = null;
let lastFocus = null;

function dialog() {
    return document.querySelector('[data-confirm-dialog]');
}

function close() {
    const el = dialog();
    if (el) el.hidden = true;
    pending = null;
    lastFocus?.focus?.();
}

function open(form, submitter, source) {
    const el = dialog();

    // Tanpa dialog (mis. halaman tamu) pakai konfirmasi bawaan peramban.
    if (!el) {
        return window.confirm(source.dataset.confirm) ? 'native' : false;
    }

    el.querySelector('[data-confirm-title]').textContent = source.dataset.confirm;

    const text = el.querySelector('[data-confirm-text]');
    text.textContent = source.dataset.confirmText || '';
    text.hidden = !source.dataset.confirmText;

    const ok = el.querySelector('[data-confirm-ok]');
    ok.textContent = source.dataset.confirmButton || 'Ya, lanjutkan';
    ok.classList.remove(...Object.values(VARIANTS));
    ok.classList.add(VARIANTS[source.dataset.confirmVariant] || VARIANTS.primary);

    pending = { form, submitter };
    lastFocus = document.activeElement;
    el.hidden = false;
    ok.focus();

    return true;
}

document.addEventListener('submit', (event) => {
    const form = event.target;
    const submitter = event.submitter;

    if (form.dataset.confirmed !== undefined) {
        delete form.dataset.confirmed;
        return;
    }

    const source = submitter?.dataset.confirm ? submitter : form.dataset.confirm ? form : null;
    if (!source) return;

    // Validasi HTML (required, min) tetap berjalan sebelum dialog muncul.
    event.preventDefault();
    event.stopImmediatePropagation();

    const result = open(form, submitter, source);
    if (result === 'native') resubmit(form, submitter);
}, true);

function resubmit(form, submitter) {
    form.dataset.confirmed = '';
    if (submitter && submitter.form === form) {
        form.requestSubmit(submitter);
    } else {
        form.requestSubmit();
    }
}

document.addEventListener('click', (event) => {
    if (!pending) return;

    if (event.target.closest('[data-confirm-ok]')) {
        const { form, submitter } = pending;
        close();
        resubmit(form, submitter);
    } else if (event.target.closest('[data-confirm-cancel]')) {
        close();
    }
});

document.addEventListener('keydown', (event) => {
    if (pending && event.key === 'Escape') close();
});

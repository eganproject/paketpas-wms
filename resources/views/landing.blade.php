@php
    // Ikon garis sederhana (24×24, stroke).
    $icons = [
        'upload' => '<path d="M12 15V4m0 0-4 4m4-4 4 4"/><path d="M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/>',
        'scan' => '<path d="M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2"/><path d="M7 12h10"/>',
        'truck' => '<path d="M3 6h11v10H3z"/><path d="M14 9h4l3 3v4h-7"/><circle cx="7" cy="18" r="1.8"/><circle cx="17" cy="18" r="1.8"/>',
        'box' => '<path d="m21 8-9-5-9 5 9 5 9-5Z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/>',
        'clipboard' => '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V3h6v1"/><path d="m9 13 2 2 4-4"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'qr' => '<rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="4" y="14" width="6" height="6" rx="1"/><path d="M14 14h2v2h-2zM18 18h2v2h-2zM14 18h2M18 14h2"/>',
        'user' => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'shield' => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6l-8-3Z"/><path d="m9 12 2 2 4-4"/>',
        'return' => '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>',
        'plug' => '<path d="M9 2v6M15 2v6"/><path d="M6 8h12v4a6 6 0 0 1-12 0V8Z"/><path d="M12 18v4"/>',
        'check' => '<path d="m5 12 5 5L20 7"/>',
        'arrow' => '<path d="M5 12h14m-6-6 6 6-6 6"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'cart' => '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M3 4h2l2.4 11.2a1.5 1.5 0 0 0 1.5 1.3h8.6a1.5 1.5 0 0 0 1.5-1.2L21 8H6"/>',
        'code' => '<path d="m8 8-4 4 4 4M16 8l4 4-4 4M14 5l-4 14"/>',
        'external' => '<path d="M14 4h6v6M20 4l-9 9"/><path d="M18 14v4a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4"/>',
        'layers' => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/>',
        'warehouse' => '<path d="M3 21V9l9-5 9 5v12"/><path d="M7 21v-8h10v8M7 17h10"/>',
        'route' => '<circle cx="6" cy="19" r="2"/><circle cx="18" cy="5" r="2"/><path d="M8 19h7a3 3 0 0 0 0-6H9a3 3 0 0 1 0-6h7"/>',
        'chart' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'coin' => '<circle cx="12" cy="12" r="8"/><path d="M14.5 9.5c-.5-1-1.4-1.5-2.5-1.5-1.5 0-2.5.8-2.5 2s1 1.7 2.5 2 2.5.8 2.5 2-1 2-2.5 2c-1.2 0-2.1-.6-2.5-1.5M12 6.5V8M12 16v1.5"/>',
        'sync' => '<path d="M20 11a8 8 0 0 0-14.6-4.5L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.6 4.5L20 16"/><path d="M20 20v-4h-4"/>',
        'printer' => '<path d="M7 9V3h10v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M7 14h10v7H7z"/>',
        'bell' => '<path d="M6 16V11a6 6 0 1 1 12 0v5l2 2H4l2-2Z"/><path d="M10 21h4"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/>',
        'tool' => '<path d="M14.7 6.3a4 4 0 0 0 5 5L22 14l-8 8-2.3-2.3a4 4 0 0 0-5-5L4 12l8-8 2.7 2.3Z"/>',
        'people' => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6.5 6.5 0 0 1 3.5 6"/>',
        'scale' => '<path d="M12 3v18M5 21h14"/><path d="m5 7 7-2 7 2"/><path d="m2 14 3-7 3 7a3 3 0 0 1-6 0ZM16 14l3-7 3 7a3 3 0 0 1-6 0Z"/>',
        'spark' => '<path d="M12 3v4M12 17v4M3 12h4M17 12h4M6 6l2.5 2.5M15.5 15.5 18 18M6 18l2.5-2.5M15.5 8.5 18 6"/>',
    ];
    $icon = fn (string $name, string $class = 'h-5 w-5') => '<svg class="'.$class.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$icons[$name].'</svg>';

    $ctaAttributes = $contactIsExternal ? 'target="_blank" rel="noopener"' : '';
    $img = fn (string $file) => asset('images/landing/'.$file);

    // Pita berjalan di bawah hero: janji-janji singkat berima "-as".
    $ticker = ['Pesanan Shopee & TikTok masuk sendiri', 'Label massal sekali cetak', 'Packing tanpa was-was', 'Stok per gudang selalu pas', 'Retur & klaim beres tuntas', 'Dana cair tercocokkan jelas', 'Laba per pesanan terbaca jelas', 'Bisnis naik kelas'];

    // Babak presentasi. Setiap babak: judul berima, poin manfaat, dan screenshot asli aplikasi.
    $chapters = [
        [
            'id' => 'babak-pesanan', 'no' => '01', 'tag' => 'Pesanan masuk',
            'title' => 'Pesanan masuk, langsung tertata jelas.',
            'lead' => 'Hubungkan toko Shopee dan TikTok Shop, pesanannya masuk sendiri lengkap dengan resi dan batas kirim dari marketplace. Atur kirim dan cetak label sekaligus banyak, jadi satu file PDF siap print.',
            'points' => ['Atur kirim massal dan cetak label massal dalam satu PDF', 'Prioritas jelas: lewat batas kirim, kirim hari ini, tunggu stok', 'SKU toko yang belum terhubung ke barang Paketpas langsung ketahuan, dua arah'],
            'web' => ['web-orders.webp', 'paketpas.tech/app/orders', 'Halaman Pesanan: setiap resi dengan posisinya di gudang'],
            'phones' => [],
        ],
        [
            'id' => 'babak-kemas', 'no' => '02', 'tag' => 'QC kemas',
            'title' => 'Scan dulu baru kemas, salah kirim pun lepas.',
            'lead' => 'Barang diambil dengan rute rak yang urut, lalu di meja packing resi dan setiap barang di-scan. Barang yang salah langsung ditolak, dan paket baru dianggap lengkap kalau semua barangnya sudah cocok.',
            'points' => ['Picking gelombang: banyak pesanan diambil sekali jalan, lalu disortir per slot', 'Saran rak dan batch yang diambil (FIFO, FEFO, atau LIFO)', 'Bisa dari komputer dengan scanner, atau dari HP dengan kamera'],
            'web' => ['web-qc.webp', 'paketpas.tech/app/outbounds/marketplace', 'QC Kemas: barang pertama sudah cocok, tinggal dua unit lagi'],
            'phones' => [['app-lengkap.webp', 'Aplikasi Android: paket lengkap, lanjut resi berikutnya']],
        ],
        [
            'id' => 'babak-serah', 'no' => '03', 'tag' => 'Serah terima kurir',
            'title' => 'Paket diserahkan, buktinya tetap jelas.',
            'lead' => 'Setiap paket yang diambil kurir di-scan dulu. Tidak ada lagi perdebatan "sudah diambil atau belum", karena semuanya tercatat jam dan petugasnya.',
            'points' => ['Antrean paket siap kirim per ekspedisi', 'Paket yang belum selesai QC tidak bisa ikut terkirim', 'Stok berkurang otomatis dan ikut tersinkron ke toko'],
            'web' => ['web-handover.webp', 'paketpas.tech/app/outbounds/handover', 'Serah Terima Paket: antrean paket yang lolos QC'],
            'phones' => [['app-serah-terima.webp', 'Serah terima dari HP, dengan riwayat sesi']],
        ],
        [
            'id' => 'babak-hp', 'no' => '04', 'tag' => 'Aplikasi Android',
            'title' => 'Gudang di genggaman, kerja makin tangkas.',
            'lead' => 'Tim gudang tidak perlu duduk di depan komputer. Aplikasi Paketpas Scan mengubah HP Android biasa jadi alat kerja: target hari ini, scan kemas, serah terima, sampai rincian tiap resi.',
            'points' => ['Beranda dengan target kirim hari ini dan yang lewat batas', 'Scan kemas, serah terima, ambil barang per rak, dan absen dari HP', 'Pembaruan aplikasi langsung dari server sendiri'],
            'web' => null,
            'phones' => [['app-beranda.webp', 'Beranda: target kirim hari ini'], ['app-pesanan.webp', 'Pesanan prioritas'], ['app-rincian.webp', 'Rincian resi dan isi paket']],
        ],
        [
            'id' => 'babak-stok', 'no' => '05', 'tag' => 'Stok & restock',
            'title' => 'Stok terbaca jelas, restock tak kebablasan.',
            'lead' => 'Setiap barang masuk, keluar, retur, dan koreksi tercatat per gudang. Paketpas membaca laju jual tiap barang, memperkirakan kapan stok habis, lalu menyiapkan draf PO ke pemasok. Barang yang lama tidak laku pun ikut ditandai.',
            'points' => ['Perkiraan tanggal habis dan saran jumlah pesan, sekali klik jadi draf PO', 'Stok terikat pesanan dihitung dan disinkron balik ke toko, jadi tidak oversell', 'Barang masuk per koli dengan QR, stok rusak masuk karantina'],
            'web' => ['web-restock.webp', 'paketpas.tech/app/reports/forecast', 'Prediksi Stok: kapan barang habis dan berapa yang perlu dipesan'],
            'web2' => ['web-products.webp', 'Master barang dengan foto, stok, dan status'],
            'phones' => [],
        ],
        [
            'id' => 'babak-laporan', 'no' => '06', 'tag' => 'Untuk pemilik',
            'title' => 'Laporan ringkas, keputusan pun tegas.',
            'lead' => 'Buka satu halaman dan langsung tahu omzet, laba per pesanan dan per SKU, beban tiap ekspedisi, sampai dana marketplace yang belum cair. Ringkasan kemarin pun bisa dikirim ke email tiap pagi.',
            'points' => ['Laba per pesanan setelah biaya marketplace, voucher, dan HPP', 'Rekonsiliasi dana cair Shopee dan TikTok Shop dengan pesanan', 'Semua laporan bisa diekspor ke Excel'],
            'web' => ['web-owner.webp', 'paketpas.tech/app/reports/ringkasan-bisnis', 'Ringkasan Bisnis: omzet dan pesanan per hari'],
            'web2' => ['web-profit.webp', 'Laba per pesanan setelah potongan marketplace dan HPP'],
            'phones' => [],
        ],
    ];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Paketpas — Paket pas, pembeli puas, bisnis naik kelas</title>
    <meta name="description" content="Paketpas adalah WMS untuk seller Shopee dan TikTok Shop: pesanan dari toko yang terhubung, label massal, packing dengan scan, serah terima kurir, retur, stok per gudang, laba per pesanan, dan modul tambahan sesuai kebutuhan.">
    <meta name="theme-color" content="#111827">

    <meta property="og:title" content="Paketpas — Paket pas, pembeli puas, bisnis naik kelas">
    <meta property="og:description" content="WMS untuk seller marketplace. Dari pesanan masuk sampai paket di tangan kurir, semuanya tercatat jelas dan dicek scan.">
    <meta property="og:image" content="{{ $img('web-dashboard.webp') }}">
    <meta property="og:type" content="website">

    <link rel="icon" href="{{ asset('favicon-32x32.png') }}" type="image/png" sizes="32x32">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">

    {{-- Tanpa JavaScript, semua konten langsung tampil; animasi muncul hanya bila skrip jalan. --}}
    <script>document.documentElement.classList.add('js');</script>
    @vite(['resources/css/landing.css', 'resources/js/landing.js'])
</head>
<body class="bg-[#FBF8EF] font-sans text-[16px] leading-relaxed text-night antialiased">

{{-- Bilah kemajuan baca di paling atas, seperti penanda slide presentasi. --}}
<div class="fixed inset-x-0 top-0 z-50 h-[3px]" aria-hidden="true"><div data-progress class="h-full w-0 bg-brand-500"></div></div>

{{-- ===================== Navigasi ===================== --}}
<header data-header class="lp-header sticky top-0 z-40 border-b border-transparent bg-[#FBF8EF]/85 backdrop-blur">
    <nav class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-4 px-4 sm:px-6" aria-label="Utama">
        <a href="{{ route('landing') }}" class="flex shrink-0 items-center" aria-label="Paketpas, ke halaman depan">
            <x-application-logo class="h-8 w-auto" />
        </a>
        <div class="hidden items-center gap-7 text-[15px] font-medium text-night/70 lg:flex">
            <a href="#presentasi" class="lp-link hover:text-night">Tur aplikasi</a>
            <a href="#modul" class="lp-link hover:text-night">Modul</a>
            <a href="#harga" class="lp-link hover:text-night">Harga</a>
            @if ($pos)<a href="#santap-pos" class="lp-link hover:text-night">Santap POS</a>@endif
            <a href="#jasa" class="lp-link hover:text-night">Jasa development</a>
            <a href="#tanya" class="lp-link hover:text-night">Tanya jawab</a>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('login') }}" class="hidden rounded-[10px] px-4 py-2.5 text-[15px] font-medium text-night/80 hover:bg-night/5 hover:text-night sm:inline-flex">Masuk</a>
            <a href="{{ $contactUrl }}" {!! $ctaAttributes !!} class="lp-btn inline-flex items-center gap-2 rounded-[10px] bg-night px-4 py-2.5 text-[15px] font-semibold text-white hover:bg-black">
                Coba Paketpas
            </a>
        </div>
    </nav>
</header>

<main>

{{-- ===================== Hero ===================== --}}
<section class="relative overflow-hidden">
    <div data-parallax="0.35" class="lp-grid pointer-events-none absolute inset-x-0 -top-20 h-[900px]" aria-hidden="true"></div>
    <div class="lp-blob pointer-events-none absolute -left-32 top-24 h-80 w-80 rounded-full bg-brand-200/50 blur-3xl" aria-hidden="true"></div>
    <div class="relative mx-auto max-w-6xl px-4 pt-14 text-center sm:px-6 lg:pt-20">
        <p data-reveal class="inline-flex items-center gap-2 rounded-full border border-night/10 bg-white px-3 py-1 text-[13px] font-medium text-night/70">
            <span class="lp-ping relative flex h-2 w-2"><span class="absolute inline-flex h-full w-full rounded-full bg-brand-400"></span><span class="relative inline-flex h-2 w-2 rounded-full bg-brand-500"></span></span>
            WMS untuk seller Shopee &amp; TikTok Shop · web &amp; Android
        </p>
        <h1 class="mx-auto mt-6 max-w-4xl font-display text-[40px] font-bold leading-[1.08] tracking-[-0.03em] sm:text-[64px]">
            <span data-reveal style="--d: 80ms" class="inline-block">Paket keluar pas.</span>
            <span data-reveal style="--d: 200ms" class="inline-block">Stok tercatat jelas.</span>
            <span data-reveal style="--d: 320ms" class="relative inline-block">
                <span class="relative z-10">Bisnis naik kelas.</span>
                <span class="lp-highlight absolute inset-x-0 bottom-1 z-0 h-4 rounded-sm bg-brand-400/70 sm:bottom-2" aria-hidden="true"></span>
            </span>
        </h1>
        <p data-reveal style="--d: 440ms" class="mx-auto mt-6 max-w-2xl text-[18px] text-night/70">
            Paketpas merapikan gudang online shop kamu, dari pesanan masuk, label massal, packing yang dicek dengan scan,
            sampai paket diserahkan ke kurir dan dananya cair. Mulai dari inti WMS, lalu tambah modul saat bisnis tumbuh.
        </p>
        <div data-reveal style="--d: 560ms" class="mt-8 flex flex-col justify-center gap-3 sm:flex-row">
            <a href="{{ $contactUrl }}" {!! $ctaAttributes !!} class="lp-btn group inline-flex items-center justify-center gap-2 rounded-[12px] bg-night px-6 py-3.5 text-[16px] font-semibold text-white hover:bg-black">
                {{ $contactName ? 'Minta demo via WhatsApp' : 'Lihat demo untuk toko saya' }} <span class="transition-transform group-hover:translate-x-1">{!! $icon('arrow', 'h-4 w-4') !!}</span>
            </a>
            <a href="#presentasi" class="lp-btn inline-flex items-center justify-center rounded-[12px] border border-night/15 bg-white px-6 py-3.5 text-[16px] font-semibold text-night hover:border-night/30">
                Ikuti tur aplikasinya
            </a>
        </div>

        {{-- Panggung hero: layar web asli + HP asli, dengan lapisan paralaks. --}}
        <div data-reveal="zoom" style="--d: 300ms" class="lp-stage relative mx-auto mt-14 max-w-5xl pb-12 sm:pb-24">
            <div class="lp-blob lp-blob--slow absolute -right-10 top-10 h-72 w-72 rounded-full bg-brand-300/40 blur-3xl" aria-hidden="true"></div>
            <div data-tilt-in class="lp-tilt-in relative mx-auto sm:mr-[110px] lg:mr-[150px]">
                <figure class="lp-browser relative">
                    <div class="lp-browser-bar"><span></span><span></span><span></span><em>paketpas.tech/app</em></div>
                    <img src="{{ $img('web-dashboard.webp') }}" width="1600" height="1000" alt="Beranda panel web Paketpas: ringkasan stok, pesanan belum QC, dan pergerakan stok terbaru" class="block w-full">
                </figure>
            </div>
            <div data-parallax="0.18" class="absolute bottom-0 right-0 w-[24%] max-w-[220px] sm:w-[25%]">
                <figure class="lp-phone lp-float">
                    <img src="{{ $img('app-beranda.webp') }}" width="540" height="1200" alt="Aplikasi Android Paketpas Scan: beranda dengan target kirim hari ini">
                </figure>
            </div>

            {{-- Kartu kecil yang melayang di depan layar, bergerak beda kecepatan saat digulir. --}}
            @foreach ([
                ['printer', 'Label massal', '1 PDF siap print', 'left-[-2%] top-[14%]', '-0.22'],
                ['warehouse', 'Stok per gudang', 'Jakarta · Bandung', 'left-[-4%] top-[58%]', '0.12'],
                ['qr', 'Koli KL-2612-000041', 'Diterima utuh', 'left-[34%] bottom-[-2%]', '0.1'],
                ['coin', 'Laba pesanan', 'Setelah biaya toko', 'right-[-3%] top-[30%]', '-0.3'],
            ] as $k => [$ic, $t, $sub, $place, $speed])
                <div data-parallax="{{ $speed }}" class="pointer-events-none absolute {{ $place }} hidden sm:block" aria-hidden="true">
                    <div class="lp-chip lp-float {{ $k % 2 ? 'lp-float--alt' : '' }} flex items-center gap-3 rounded-[14px] px-3.5 py-2.5 text-left">
                        <span class="flex h-9 w-9 items-center justify-center rounded-[10px] bg-night text-brand-400">{!! $icon($ic, 'h-[18px] w-[18px]') !!}</span>
                        <span class="leading-tight"><span class="block text-[13px] font-semibold text-night">{{ $t }}</span><span class="text-[12px] text-night/55">{{ $sub }}</span></span>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</section>

{{-- ===================== Pita berjalan ===================== --}}
<div class="overflow-hidden border-y border-night/10 bg-night py-4 text-white" aria-hidden="true">
    <div class="lp-marquee flex w-max gap-10">
        @foreach ([1, 2] as $copy)
            @foreach ($ticker as $t)
                <span class="flex items-center gap-10 whitespace-nowrap font-display text-[18px] font-semibold">
                    {{ $t }} <span class="text-brand-400">{!! $icon('spark', 'h-4 w-4') !!}</span>
                </span>
            @endforeach
        @endforeach
    </div>
</div>

{{-- ===================== Masalah (empati) ===================== --}}
<section id="masalah" class="bg-white py-20 lg:py-28">
    <div class="mx-auto max-w-6xl px-4 sm:px-6">
        <div class="max-w-2xl">
            <p data-reveal class="text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-700">Sebelum kita mulai, kenal rasanya?</p>
            <h2 data-reveal style="--d: 100ms" class="mt-3 font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[40px]">
                Jualan makin deras, tapi gudang bikin cemas.
            </h2>
            <p data-reveal style="--d: 200ms" class="mt-4 text-[17px] text-night/65">
                Di awal, semua masih bisa dicatat di kepala dan di spreadsheet. Begitu pesanan naik, celah-celah kecil mulai terasa jelas.
            </p>
        </div>

        <div class="mt-12 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ([
                ['Jam sembilan malam, resi belum tuntas', 'Satu per satu dicentang di kertas, sambil berharap tidak ada yang terlewat sebelum kurir datang besok pagi.'],
                ['“Kak, warnanya kok beda?” Bikin lemas', 'Satu barang salah ambil berujung retur, ongkir hangus, dan bintang yang turun. Padahal timnya sudah teliti.'],
                ['Di toko masih ada, di rak sudah lepas', 'Pesanan masuk untuk barang yang ternyata kosong. Ujung-ujungnya dibatalkan dan reputasi toko ikut kena.'],
                ['Paket hilang, buktinya tidak jelas', 'Kurir bilang sudah diambil semua, gudang bilang sudah diserahkan semua. Tidak ada catatan yang bisa dicocokkan.'],
                ['Retur menumpuk, tak kunjung beres', 'Mana yang sudah dicek, mana yang rusak, mana yang bisa dijual lagi, tidak ada yang benar-benar tahu.'],
                ['Semua harus tanya ke kamu, tak pernah bebas', 'Stok berapa, pesanan mana yang telat, siapa yang packing tadi. Kamu jadi tidak bisa jauh dari gudang.'],
            ] as $i => [$title, $body])
                <div data-reveal style="--d: {{ ($i % 3) * 100 }}ms" class="lp-card rounded-[16px] border border-night/10 bg-[#FBF8EF] p-6">
                    <h3 class="font-display text-[18px] font-semibold leading-snug">{{ $title }}</h3>
                    <p class="mt-2 text-[15px] text-night/65">{{ $body }}</p>
                </div>
            @endforeach
        </div>

        <div data-reveal="zoom" class="relative mt-12 overflow-hidden rounded-[20px] bg-night p-8 text-white sm:p-10">
            <div class="lp-blob absolute -right-16 -top-16 h-56 w-56 rounded-full bg-brand-500/20 blur-3xl" aria-hidden="true"></div>
            <div class="relative grid items-center gap-6 lg:grid-cols-[1fr_auto]">
                <p class="font-display text-[22px] font-semibold leading-snug sm:text-[26px]">
                    Ini bukan karena timmu kurang cerdas.<br class="hidden sm:block">
                    <span class="text-brand-400">Gudang yang tumbuh cepat butuh sistem yang tegas, bukan begadang tanpa batas.</span>
                </p>
                <a href="#presentasi" class="lp-btn group inline-flex items-center justify-center gap-2 rounded-[12px] bg-brand-500 px-6 py-3.5 font-semibold text-night hover:bg-brand-400">
                    Lihat Paketpas bekerja <span class="transition-transform group-hover:translate-x-1">{!! $icon('arrow', 'h-4 w-4') !!}</span>
                </a>
            </div>
        </div>
    </div>
</section>

{{-- ===================== Alur ujung ke ujung (pita paralaks) ===================== --}}
<section id="alur" class="lp-flow relative overflow-hidden bg-night py-24 text-white lg:py-32">
    {{-- Tulisan raksasa di latar yang bergeser mendatar saat digulir. --}}
    <div class="pointer-events-none absolute inset-x-0 top-10 select-none" aria-hidden="true">
        <p data-parallax-x="-0.5" class="lp-outline whitespace-nowrap font-display text-[120px] font-bold leading-none tracking-[-0.04em] sm:text-[200px]">Pesanan · Ambil · Kemas · Label · Kirim · Dana cair ·</p>
    </div>
    <div class="pointer-events-none absolute inset-x-0 bottom-8 select-none" aria-hidden="true">
        <p data-parallax-x="0.4" class="lp-outline lp-outline--amber -ml-[40%] whitespace-nowrap font-display text-[120px] font-bold leading-none tracking-[-0.04em] sm:text-[200px]">Stok pas · Pembeli puas · Naik kelas ·</p>
    </div>
    <div data-parallax="-0.15" class="lp-blob pointer-events-none absolute -left-24 top-1/3 h-96 w-96 rounded-full bg-brand-500/20 blur-3xl" aria-hidden="true"></div>

    <div class="relative mx-auto max-w-6xl px-4 sm:px-6">
        <div class="mx-auto max-w-2xl text-center">
            <p data-reveal class="text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-400">Satu alur, ujung ke ujung</p>
            <h2 data-reveal style="--d: 100ms" class="mt-3 font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[44px]">
                Dari pesanan masuk sampai dana cair, semuanya nyambung dan jelas.
            </h2>
            <p data-reveal style="--d: 200ms" class="mt-4 text-[17px] text-white/65">
                Tidak ada lagi lompat antara spreadsheet, aplikasi seller, dan grup WhatsApp. Setiap langkah meninggalkan jejak yang bisa dicek.
            </p>
        </div>

        <ol class="mt-14 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ([
                ['plug', 'Pesanan masuk sendiri', 'Toko Shopee dan TikTok Shop terhubung. Pesanan, resi, dan batas kirim tertarik otomatis.'],
                ['route', 'Ambil sekali jalan', 'Picking gelombang dengan rute rak yang urut, scan verifikasi supaya tidak salah ambil.'],
                ['scan', 'Kemas dengan scan', 'Setiap barang dicocokkan dengan resi. Salah ambil tertahan di meja packing.'],
                ['printer', 'Label massal', 'Atur kirim dan cetak label puluhan resi sekaligus dalam satu PDF.'],
                ['truck', 'Serah terima kurir', 'Paket di-scan saat diambil kurir. Stok berkurang dan tersinkron ke toko.'],
                ['coin', 'Dana cair dicocokkan', 'Pencairan marketplace dicocokkan per pesanan, selisih dan klaim ketahuan.'],
            ] as $k => [$ic, $t, $b])
                <li data-reveal style="--d: {{ ($k % 3) * 110 }}ms" class="lp-glass group relative rounded-[18px] p-6">
                    <div class="flex items-center justify-between">
                        <span class="flex h-11 w-11 items-center justify-center rounded-[12px] bg-brand-500 text-night transition-transform group-hover:-rotate-6">{!! $icon($ic, 'h-5 w-5') !!}</span>
                        <span class="font-display text-[40px] font-bold leading-none text-white/10">0{{ $k + 1 }}</span>
                    </div>
                    <h3 class="mt-5 font-display text-[19px] font-semibold">{{ $t }}</h3>
                    <p class="mt-2 text-[15px] text-white/65">{{ $b }}</p>
                </li>
            @endforeach
        </ol>
    </div>
</section>

{{-- ===================== Presentasi: tur aplikasi per babak ===================== --}}
<section id="presentasi" class="relative py-20 lg:py-28">
    {{-- Penunjuk babak di sisi kiri (layar lebar), aktif mengikuti babak yang sedang dibaca. --}}
    <nav class="lp-chapters pointer-events-auto fixed left-6 top-1/2 z-30 hidden -translate-y-1/2 flex-col gap-3 2xl:flex" aria-label="Babak tur aplikasi" data-chapter-nav>
        @foreach ($chapters as $c)
            <a href="#{{ $c['id'] }}" data-chapter-link="{{ $c['id'] }}" class="group flex items-center gap-3 text-[13px] font-semibold text-night/35 hover:text-night">
                <span class="lp-chapter-dot h-2 w-2 rounded-full bg-night/20 transition-all"></span>
                <span class="opacity-0 transition-opacity group-hover:opacity-100">{{ $c['no'] }} · {{ $c['tag'] }}</span>
            </a>
        @endforeach
    </nav>

    <div class="mx-auto max-w-6xl px-4 sm:px-6">
        <div class="mx-auto max-w-2xl text-center">
            <p data-reveal class="text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-700">Tur aplikasi · 6 babak</p>
            <h2 data-reveal style="--d: 100ms" class="mt-3 font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[44px]">
                Izinkan Paketpas memperkenalkan diri, satu babak demi satu babak yang jelas.
            </h2>
            <p data-reveal style="--d: 200ms" class="mt-4 text-[17px] text-night/65">
                Semua gambar di bawah ini adalah layar asli Paketpas, versi web dan aplikasi Android, diisi data contoh.
                Ikuti perjalanan satu pesanan dari masuk sampai jadi laporan.
            </p>
        </div>

        <div class="mt-16 space-y-28 lg:mt-24 lg:space-y-36">
            @foreach ($chapters as $i => $c)
                @php $flip = $i % 2 === 1; @endphp
                <article id="{{ $c['id'] }}" data-chapter="{{ $c['id'] }}" class="grid items-center gap-10 lg:grid-cols-12 lg:gap-14">
                    {{-- Teks babak --}}
                    <div class="lg:col-span-5 {{ $flip ? 'lg:order-2' : '' }}">
                        <div data-reveal class="flex items-center gap-3">
                            <span class="font-display text-[56px] font-bold leading-none text-brand-500">{{ $c['no'] }}</span>
                            <span class="rounded-full bg-night px-3 py-1 text-[12px] font-semibold uppercase tracking-[0.1em] text-white">{{ $c['tag'] }}</span>
                        </div>
                        <h3 data-reveal style="--d: 100ms" class="mt-5 font-display text-[28px] font-bold leading-tight tracking-[-0.02em] sm:text-[36px]">{{ $c['title'] }}</h3>
                        <p data-reveal style="--d: 200ms" class="mt-4 text-[17px] text-night/65">{{ $c['lead'] }}</p>
                        <ul class="mt-6 space-y-3">
                            @foreach ($c['points'] as $k => $pt)
                                <li data-reveal style="--d: {{ 280 + $k * 90 }}ms" class="flex gap-3 text-[15px]">
                                    <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-100 text-brand-800">{!! $icon('check', 'h-4 w-4') !!}</span>
                                    {{ $pt }}
                                </li>
                            @endforeach
                        </ul>
                    </div>

                    {{-- Panggung screenshot --}}
                    <div data-parallax="{{ $flip ? '0.06' : '-0.06' }}" class="relative lg:col-span-7 {{ $flip ? 'lg:order-1' : '' }}">
                        <div class="lp-blob absolute {{ $flip ? '-left-10' : '-right-10' }} top-6 h-64 w-64 rounded-full bg-brand-300/30 blur-3xl" aria-hidden="true"></div>

                        @if ($c['web'])
                            @php
                                $overlay = $c['phones'][0] ?? null;
                                $gap = ($overlay || ! empty($c['web2'])) ? ($flip ? 'sm:ml-[110px]' : 'sm:mr-[110px]') : '';
                            @endphp
                            <p data-reveal class="mb-3 flex items-center gap-2 text-[13px] text-night/50 {{ $flip ? 'sm:justify-end' : '' }}">
                                <span class="h-1.5 w-1.5 rounded-full bg-brand-500"></span>{{ $c['web'][2] }}
                            </p>
                            <div class="relative sm:pb-16">
                                <figure data-reveal="{{ $flip ? 'left' : 'right' }}" style="--d: 150ms" class="lp-browser lp-tilt relative {{ $gap }}">
                                    <div class="lp-browser-bar"><span></span><span></span><span></span><em>{{ $c['web'][1] }}</em></div>
                                    <img src="{{ $img($c['web'][0]) }}" width="1600" height="1000" loading="lazy" alt="{{ $c['web'][2] }}" class="block w-full">
                                </figure>

                                @if ($overlay)
                                    <figure data-reveal="zoom" style="--d: 400ms" class="lp-phone lp-float mx-auto mt-6 w-[46%] max-w-[200px] sm:absolute sm:bottom-0 sm:mt-0 sm:w-[160px] {{ $flip ? 'sm:left-0' : 'sm:right-0' }}">
                                        <img src="{{ $img($overlay[0]) }}" width="540" height="1200" loading="lazy" alt="{{ $overlay[1] }}">
                                    </figure>
                                @elseif (! empty($c['web2']))
                                    <figure data-reveal="zoom" style="--d: 400ms" class="lp-browser lp-float absolute bottom-0 hidden w-[46%] sm:block {{ $flip ? 'sm:left-0' : 'sm:right-0' }}">
                                        <div class="lp-browser-bar"><span></span><span></span><span></span></div>
                                        <img src="{{ $img($c['web2'][0]) }}" width="1600" height="1000" loading="lazy" alt="{{ $c['web2'][1] }}" class="block w-full">
                                    </figure>
                                @endif
                            </div>
                        @elseif (! $c['web'])
                            {{-- Babak khusus Android: tiga HP berjajar --}}
                            <div class="flex items-end justify-center gap-3 sm:gap-6">
                                @foreach ($c['phones'] as $k => [$file, $alt])
                                    <figure data-reveal="zoom" style="--d: {{ 120 + $k * 150 }}ms" class="lp-phone {{ $k === 1 ? 'lp-float w-[36%] max-w-[240px]' : 'lp-float lp-float--alt w-[30%] max-w-[200px] mb-8' }}">
                                        <img src="{{ $img($file) }}" width="540" height="1200" loading="lazy" alt="{{ $alt }}">
                                        <figcaption class="sr-only">{{ $alt }}</figcaption>
                                    </figure>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    </div>
</section>

{{-- ===================== Sebelum dan sesudah ===================== --}}
<section class="bg-white py-20 lg:py-28">
    <div class="mx-auto max-w-6xl px-4 sm:px-6">
        <div class="mx-auto max-w-2xl text-center">
            <p data-reveal class="text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-700">Rangkuman tur</p>
            <h2 data-reveal style="--d: 100ms" class="mt-3 font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[40px]">Dari serba was-was, jadi serba jelas.</h2>
        </div>
        <div class="mt-12 grid gap-5 lg:grid-cols-2">
            <div data-reveal="left" class="rounded-[18px] border border-night/10 bg-[#FBF8EF] p-7">
                <p class="text-[14px] font-semibold text-night/50">Tanpa sistem: serba was-was</p>
                <ul class="mt-4 space-y-3 text-[15px] text-night/70">
                    @foreach ([
                        'Mencocokkan resi dengan mata dan centang di kertas',
                        'Salah kirim baru ketahuan setelah pembeli komplain',
                        'Stok dihitung ulang tiap minggu dan hasilnya selalu beda',
                        'Bukti serah terima hanya ingatan masing-masing',
                        'Laporan dan laba disusun manual di akhir bulan',
                    ] as $line)
                        <li class="flex gap-3"><span class="mt-2.5 h-1.5 w-1.5 shrink-0 rounded-full bg-night/30"></span>{{ $line }}</li>
                    @endforeach
                </ul>
            </div>
            <div data-reveal="right" class="rounded-[18px] bg-night p-7 text-white">
                <p class="text-[14px] font-semibold text-brand-400">Dengan Paketpas: semua jelas</p>
                <ul class="mt-4 space-y-3 text-[15px] text-white/85">
                    @foreach ([
                        'Resi dan barang dicocokkan otomatis lewat scan',
                        'Salah ambil tertahan di meja packing, bukan di rumah pembeli',
                        'Stok bergerak setiap kali barang masuk, keluar, atau retur',
                        'Setiap paket yang diambil kurir punya catatan scan',
                        'Laba per pesanan dan dana cair bisa dilihat kapan saja',
                    ] as $i => $line)
                        <li data-reveal style="--d: {{ 200 + $i * 110 }}ms" class="flex gap-3"><span class="mt-0.5 text-brand-400">{!! $icon('check', 'h-5 w-5') !!}</span>{{ $line }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
</section>

{{-- ===================== Fitur inti (bento) ===================== --}}
<section id="fitur" class="relative overflow-hidden py-20 lg:py-28">
    <div data-parallax="0.25" class="lp-dots pointer-events-none absolute -right-20 top-10 h-[420px] w-[420px]" aria-hidden="true"></div>
    <div class="relative mx-auto max-w-6xl px-4 sm:px-6">
        <div class="max-w-2xl">
            <p data-reveal class="text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-700">Sudah termasuk di inti WMS</p>
            <h2 data-reveal style="--d: 100ms" class="mt-3 font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[40px]">
                Toko makin luas, sistem tetap pas.
            </h2>
            <p data-reveal style="--d: 200ms" class="mt-4 text-[17px] text-night/65">
                Hal-hal kecil yang biasanya bikin pusing di gudang marketplace sudah punya tempatnya sendiri, tanpa tambahan biaya modul.
            </p>
        </div>

        <div class="mt-12 grid auto-rows-[minmax(0,auto)] gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {{-- Kartu besar: sinkron stok dua arah --}}
            <div data-reveal class="lp-card lp-bento relative overflow-hidden rounded-[22px] bg-night p-7 text-white sm:col-span-2 lg:row-span-2">
                <div class="lp-blob absolute -right-16 -top-16 h-56 w-56 rounded-full bg-brand-500/25 blur-3xl" aria-hidden="true"></div>
                <span class="relative flex h-11 w-11 items-center justify-center rounded-[12px] bg-brand-500 text-night">{!! $icon('sync', 'h-5 w-5') !!}</span>
                <h3 class="relative mt-5 font-display text-[24px] font-bold leading-snug">Stok toko ikut gudang, SKU yang belum nyambung ketahuan.</h3>
                <p class="relative mt-3 text-[15px] text-white/70">Stok yang tersedia dikirim balik ke Shopee dan TikTok Shop, lengkap dengan alokasi per toko dan stok cadangan. SKU paket atau bundling dihitung dari isinya.</p>
                <div class="relative mt-6 grid gap-2 text-[14px]">
                    @foreach ([['SKU toko → Paketpas', 'belum terhubung', 'bg-amber-400/20 text-amber-200'], ['SKU Paketpas → toko', 'belum ada di toko', 'bg-white/10 text-white/80'], ['Stok cadangan', 'tidak ikut dijual', 'bg-emerald-400/15 text-emerald-200']] as [$l, $v, $c])
                        <div class="flex items-center justify-between rounded-[12px] bg-white/[0.05] px-4 py-3 ring-1 ring-white/10">
                            <span class="font-medium">{{ $l }}</span>
                            <span class="rounded-full px-2.5 py-0.5 text-[12px] font-semibold {{ $c }}">{{ $v }}</span>
                        </div>
                    @endforeach
                </div>
            </div>

            @foreach ([
                ['return', 'Retur, karantina, rakit ulang', 'Retur di-scan saat kembali. Barang rusak masuk Stok Karantina, bisa dibuang, diretur ke pemasok, diperbaiki, atau dirakit ulang jadi barang layak jual.', ''],
                ['box', 'Barang masuk per koli', 'Tiap koli punya QR. Scan untuk lihat isi dan riwayatnya, termasuk saat dipindah antar gudang.', ''],
                ['qr', 'Label barcode & QR', 'Label SKU dan label rak dengan barcode Code 128 atau QR, untuk printer thermal maupun A4.', ''],
                ['clipboard', 'Stok opname jelas', 'Hitung fisik dengan scan, bisa opname buta, selisih langsung terlihat sebelum disetujui.', ''],
                ['scale', 'Berat, ukuran, dan CBM', 'Berat dan dimensi per SKU dan per koli, total volume tiap dokumen barang masuk atau pindah.', ''],
                ['shield', 'Hak akses sampai per orang', 'Atur izin per peran atau per pengguna. HPP, laba, dan harga jual bisa disembunyikan dari tim.', ''],
                ['search', 'Cari apa saja dengan Ctrl K', 'Lompat ke resi, SKU, atau dokumen dari mana saja. Menu bisa disematkan, filter tersedia di tiap daftar.', 'sm:col-span-2'],
                ['bell', 'Pengingat yang jalan sendiri', 'Pesanan mendekati batas kirim dan ringkasan kemarin (omzet, stok kritis, karantina) dikirim ke email tiap pagi.', 'sm:col-span-2'],
            ] as $i => [$ic, $title, $body, $span])
                <div data-reveal style="--d: {{ ($i % 4) * 80 }}ms" class="lp-card lp-feature group rounded-[22px] border border-night/10 bg-white p-6 {{ $span }}">
                    <span class="lp-icon flex h-11 w-11 items-center justify-center rounded-[12px] bg-brand-100 text-brand-800 transition-colors group-hover:bg-night group-hover:text-brand-400">{!! $icon($ic, 'h-5 w-5') !!}</span>
                    <h3 class="mt-4 font-display text-[18px] font-semibold">{{ $title }}</h3>
                    <p class="mt-2 text-[15px] text-night/65">{{ $body }}</p>
                </div>
            @endforeach
        </div>

        <div data-reveal class="mt-6 flex items-center gap-4 rounded-[18px] border border-night/10 bg-white p-6">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-[12px] bg-night text-brand-400">{!! $icon('plug', 'h-5 w-5') !!}</span>
            <p class="text-[15px] text-night/75"><span class="font-semibold text-night">Punya sistem lain? Tetap bisa terhubung bebas.</span> Data stok Paketpas bisa dibaca lewat API, aman dengan token dan daftar IP yang diizinkan.</p>
        </div>
    </div>
</section>

{{-- ===================== Modul opsional ===================== --}}
@php
    $moduleGroups = [
        ['warehouse', 'Gudang yang makin besar', [
            ['Multi Gudang', 'Stok per gudang, pindah stok antar gudang, dan gudang pengirim per toko.'],
            ['Lokasi Rak', 'Kode rak per gudang, putaway saat barang masuk, dan saran rak saat ambil barang.'],
            ['Picking Gelombang', 'Banyak pesanan diambil sekali jalan per rak, lalu disortir ke slot per pesanan.'],
            ['Batch & Kedaluwarsa', 'Kode batch dan tanggal kedaluwarsa, metode FIFO, FEFO, atau LIFO, HPP per batch.'],
        ]],
        ['cart', 'Marketplace & keuangan toko', [
            ['Salin & Terbitkan Produk', 'Terbitkan produk ke Shopee atau TikTok Shop, atau salin dari satu toko ke toko lain.'],
            ['Rekonsiliasi Dana', 'Cocokkan pencairan marketplace dengan pesanan, lihat dana yang belum cair atau selisih.'],
            ['Klaim Retur & Barang Hilang', 'Lacak retur yang tidak kembali dan paket hilang, ajukan klaim lengkap dengan bukti.'],
            ['Prediksi Restock & Stok Mati', 'Perkiraan tanggal habis, saran jumlah pesan, draf PO sekali klik, dan stok yang tidak laku.'],
        ]],
        ['tool', 'Produksi & akuntansi', [
            ['Bahan Baku', 'Stok kain, benang, atau cairan dengan satuan sendiri dan jumlah desimal.'],
            ['Pembelian', 'PO ke pemasok, penerimaan sebagian, tagihan, dan pembayaran.'],
            ['Produksi', 'Resep (BOM), perintah produksi, barang dalam proses, sisa dan scrap, HPP barang jadi.'],
            ['Akuntansi', 'Jurnal otomatis dari stok, pembelian, dan penjualan, buku besar, laba rugi, dan neraca.'],
        ]],
        ['people', 'Tim & SDM', [
            ['Absensi & Karyawan', 'Absen dari HP, jadwal dan pola shift, cuti, lembur, dan persetujuan berjenjang.'],
            ['Penggajian', 'Gaji dari data absensi, BPJS, PPh 21 metode TER, slip gaji, dan rekap transfer bank.'],
            ['Reimbursement & Kasbon', 'Klaim dengan bukti, kasbon karyawan dengan cicilan yang dipotong dari gaji.'],
        ]],
    ];
@endphp
<section id="modul" class="relative bg-[#F3EEDF] py-20 lg:py-28">
    <div class="mx-auto max-w-6xl px-4 sm:px-6">
        <div class="grid gap-12 lg:grid-cols-12">
            {{-- Judul menempel di kiri selagi daftar modul digulir. --}}
            <div class="lg:col-span-4">
                <div class="lg:sticky lg:top-28">
                    <p data-reveal class="text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-700">Modul tambahan</p>
                    <h2 data-reveal style="--d: 100ms" class="mt-3 font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[40px]">
                        Nyalakan yang perlu, sisanya tetap ringkas.
                    </h2>
                    <p data-reveal style="--d: 200ms" class="mt-4 text-[17px] text-night/65">
                        Bisnis tiap seller berbeda. Modul berikut bisa diaktifkan sesuai kebutuhan, dan menunya baru muncul setelah modulnya dinyalakan. Tim tidak bingung dengan fitur yang belum dipakai.
                    </p>
                    <div data-reveal style="--d: 300ms" class="mt-8 rounded-[18px] bg-white p-5 ring-1 ring-night/10">
                        <p class="text-[13px] font-semibold uppercase tracking-[0.1em] text-night/45">Contoh</p>
                        <ul class="mt-3 space-y-2.5 text-[14px]">
                            @foreach ([['Multi Gudang', true], ['Lokasi Rak', true], ['Produksi', false], ['Penggajian', false]] as [$m, $on])
                                <li class="flex items-center justify-between gap-3">
                                    <span class="{{ $on ? 'font-semibold text-night' : 'text-night/55' }}">{{ $m }}</span>
                                    <span class="lp-switch {{ $on ? 'is-on' : '' }}" aria-hidden="true"><span></span></span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </div>

            <div class="space-y-6 lg:col-span-8">
                @foreach ($moduleGroups as $g => [$ic, $groupTitle, $mods])
                    <div data-reveal style="--d: 80ms" class="lp-module-group rounded-[24px] border border-night/10 bg-white p-6 sm:p-7">
                        <div class="flex items-center gap-3">
                            <span class="flex h-10 w-10 items-center justify-center rounded-[12px] bg-night text-brand-400">{!! $icon($ic, 'h-5 w-5') !!}</span>
                            <h3 class="font-display text-[20px] font-bold">{{ $groupTitle }}</h3>
                        </div>
                        <div class="mt-5 grid gap-3 sm:grid-cols-2">
                            @foreach ($mods as [$name, $desc])
                                <div class="lp-card rounded-[16px] bg-[#FBF8EF] p-4 ring-1 ring-night/[0.06]">
                                    <p class="font-semibold">{{ $name }}</p>
                                    <p class="mt-1 text-[14px] text-night/60">{{ $desc }}</p>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endforeach
                <p data-reveal class="text-[14px] text-night/55">Tanpa modul tambahan pun, inti WMS (pesanan, QC kemas, label, serah terima, retur, stok, laporan, dan aplikasi Android) sudah lengkap untuk satu gudang.</p>
            </div>
        </div>
    </div>
</section>

{{-- ===================== Harga ===================== --}}
@if ($pricing)
@php [$rent, $setup, $buy] = [$pricing['rent'], $pricing['setup'], $pricing['buy']]; @endphp
<section id="harga" class="relative overflow-hidden bg-white py-20 lg:py-28">
    <div class="lp-blob pointer-events-none absolute -right-24 top-20 h-80 w-80 rounded-full bg-brand-200/40 blur-3xl" aria-hidden="true"></div>
    <div class="relative mx-auto max-w-6xl px-4 sm:px-6">
        <div class="mx-auto max-w-2xl text-center">
            <p data-reveal class="text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-700">Investasi</p>
            <h2 data-reveal style="--d: 100ms" class="mt-3 font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[44px]">
                Harga jelas, tanpa biaya tersembunyi yang bikin <span class="whitespace-nowrap">was-was.</span>
            </h2>
            <p data-reveal style="--d: 200ms" class="mt-4 text-[17px] text-night/65">
                Coba ingat bulan lalu: berapa paket yang salah kirim? Ongkir balik, barang yang tertahan, dan bintang yang turun
                sering kali sudah lebih mahal dari sewa sebulan. Sewanya pun lebih ringan dari gaji satu admin tambahan, dan tidak kenal lembur.
            </p>
        </div>

        <div class="mt-14 grid items-stretch gap-5 lg:grid-cols-3">
            {{-- Sewa --}}
            <div data-reveal style="--d: 0ms" class="lp-card relative flex flex-col rounded-[22px] border border-night/10 bg-[#FBF8EF] p-7">
                <span class="absolute -top-3 left-7 rounded-full bg-brand-500 px-3 py-1 text-[12px] font-semibold text-night">Paling fleksibel</span>
                <h3 class="font-display text-[22px] font-bold">{{ $rent['name'] }}</h3>
                <p class="mt-1 text-[14px] text-night/60">{{ $rent['tagline'] }}</p>
                <p class="mt-6 flex items-baseline gap-2"><span class="font-display text-[40px] font-bold tracking-[-0.02em]">{{ $rent['price'] }}</span><span class="text-[15px] text-night/55">{{ $rent['period'] }}</span></p>
                <p class="mt-1 text-[13px] text-night/60">{{ $rent['note'] }}</p>
                <ul class="mt-6 flex-1 space-y-3 text-[15px]">
                    @foreach ($rent['features'] as $f)
                        <li class="flex gap-3"><span class="mt-0.5 text-brand-600">{!! $icon('check', 'h-5 w-5') !!}</span>{{ $f }}</li>
                    @endforeach
                </ul>
                <a href="{{ $planUrl($rent['wa'] ?? null) }}" {!! $ctaAttributes !!} class="lp-btn mt-8 inline-flex items-center justify-center gap-2 rounded-[12px] bg-night px-6 py-3.5 font-semibold text-white hover:bg-black">
                    Tanya paket {{ $rent['name'] }} {!! $icon('arrow', 'h-4 w-4') !!}
                </a>
            </div>

            {{-- Implementasi & kustomisasi (biaya awal paket sewa) --}}
            <div data-reveal style="--d: 120ms" class="lp-card relative flex flex-col rounded-[22px] border border-dashed border-night/20 bg-white p-7">
                <span class="absolute -left-4 top-1/2 hidden h-8 w-8 -translate-y-1/2 items-center justify-center rounded-full bg-night text-brand-400 lg:flex" aria-hidden="true">{!! $icon('plus', 'h-4 w-4') !!}</span>
                <h3 class="font-display text-[22px] font-bold">{{ $setup['name'] }}</h3>
                <p class="mt-1 text-[14px] text-night/60">{{ $setup['tagline'] }}</p>
                <p class="mt-6 flex items-baseline gap-2"><span class="font-display text-[40px] font-bold tracking-[-0.02em]">{{ $setup['price'] }}</span><span class="text-[15px] text-night/55">{{ $setup['period'] }}</span></p>
                <p class="mt-1 inline-flex items-center gap-1.5 text-[13px] text-night/60"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>Online, tidak perlu datang ke gudang</p>
                <ul class="mt-6 flex-1 space-y-3 text-[15px]">
                    @foreach ($setup['features'] as $f)
                        <li class="flex gap-3"><span class="mt-0.5 text-brand-600">{!! $icon('check', 'h-5 w-5') !!}</span>{{ $f }}</li>
                    @endforeach
                </ul>
                <p class="mt-8 rounded-[12px] bg-[#FBF8EF] px-4 py-3 text-[13px] text-night/65">Supaya Paketpas pas dengan cara kerja gudangmu sejak hari pertama, bukan gudangmu yang dipaksa menyesuaikan.</p>
            </div>

            {{-- Beli putus --}}
            <div data-reveal style="--d: 240ms" class="lp-card relative flex flex-col rounded-[22px] bg-night p-7 text-white">
                <span class="absolute -top-3 left-7 rounded-full bg-white px-3 py-1 text-[12px] font-semibold text-night">Jangka panjang</span>
                <h3 class="font-display text-[22px] font-bold">{{ $buy['name'] }}</h3>
                <p class="mt-1 text-[14px] text-white/60">{{ $buy['tagline'] }}</p>
                <p class="mt-6 flex items-baseline gap-2"><span class="font-display text-[40px] font-bold tracking-[-0.02em] text-brand-400">{{ $buy['price'] }}</span><span class="text-[15px] text-white/55">{{ $buy['period'] }}</span></p>
                <p class="mt-1 text-[13px] text-white/60">{{ $buy['note'] }}</p>
                <ul class="mt-6 flex-1 space-y-3 text-[15px] text-white/85">
                    @foreach ($buy['features'] as $f)
                        <li class="flex gap-3"><span class="mt-0.5 text-brand-400">{!! $icon('check', 'h-5 w-5') !!}</span>{{ $f }}</li>
                    @endforeach
                </ul>
                <a href="{{ $planUrl($buy['wa'] ?? null) }}" {!! $ctaAttributes !!} class="lp-btn mt-8 inline-flex items-center justify-center gap-2 rounded-[12px] bg-brand-500 px-6 py-3.5 font-semibold text-night hover:bg-brand-400">
                    Tanya paket {{ $buy['name'] }} {!! $icon('arrow', 'h-4 w-4') !!}
                </a>
            </div>
        </div>

        <p data-reveal class="mt-8 text-center text-[14px] text-night/55">Belum yakin paket mana yang pas? Ceritakan kondisi gudangmu, kami bantu hitung yang paling masuk akal.</p>
    </div>
</section>
@endif

{{-- ===================== Produk kedua: Santap POS ===================== --}}
@if ($pos)
<section id="santap-pos" class="relative overflow-hidden bg-night py-20 text-white lg:py-28">
    <div class="lp-blob pointer-events-none absolute -left-24 top-16 h-80 w-80 rounded-full bg-[#F26B1D]/25 blur-3xl" aria-hidden="true"></div>
    <div class="lp-blob lp-blob--slow pointer-events-none absolute -right-24 bottom-10 h-80 w-80 rounded-full bg-brand-500/15 blur-3xl" aria-hidden="true"></div>
    <div class="relative mx-auto max-w-6xl px-4 sm:px-6">
        <div class="grid items-center gap-12 lg:grid-cols-12 lg:gap-14">
            <div class="lg:col-span-5">
                <p data-reveal class="inline-flex items-center gap-2 rounded-full bg-white/10 px-3 py-1 text-[13px] font-semibold text-white/80 ring-1 ring-white/10">
                    <span class="h-2 w-2 rounded-full bg-[#F26B1D]"></span> Produk kedua · untuk restoran &amp; kafe
                </p>
                <h2 data-reveal style="--d: 100ms" class="mt-5 font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[42px]">
                    Santap POS: meja pesan sendiri, dapur bergegas, <span class="text-[#FF8A3D]">kasir pun bebas.</span>
                </h2>
                <p data-reveal style="--d: 200ms" class="mt-4 text-[17px] text-white/70">
                    Punya usaha kuliner? Customer cukup scan QR di meja, pilih menu, lalu bayar online atau di kasir.
                    Pesanan langsung muncul di layar dapur, kasir fokus melayani, dan laporan penjualan tersusun sendiri.
                </p>
                <ol class="mt-8 space-y-4">
                    @foreach ([
                        ['Scan QR di meja', 'Menu terbuka di HP customer, tanpa install aplikasi.'],
                        ['Pesan & bayar', 'QRIS, e-wallet, dan virtual account lewat Midtrans, atau bayar di kasir.'],
                        ['Dapur langsung masak', 'Pesanan masuk ke layar dapur seketika, customer bisa memantau statusnya.'],
                    ] as $k => [$t, $b])
                        <li data-reveal style="--d: {{ 280 + $k * 100 }}ms" class="flex gap-4">
                            <span class="w-9 shrink-0 font-display text-[22px] font-bold leading-none text-[#FF8A3D]">0{{ $k + 1 }}</span>
                            <span><span class="block font-semibold">{{ $t }}</span><span class="text-[15px] text-white/60">{{ $b }}</span></span>
                        </li>
                    @endforeach
                </ol>
                <div data-reveal style="--d: 560ms" class="mt-9 flex flex-col gap-3 sm:flex-row">
                    <a href="{{ $pos['url'] }}" target="_blank" rel="noopener" class="lp-btn group inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-[12px] bg-[#F26B1D] px-5 py-3.5 font-semibold text-white hover:bg-[#FF7A2E]">
                        Kunjungi Santap POS {!! $icon('external', 'h-4 w-4') !!}
                    </a>
                    <a href="{{ $planUrl($pos['wa'] ?? null) }}" {!! $ctaAttributes !!} class="lp-btn inline-flex items-center justify-center whitespace-nowrap rounded-[12px] border border-white/20 px-5 py-3.5 font-semibold text-white hover:bg-white/10">
                        Tanya via WhatsApp
                    </a>
                </div>
            </div>

            {{-- Panggung: kasir di web + menu QR di HP --}}
            <div class="relative lg:col-span-7">
                <p data-reveal class="mb-3 flex items-center gap-2 text-[13px] text-white/50">
                    <span class="h-1.5 w-1.5 rounded-full bg-[#F26B1D]"></span>Layar kasir: menu cepat, open bill, diskon, lalu bayar
                </p>
                <div class="relative sm:pb-16">
                    <figure data-reveal="right" style="--d: 150ms" class="lp-browser lp-tilt relative sm:mr-[110px]">
                        <div class="lp-browser-bar"><span></span><span></span><span></span><em>{{ parse_url($pos['url'], PHP_URL_HOST) }}/pos</em></div>
                        <img src="{{ $img('pos-kasir.webp') }}" width="1600" height="1000" loading="lazy" alt="Layar kasir Santap POS: grid menu dan keranjang dengan subtotal, service, pajak, dan tombol bayar" class="block w-full">
                    </figure>
                    <figure data-reveal="zoom" style="--d: 400ms" class="lp-phone lp-float mx-auto mt-6 w-[46%] max-w-[200px] sm:absolute sm:bottom-0 sm:right-0 sm:mt-0 sm:w-[160px]">
                        <img src="{{ $img('pos-menu-hp.webp') }}" width="540" height="1200" loading="lazy" alt="Menu digital Santap POS di HP customer setelah scan QR meja">
                    </figure>
                </div>
            </div>
        </div>

        <div class="mt-16 grid gap-6 lg:mt-20 lg:grid-cols-2">
            @foreach ([
                ['pos-kitchen.webp', '/kitchen', 'Layar dapur: antrean, sedang dimasak, siap diantar, lengkap dengan timer'],
                ['pos-reports.webp', '/dashboard/reports', 'Laporan owner: pendapatan harian, menu terlaris, dan per kategori'],
            ] as $k => [$file, $path, $caption])
                <figure data-reveal="{{ $k ? 'right' : 'left' }}" style="--d: {{ $k * 120 }}ms">
                    <div class="lp-browser">
                        <div class="lp-browser-bar"><span></span><span></span><span></span><em>{{ parse_url($pos['url'], PHP_URL_HOST) }}{{ $path }}</em></div>
                        <img src="{{ $img($file) }}" width="1600" height="1000" loading="lazy" alt="{{ $caption }}" class="block w-full">
                    </div>
                    <figcaption class="mt-3 text-[14px] text-white/55">{{ $caption }}</figcaption>
                </figure>
            @endforeach
        </div>

        <div class="mt-14 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['Customer', 'Menu per meja, varian & add-on, catatan per item, pantau status pesanan dan panggil pelayan.'],
                ['Kasir', 'Dine-in & takeaway, open bill, split bill, diskon, struk thermal 80mm, dan tutup shift dengan rekap kas.'],
                ['Dapur', 'Layar 3 kolom dengan timer, rekap total item yang harus dimasak, dan tandai stok habis.'],
                ['Owner', 'Menu, meja & QR, multi-outlet, pengguna & role, serta laporan yang bisa diekspor ke CSV.'],
            ] as $k => [$role, $body])
                <div data-reveal style="--d: {{ $k * 90 }}ms" class="rounded-[16px] bg-white/[0.04] p-5 ring-1 ring-white/10">
                    <p class="font-display text-[17px] font-semibold text-[#FF8A3D]">{{ $role }}</p>
                    <p class="mt-2 text-[14px] text-white/65">{{ $body }}</p>
                </div>
            @endforeach
        </div>
    </div>
</section>
@endif

{{-- ===================== Jasa development & portofolio ===================== --}}
<section id="jasa" class="py-20 lg:py-28">
    <div class="mx-auto max-w-6xl px-4 sm:px-6">
        <div class="grid gap-10 lg:grid-cols-12">
            <div class="lg:col-span-5">
                <p data-reveal class="text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-700">Jasa development</p>
                <h2 data-reveal style="--d: 100ms" class="mt-3 font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[40px]">
                    Butuh website atau sistem sendiri? Kami bikinkan yang pas.
                </h2>
                <p data-reveal style="--d: 200ms" class="mt-4 text-[17px] text-night/65">
                    Paketpas dan Santap POS kami bangun sendiri dari nol. Pengalaman yang sama kami pakai untuk membuatkan
                    website toko online dan sistem untuk bisnis lain, disesuaikan dengan cara kerja timmu.
                </p>
            </div>
            <div class="grid gap-4 sm:grid-cols-2 lg:col-span-7">
                @foreach ([
                    ['cart', 'Website toko online', 'Toko dengan domain sendiri: katalog per koleksi, pilihan varian, promo, dan keranjang belanja.'],
                    ['code', 'Sistem bisnis custom', 'Aplikasi untuk gudang, kasir, atau operasional harian, dibuat mengikuti alur kerja bisnismu.'],
                ] as $k => [$ic, $title, $body])
                    <div data-reveal style="--d: {{ 150 + $k * 100 }}ms" class="lp-card rounded-[18px] border border-night/10 bg-white p-6">
                        <span class="flex h-11 w-11 items-center justify-center rounded-[12px] bg-night text-brand-400">{!! $icon($ic, 'h-5 w-5') !!}</span>
                        <h3 class="mt-4 font-display text-[19px] font-semibold">{{ $title }}</h3>
                        <p class="mt-2 text-[15px] text-night/65">{{ $body }}</p>
                    </div>
                @endforeach
            </div>
        </div>

        <p data-reveal class="mt-16 text-[14px] font-semibold text-night/50">Beberapa hasil kerja kami</p>
        <div class="mt-5 grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
            @php
                $works = array_merge($portfolio, array_filter([
                    ['name' => 'Paketpas', 'url' => null, 'type' => 'Sistem gudang (WMS)', 'summary' => 'Web dan aplikasi Android untuk gudang seller marketplace, halaman yang sedang kamu baca.', 'points' => ['Pesanan Shopee & TikTok Shop', 'QC kemas & label massal', 'Modul gudang, produksi, SDM'], 'accent' => '#111827'],
                    $pos ? ['name' => 'Santap POS', 'url' => $pos['url'], 'type' => 'Sistem kasir F&B', 'summary' => 'POS restoran & kafe dengan pesan lewat QR meja, layar dapur, dan laporan.', 'points' => ['Order QR & bayar online', 'Layar dapur realtime', 'Split bill & struk'], 'accent' => '#F26B1D'] : null,
                ]));
            @endphp
            @foreach ($works as $k => $w)
                @php $host = $w['url'] ? preg_replace('/^www\./', '', parse_url($w['url'], PHP_URL_HOST)) : 'paketpas.tech'; @endphp
                <article data-reveal style="--d: {{ ($k % 4) * 90 }}ms" class="lp-card group flex flex-col overflow-hidden rounded-[18px] border border-night/10 bg-white">
                    <div class="relative flex h-36 flex-col justify-between p-5 text-white" style="background: {{ $w['accent'] ?? '#111827' }}">
                        <span class="self-start rounded-full bg-black/20 px-2.5 py-0.5 text-[12px] font-medium">{{ $host }}</span>
                        <span class="font-display text-[24px] font-bold leading-tight tracking-[-0.01em]">{{ $w['name'] }}</span>
                        <span class="pointer-events-none absolute -right-6 -top-6 h-24 w-24 rounded-full bg-white/15" aria-hidden="true"></span>
                    </div>
                    <div class="flex flex-1 flex-col p-5">
                        <p class="text-[12px] font-semibold uppercase tracking-[0.1em] text-brand-700">{{ $w['type'] }}</p>
                        <p class="mt-2 text-[14px] text-night/70">{{ $w['summary'] }}</p>
                        <ul class="mt-3 flex-1 space-y-1.5 text-[13px] text-night/60">
                            @foreach ($w['points'] ?? [] as $pt)
                                <li class="flex gap-2"><span class="mt-0.5 text-brand-600">{!! $icon('check', 'h-4 w-4') !!}</span>{{ $pt }}</li>
                            @endforeach
                        </ul>
                        @if ($w['url'])
                            <a href="{{ $w['url'] }}" target="_blank" rel="noopener" class="mt-4 inline-flex items-center gap-1.5 text-[14px] font-semibold text-night hover:text-brand-700">
                                Kunjungi situs {!! $icon('external', 'h-4 w-4') !!}
                            </a>
                        @else
                            <a href="#presentasi" class="mt-4 inline-flex items-center gap-1.5 text-[14px] font-semibold text-night hover:text-brand-700">
                                Lihat tur aplikasinya {!! $icon('arrow', 'h-4 w-4') !!}
                            </a>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>

        <div data-reveal class="mt-10 flex flex-col items-start justify-between gap-5 rounded-[18px] bg-night p-6 text-white sm:flex-row sm:items-center sm:p-7">
            <p class="text-[15px] text-white/75"><span class="font-semibold text-white">Harga menyesuaikan kebutuhan.</span> Ceritakan dulu rencanamu, kita ngobrol santai tanpa kewajiban apa pun.</p>
            <a href="{{ $planUrl(config('landing.services_wa')) }}" {!! $ctaAttributes !!} class="lp-btn group inline-flex shrink-0 items-center justify-center gap-2 rounded-[12px] bg-brand-500 px-6 py-3.5 font-semibold text-night hover:bg-brand-400">
                Diskusikan proyekmu <span class="transition-transform group-hover:translate-x-1">{!! $icon('arrow', 'h-4 w-4') !!}</span>
            </a>
        </div>
    </div>
</section>

{{-- ===================== Tanya jawab ===================== --}}
<section id="tanya" class="bg-white py-20 lg:py-28">
    <div class="mx-auto max-w-3xl px-4 sm:px-6">
        <p data-reveal class="text-center text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-700">Sesi tanya jawab</p>
        <h2 data-reveal style="--d: 100ms" class="mt-3 text-center font-display text-[32px] font-bold leading-tight tracking-[-0.02em] sm:text-[40px]">Yang sering ditanyakan, kami jawab tuntas.</h2>

        <div class="mt-10 divide-y divide-night/10 border-y border-night/10">
            @foreach ([
                ['Paketpas cocok untuk toko seperti apa?', 'Untuk seller marketplace yang punya gudang atau ruang stok sendiri dan mulai merasa kewalahan mengurus packing, pengiriman, dan stok. Baik tim gudang dua orang maupun puluhan orang.'],
                ['Marketplace apa saja yang didukung?', 'Toko TikTok Shop dan Shopee dihubungkan langsung ke Paketpas, jadi pesanan dan resinya masuk sendiri tanpa unggah file. Penjualan dari marketplace lain seperti Tokopedia atau Lazada, atau dari luar marketplace, dicatat sebagai penjualan manual, jadi stoknya tetap satu.'],
                ['Apakah semua fitur wajib dipakai?', 'Tidak. Inti WMS sudah cukup untuk satu gudang. Modul seperti Multi Gudang, Lokasi Rak, Produksi, Akuntansi, atau Penggajian baru diaktifkan saat dibutuhkan, dan menunya tidak tampil selama modulnya mati.'],
                ['Gudang saya lebih dari satu. Bisa?', 'Bisa, lewat modul Multi Gudang. Stok dicatat per gudang, barang bisa dipindah antar gudang (termasuk dengan scan QR koli), dan tiap toko bisa diatur gudang pengirimnya.'],
                ['Apakah harus membeli alat scanner?', 'Tidak harus. Aplikasi Android Paketpas Scan memakai kamera HP sebagai pemindai. Kalau kamu sudah punya scanner barcode, itu juga bisa dipakai di versi web.'],
                ['Tim gudang saya tidak terlalu paham teknologi. Bisa?', 'Bisa. Alurnya dibuat sederhana: scan, lihat tanda cocok atau tidak, lanjut. Layar aplikasinya besar dan jelas supaya nyaman dipakai sambil bekerja.'],
                ['Bagaimana dengan data stok yang sudah ada?', 'Data barang bisa diimpor dari Excel, lalu stok awal dicatat lewat penerimaan barang atau stok opname. Setelah itu stok bergerak sendiri mengikuti aktivitas gudang.'],
                ['Apakah implementasinya harus datang ke gudang?', 'Tidak. Implementasi dan kustomisasi dikerjakan jarak jauh: analisis alur lewat panggilan video, penyesuaian sistem dari tempat kami, dan pelatihan tim secara online.'],
                ['Bagaimana cara mulai?', 'Hubungi kami lewat tombol di halaman ini. Kami bantu lihat alur gudang kamu sekarang dan tunjukkan bagaimana Paketpas bisa dipakai di sana.'],
            ] as $i => [$q, $a])
                <details data-reveal style="--d: {{ $i * 60 }}ms" class="lp-faq group py-5">
                    <summary class="flex cursor-pointer items-center justify-between gap-4 text-left font-display text-[17px] font-semibold">
                        {{ $q }}
                        <span class="shrink-0 text-night/40 transition-transform duration-300 group-open:rotate-45">{!! $icon('plus', 'h-5 w-5') !!}</span>
                    </summary>
                    <p class="lp-faq-body mt-3 text-[15px] text-night/65">{{ $a }}</p>
                </details>
            @endforeach
        </div>
    </div>
</section>

{{-- ===================== Ajakan penutup ===================== --}}
<section class="px-4 py-20 sm:px-6 lg:py-28">
    <div data-reveal="zoom" class="relative mx-auto max-w-5xl overflow-hidden rounded-[28px] bg-night px-6 py-14 text-center text-white sm:px-12 sm:py-20">
        <div class="lp-blob absolute -right-20 -top-20 h-72 w-72 rounded-full bg-brand-500/25 blur-3xl" aria-hidden="true"></div>
        <div class="lp-blob lp-blob--slow absolute -bottom-24 -left-16 h-72 w-72 rounded-full bg-brand-500/10 blur-3xl" aria-hidden="true"></div>
        <div class="relative">
            <p class="text-[14px] font-semibold uppercase tracking-[0.12em] text-brand-400">Penutup presentasi</p>
            <h2 class="mx-auto mt-4 max-w-2xl font-display text-[30px] font-bold leading-tight tracking-[-0.02em] sm:text-[44px]">
                Paket pas, pembeli puas,<br>
                <span class="text-brand-400">bisnis naik kelas.</span>
            </h2>
            <p class="mx-auto mt-4 max-w-xl text-[17px] text-white/70">
                Mulai dari ngobrol santai soal gudang kamu sekarang, tanpa kewajiban apa pun, supaya langkah berikutnya terasa jelas.
            </p>
            @if ($contactName)
                <p class="mx-auto mt-6 inline-flex items-center gap-3 rounded-full bg-white/5 py-1.5 pl-1.5 pr-4 text-[14px] text-white/80 ring-1 ring-white/10">
                    <span class="flex h-8 w-8 items-center justify-center rounded-full bg-brand-500 font-display text-[13px] font-bold text-night">{{ \Illuminate\Support\Str::of($contactName)->explode(' ')->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode('') }}</span>
                    Ngobrol langsung via WhatsApp dengan <span class="font-semibold text-white">{{ $contactName }}</span>
                </p>
            @endif
            <div class="mt-8 flex flex-col justify-center gap-3 sm:flex-row">
                <a href="{{ $contactUrl }}" {!! $ctaAttributes !!} class="lp-btn lp-glow group inline-flex items-center justify-center gap-2 rounded-[12px] bg-brand-500 px-7 py-4 text-[16px] font-semibold text-night hover:bg-brand-400">
                    {{ $contactName ? 'Chat via WhatsApp' : 'Lihat demo untuk toko saya' }} <span class="transition-transform group-hover:translate-x-1">{!! $icon('arrow', 'h-4 w-4') !!}</span>
                </a>
                <a href="{{ route('login') }}" class="lp-btn inline-flex items-center justify-center rounded-[12px] border border-white/20 px-7 py-4 text-[16px] font-semibold text-white hover:bg-white/10">
                    Sudah punya akun? Masuk
                </a>
            </div>
        </div>
    </div>
</section>

</main>

{{-- ===================== Footer ===================== --}}
<footer class="border-t border-night/10">
    <div class="mx-auto flex max-w-6xl flex-col items-center justify-between gap-4 px-4 py-8 text-[14px] text-night/55 sm:flex-row sm:px-6">
        <div class="flex items-center gap-3">
            <x-application-logo variant="mark" class="h-7 w-auto" />
            <span>&copy; {{ date('Y') }} Paketpas · Paket pas, pembeli puas</span>
        </div>
        <div class="flex flex-wrap justify-center gap-x-6 gap-y-2">
            <a href="#presentasi" class="hover:text-night">Tur aplikasi</a>
            @if ($pos)<a href="{{ $pos['url'] }}" target="_blank" rel="noopener" class="hover:text-night">Santap POS</a>@endif
            <a href="#jasa" class="hover:text-night">Jasa development</a>
            <a href="{{ route('app.download-page') }}" class="hover:text-night">Aplikasi Android</a>
            <a href="{{ route('login') }}" class="hover:text-night">Masuk</a>
        </div>
    </div>
</footer>

</body>
</html>

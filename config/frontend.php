<?php

return [
    /*
    | Tampilan admin yang dibuka setelah masuk.
    |
    | "next"  : tampilan baru di /app (bila hasil build sudah ada di root).
    | "blade" : tampilan lama di /admin. Pakai ini untuk kembali sementara
    |           tanpa membatalkan deploy. Kedua tampilan tetap bisa dibuka.
    */
    'ui' => env('FRONTEND_UI', 'next'),

    /* Folder hasil build Next.js (berisi index.html). */
    'root' => env('FRONTEND_ROOT', storage_path('frontend')),
];

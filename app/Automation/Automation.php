<?php

namespace App\Automation;

/** Satu otomatisasi; dijalankan di dalam konteks satu tenant. */
interface Automation
{
    /**
     * @return array<string, mixed> ringkasan hasil (disimpan sebagai hasil terakhir)
     */
    public function run(): array;
}

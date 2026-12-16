<?php

namespace App\Modules;

/**
 * Pendaftaran satu modul untuk kerangka Pengaturan Modul dan Data Sensitif.
 *
 * Satu kelas per modul di app/Modules/Definitions/. Kelas di sana ditemukan
 * otomatis oleh ModuleRegistry, jadi menambah modul tidak perlu mengubah
 * daftar pusat mana pun. Lihat docs/MODULE-SETTINGS.md.
 *
 * Kerangka ini terpisah dari saklar modul milik pemilik SaaS
 * (App\Billing\ModuleAccess): bila billingModule() tertutup untuk klien,
 * pengaturan modulnya tidak tampil dan tidak bisa diubah, tetapi nilainya
 * tetap tersimpan.
 */
abstract class ModuleDefinition
{
    /** Kode unik modul, juga awalan kunci setelannya (mis. "orders"). */
    abstract public function key(): string;

    abstract public function label(): string;

    public function description(): string
    {
        return '';
    }

    /** Urutan tampil di halaman Pengaturan Modul (kecil dulu). */
    public function order(): int
    {
        return 100;
    }

    /**
     * Kode modul berbayar di App\Billing\ModuleAccess yang harus terbuka
     * agar pengaturan ini tampil. null = modul inti, selalu ada.
     */
    public function billingModule(): ?string
    {
        return null;
    }

    /** Hak akses untuk melihat pengaturan modul ini. */
    public function viewAbility(): string
    {
        return 'settings.view';
    }

    /** Hak akses untuk mengubah pengaturan modul ini. */
    public function settingsAbility(): string
    {
        return 'settings.update';
    }

    /**
     * Dipanggil sesudah setelan modul ini disimpan, mis. untuk menghitung
     * ulang data yang bergantung pada setelan itu.
     *
     * @param  list<string>  $changed  kunci yang berubah
     */
    public function saved(array $changed): void {}

    /** @return list<Setting> */
    public function settings(): array
    {
        return [];
    }

    /**
     * Grup data sensitif milik modul ini: kode => FieldGroup. Izinnya
     * otomatis bernama "fields.<kode>".
     *
     * @return array<string, \App\Access\FieldGroup>
     */
    public function sensitiveFields(): array
    {
        return [];
    }
}

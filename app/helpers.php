<?php

if (! function_exists('module_setting')) {
    /**
     * Nilai setelan modul tenant aktif, sudah bertipe. Lihat
     * docs/MODULE-SETTINGS.md dan app/Modules/Definitions/.
     */
    function module_setting(string $key): mixed
    {
        return app(\App\Modules\ModuleSettings::class)->get($key);
    }
}

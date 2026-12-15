<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Tenancy\TenantScope;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class PlatformAdmin extends Command
{
    protected $signature = 'platform:admin
        {email : Email pengguna}
        {--revoke : Cabut status admin platform}';

    protected $description = 'Menjadikan (atau mencabut) pengguna sebagai admin platform: pengelola tenant dan rilis APK';

    public function handle(): int
    {
        $user = User::query()->withoutGlobalScope(TenantScope::class)
            ->where('email', Str::lower((string) $this->argument('email')))
            ->first();

        if (! $user) {
            $this->error('Pengguna dengan email itu tidak ditemukan.');

            return self::FAILURE;
        }

        $grant = ! $this->option('revoke');
        $user->forceFill(['is_platform_admin' => $grant])->saveQuietly();

        $this->info($grant
            ? "{$user->email} sekarang admin platform."
            : "{$user->email} bukan lagi admin platform.");

        return self::SUCCESS;
    }
}

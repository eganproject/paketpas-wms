<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Membuat (atau memperbarui) akun login dari server tanpa menjalankan
 * RolePermissionSeeder, yang mereset sandi admin@paketpas.test.
 */
class CreateUser extends Command
{
    protected $signature = 'user:create
        {email : Email untuk login}
        {--name= : Nama tampilan (bawaan: dari email)}
        {--tenant=1 : ID tenant (klien) tempat akun ini berada}
        {--role=super-admin : Slug role di tenant itu (super-admin, admin, staff-gudang, ...)}
        {--platform-admin : Jadikan juga admin platform (dashboard pemilik SaaS)}
        {--password= : Sandi (bawaan: dibuat acak dan ditampilkan sekali)}
        {--reset-password : Bila email sudah ada, buat sandi baru}';

    protected $description = 'Membuat akun login baru (atau memperbarui role akun yang sudah ada) tanpa menyentuh akun lain';

    public function handle(TenantContext $context): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $tenantId = (int) $this->option('tenant');
        $roleSlug = (string) $this->option('role');
        $existing = User::query()->withoutGlobalScope(TenantScope::class)->where('email', $email)->first();

        $setPassword = ! $existing || $this->option('reset-password') || $this->option('password');
        $generated = $setPassword && ! $this->option('password');
        $password = (string) ($this->option('password') ?: Str::password(16, symbols: false));

        $validator = Validator::make(
            ['email' => $email, 'password' => $password],
            ['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'min:8']],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        if (! Tenant::query()->whereKey($tenantId)->exists()) {
            $this->error("Tenant #{$tenantId} tidak ditemukan.");

            return self::FAILURE;
        }

        if ($existing && (int) $existing->tenant_id !== $tenantId) {
            $this->error("Email itu sudah dipakai di tenant #{$existing->tenant_id}. Email login harus unik di seluruh Paketpas.");

            return self::FAILURE;
        }

        return $context->run($tenantId, function () use ($existing, $email, $roleSlug, $tenantId, $setPassword, $generated, $password) {
            $role = Role::query()->where('slug', $roleSlug)->first();

            if (! $role) {
                $this->error("Role \"{$roleSlug}\" tidak ada di tenant #{$tenantId}. Pilihan: ".Role::query()->pluck('slug')->implode(', '));

                return self::FAILURE;
            }

            $user = $existing ?? new User(['email' => $email]);
            $user->name = (string) ($this->option('name') ?: ($existing?->name ?: Str::of($email)->before('@')->replace(['.', '_', '-'], ' ')->title()));
            $user->role_id = $role->id;
            $user->is_active = true;

            if ($setPassword) {
                $user->password = Hash::make($password);
            }

            $user->save();
            $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now()])->saveQuietly();

            if ($this->option('platform-admin')) {
                $user->forceFill(['is_platform_admin' => true])->saveQuietly();
            }

            $this->info(($existing ? 'Akun diperbarui: ' : 'Akun dibuat: ')."{$user->email} ({$role->name}, tenant #{$tenantId})"
                .($user->is_platform_admin ? ', admin platform' : ''));

            if ($generated) {
                $this->warn("Sandi sementara (hanya ditampilkan sekali): {$password}");
                $this->line('Segera ganti lewat menu Profil setelah login.');
            }

            return self::SUCCESS;
        });
    }
}

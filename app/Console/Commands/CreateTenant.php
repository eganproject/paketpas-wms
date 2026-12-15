<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateTenant extends Command
{
    protected $signature = 'tenant:create
        {name : Nama klien}
        {--slug= : Kode singkat unik (bawaan: dari nama)}
        {--admin-name= : Nama admin pertama}
        {--admin-email= : Email admin pertama (dipakai untuk login)}
        {--password= : Sandi admin pertama (bawaan: dibuat acak dan ditampilkan sekali)}';

    protected $description = 'Membuat tenant (klien) baru beserta role bawaan dan admin pertamanya';

    public function handle(TenantProvisioner $provisioner): int
    {
        $name = trim((string) $this->argument('name'));
        $slug = Str::slug((string) ($this->option('slug') ?: $name));
        $adminName = (string) ($this->option('admin-name') ?: 'Admin '.$name);
        $adminEmail = Str::lower((string) $this->option('admin-email'));
        $generated = ! $this->option('password');
        $password = (string) ($this->option('password') ?: Str::password(16, symbols: false));

        $validator = Validator::make(
            ['name' => $name, 'slug' => $slug, 'admin_email' => $adminEmail, 'password' => $password],
            [
                'name' => ['required', 'string', 'max:255'],
                'slug' => ['required', 'string', 'max:255', 'unique:'.Tenant::class.',slug'],
                // Email login unik di seluruh Paketpas.
                'admin_email' => ['required', 'email', 'max:255', 'unique:'.User::class.',email'],
                'password' => ['required', 'string', 'min:8'],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        ['tenant' => $tenant, 'admin' => $admin] = $provisioner->create($name, $slug, $adminName, $adminEmail, $password);

        $this->info("Tenant #{$tenant->id} \"{$tenant->name}\" ({$tenant->slug}) dibuat.");
        $this->line("Admin pertama: {$admin->email}");

        if ($generated) {
            $this->warn("Sandi sementara (hanya ditampilkan sekali): {$password}");
        }

        return self::SUCCESS;
    }
}

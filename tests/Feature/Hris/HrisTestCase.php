<?php

namespace Tests\Feature\Hris;

use App\Models\AppSetting;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Attendance\AttendanceTestCase;

abstract class HrisTestCase extends AttendanceTestCase
{
    protected const NEXT = ['X-Paketpas-Client' => 'next', 'Accept' => 'application/json'];

    /** Akun staf biasa (peran Staff Gudang, tanpa izin HR). */
    protected function staffUser(string $name, string $email): User
    {
        return User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('password'),
            'role_id' => Role::where('slug', 'staff-gudang')->value('id'),
            'is_active' => true,
        ]);
    }

    /** Karyawan dengan akun login, opsional dengan atasan. */
    protected function staff(string $name, ?Employee $supervisor = null, array $attributes = []): Employee
    {
        $user = $this->staffUser($name, strtolower(str_replace(' ', '.', $name)).'@paketpas.test');

        return $this->employee($attributes + ['name' => $name, 'user_id' => $user->id, 'supervisor_id' => $supervisor?->id]);
    }

    protected function punch(Employee $employee, string $in, string $out): void
    {
        $employee->punches()->create(['source' => 'machine', 'punched_at' => CarbonImmutable::parse($in), 'machine_pin' => '1']);
        $employee->punches()->create(['source' => 'machine', 'punched_at' => CarbonImmutable::parse($out), 'machine_pin' => '1']);
    }

    protected function setting(string $key, string $value): void
    {
        AppSetting::put($key, $value);
    }
}

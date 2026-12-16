<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    use \App\Tenancy\BelongsToTenant;

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
        'phone',
        'is_active',
        'last_login_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_platform_admin' => 'boolean',
        ];
    }

    /**
     * Sandi diganti (mis. HP hilang lalu admin mengganti sandinya): semua HP
     * yang masih login dengan sandi lama ikut keluar.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user) {
            if ($user->wasChanged('password')) {
                MobileToken::where('user_id', $user->id)->delete();
            }
        });
    }

    public function employee(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Determine whether the user is assigned to the super admin role.
     */
    public function isSuperAdmin(): bool
    {
        return (bool) $this->role?->is_super_admin;
    }

    /**
     * Pengelola Paketpas sendiri (lintas tenant). Berbeda dari Super Admin,
     * yang hanya berkuasa penuh di dalam tenantnya.
     */
    public function isPlatformAdmin(): bool
    {
        return (bool) $this->is_platform_admin;
    }

    /**
     * Tenant nonaktif berarti seluruh penggunanya tidak bisa login, baik di
     * web maupun aplikasi HP.
     */
    public function belongsToActiveTenant(): bool
    {
        return \App\Models\Tenant::query()->whereKey($this->tenant_id)->where('is_active', true)->exists();
    }

    /**
     * Pengecualian izin khusus pengguna ini, di atas izin perannya.
     * Pivot allowed=true menambah izin, allowed=false mencabutnya.
     */
    public function permissionOverrides(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Permission::class)->withPivot('allowed')->withTimestamps();
    }

    /**
     * Izin efektif: izin peran, ditambah izin tambahan pengguna, dikurangi
     * izin yang dicabut untuknya. Super Admin selalu punya semua izin;
     * pengecualian tidak berlaku baginya.
     */
    public function hasPermission(string $slug): bool
    {
        $this->loadMissing('role.permissions');

        if ($this->role?->is_super_admin) {
            return true;
        }

        $override = $this->overrideFor($slug);

        if ($override !== null) {
            return $override;
        }

        return (bool) $this->role?->hasPermission($slug);
    }

    /** true = ditambahkan, false = dicabut, null = ikut peran. */
    public function overrideFor(string $slug): ?bool
    {
        if (! $this->exists) {
            return null;
        }

        $this->loadMissing('permissionOverrides');
        $permission = $this->permissionOverrides->firstWhere('slug', $slug);

        return $permission === null ? null : (bool) $permission->pivot->allowed;
    }

    /**
     * Slug izin efektif pengguna ini (tanpa saklar modul paket).
     *
     * @return list<string>
     */
    public function effectivePermissionSlugs(): array
    {
        $this->loadMissing('role.permissions', 'permissionOverrides');

        if ($this->role?->is_super_admin) {
            return Permission::query()->orderBy('slug')->pluck('slug')->all();
        }

        $slugs = array_flip($this->role?->permissions->pluck('slug')->all() ?? []);

        foreach ($this->permissionOverrides as $permission) {
            if ($permission->pivot->allowed) {
                $slugs[$permission->slug] = true;
            } else {
                unset($slugs[$permission->slug]);
            }
        }

        $slugs = array_keys($slugs);
        sort($slugs);

        return $slugs;
    }

    /**
     * Uppercase initials used by the avatar placeholders.
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->trim()
            ->explode(' ')
            ->filter()
            ->take(2)
            ->map(fn (string $part) => Str::upper(Str::substr($part, 0, 1)))
            ->implode('');
    }

    /**
     * Nilai turunan untuk tampilan Next.js (lihat ViewDataSerializer).
     * Kata sandi dan remember token tetap tersembunyi ($hidden).
     *
     * @return array<string, mixed>
     */
    public function frontendAttributes(): array
    {
        return [
            'initials' => array_key_exists('name', $this->getAttributes()) ? $this->initials() : null,
        ];
    }
}

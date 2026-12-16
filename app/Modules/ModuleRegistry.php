<?php

namespace App\Modules;

use App\Access\FieldGroup;
use Illuminate\Support\Str;
use LogicException;

/**
 * Daftar semua ModuleDefinition di app/Modules/Definitions/, ditemukan
 * otomatis dan diingat selama proses berjalan.
 *
 * Tes boleh menambah definisi tambahan lewat register().
 */
class ModuleRegistry
{
    /** @var array<string, ModuleDefinition>|null */
    private ?array $definitions = null;

    /** @var array<string, ModuleDefinition> */
    private array $extra = [];

    /** @var array<string, Setting>|null */
    private ?array $settings = null;

    /** @var array<string, FieldGroup>|null */
    private ?array $fields = null;

    public function register(ModuleDefinition $definition): void
    {
        $this->extra[$definition->key()] = $definition;
        $this->definitions = $this->settings = $this->fields = null;
    }

    /** @return array<string, ModuleDefinition> urut menurut order() */
    public function all(): array
    {
        if ($this->definitions !== null) {
            return $this->definitions;
        }

        $found = [];

        foreach (glob(app_path('Modules/Definitions/*.php')) ?: [] as $file) {
            $class = 'App\\Modules\\Definitions\\'.Str::before(basename($file), '.php');

            if (! class_exists($class) || ! is_subclass_of($class, ModuleDefinition::class)
                || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $definition = app($class);
            $this->add($found, $definition);
        }

        foreach ($this->extra as $definition) {
            $found[$definition->key()] = $definition;
        }

        uasort($found, fn (ModuleDefinition $a, ModuleDefinition $b) => [$a->order(), $a->label()] <=> [$b->order(), $b->label()]);

        return $this->definitions = $found;
    }

    public function find(string $key): ?ModuleDefinition
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string, Setting> kunci lengkap => setelan */
    public function settings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        $settings = [];

        foreach ($this->all() as $definition) {
            foreach ($definition->settings() as $setting) {
                if (isset($settings[$setting->key])) {
                    throw new LogicException("Setelan {$setting->key} didaftarkan dua kali.");
                }
                $settings[$setting->key] = $setting;
            }
        }

        return $this->settings = $settings;
    }

    public function setting(string $key): ?Setting
    {
        return $this->settings()[$key] ?? null;
    }

    /** Modul pemilik setelan ini. */
    public function ownerOf(string $settingKey): ?ModuleDefinition
    {
        foreach ($this->all() as $definition) {
            foreach ($definition->settings() as $setting) {
                if ($setting->key === $settingKey) {
                    return $definition;
                }
            }
        }

        return null;
    }

    /** @return array<string, FieldGroup> kode => grup */
    public function fieldGroups(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }

        $groups = [];

        foreach ($this->all() as $definition) {
            foreach ($definition->sensitiveFields() as $code => $group) {
                if (isset($groups[$code])) {
                    throw new LogicException("Grup data sensitif {$code} didaftarkan dua kali.");
                }
                $groups[$code] = $group->withCode($code);
            }
        }

        return $this->fields = $groups;
    }

    /** @param  array<string, ModuleDefinition>  $found */
    private function add(array &$found, ModuleDefinition $definition): void
    {
        if (isset($found[$definition->key()])) {
            throw new LogicException('Modul '.$definition->key().' didaftarkan dua kali.');
        }

        $found[$definition->key()] = $definition;
    }
}

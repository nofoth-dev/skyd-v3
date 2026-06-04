<?php

namespace App\Services;

use App\Models\FactorSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Resolves the *effective* four-rule factor table = the immutable defaults in
 * config/factors.php with the admin-edited overlay (FactorSetting) merged on top.
 *
 * AppServiceProvider::boot() pushes resolved() into runtime config, so every
 * existing `config('factors...')` reader (FactorCalculator + the two Blade views)
 * transparently sees the override with zero code changes on their side.
 */
class FactorRegistry
{
    /**
     * Pristine defaults straight from the config file. We `require` the file
     * rather than calling config('factors') on purpose: by the time anything
     * calls this, boot() may have already overwritten runtime config with the
     * overlaid value, and reading it back would make the overlay self-reference.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return require config_path('factors.php');
    }

    /**
     * Effective factors, cached forever and invalidated by FactorSetting writes.
     *
     * @return array<string, mixed>
     */
    public static function resolved(): array
    {
        return Cache::rememberForever(
            FactorSetting::CACHE_KEY,
            fn () => self::merge(self::defaults(), self::payloadFromDb())
        );
    }

    /**
     * The stored overlay, or [] when there's nothing to apply. Guarded so the
     * boot-time overlay is a no-op before the table exists (fresh install,
     * migrate:fresh, CI) or if the DB is unreachable.
     *
     * @return array<string, mixed>
     */
    private static function payloadFromDb(): array
    {
        try {
            if (! Schema::hasTable('factor_settings')) {
                return [];
            }

            return FactorSetting::query()->value('payload') ?? [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Deep-merge the overlay over the defaults, with one deliberate exception:
     * the `area.lookup` / `lod.lookup` interpolation maps are REPLACED wholesale
     * when the overlay supplies them, so an admin can delete a breakpoint (a
     * key-by-key merge would resurrect stale points). Everything else (scalar
     * groups case/priority/kpi and the area/lod baselines) merges per key.
     *
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function merge(array $defaults, array $payload): array
    {
        $result = $defaults;

        foreach ($payload as $group => $values) {
            if (! is_array($values) || ! isset($result[$group]) || ! is_array($result[$group])) {
                $result[$group] = $values;
                continue;
            }

            foreach ($values as $key => $value) {
                // 'lookup' under area/lod is a curve — take it as-is.
                $result[$group][$key] = $value;
            }
        }

        return $result;
    }
}

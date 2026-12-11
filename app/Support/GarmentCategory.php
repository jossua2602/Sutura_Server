<?php

namespace App\Support;

use App\Models\Service;

/**
 * job_orders.garment_category / appointments.garment_category values.
 *
 * The column is a plain nullable string (no DB enum), so this list is the
 * only gate — shared by the job-order and appointment form requests.
 */
final class GarmentCategory
{
    /** Broad structural classes offered on the New Job Order form. */
    public const STANDARD = ['top', 'bottom', 'full_set', 'gown_dress', 'outerwear', 'others'];

    /**
     * The standard garment types a service can list (services.garment_categories).
     * A shop can add its own names too ("Barong"), up to CUSTOM_MAX characters.
     */
    public const SERVICE = ['top', 'bottom', 'full_set', 'outerwear', 'accessories'];

    public const CUSTOM_MAX = 40;

    /** Set automatically for Alteration & Repair orders (drives repair-specific rules). */
    public const SYSTEM = ['alteration_repair'];

    /** Older garment-by-name values: still on existing orders/appointments, still accepted on update. */
    public const LEGACY = ['barong', 'gown', 'suit', 'filipiniana', 'uniform', 'lab_gown', 'scrub_suit', 'corporate_wear'];

    /** @return list<string> */
    public static function all(): array
    {
        return [...self::STANDARD, 'accessories', ...self::SYSTEM, ...self::LEGACY];
    }

    /**
     * Every value an order in this shop may carry: the fixed ones plus the shop's
     * own types from its services' lists.
     *
     * @return list<string>
     */
    public static function allForStore(?int $storeId): array
    {
        if (! $storeId) {
            return self::all();
        }
        $own = Service::where('store_id', $storeId)->whereNotNull('garment_categories')
            ->pluck('garment_categories')->flatten()->filter()->all();

        return array_values(array_unique([...self::all(), ...$own]));
    }

    /**
     * Cleans a service's list: trimmed, no blanks or repeats, standard values kept
     * as they are and the shop's own names capped in length.
     *
     * @param  array<mixed>|null  $values
     * @return list<string>|null
     */
    public static function cleanServiceList(?array $values): ?array
    {
        // "Top", " top " or "Set" typed by hand are the standard values, not new names.
        $labels = ['top' => 'top', 'bottom' => 'bottom', 'set' => 'full_set', 'full_set' => 'full_set', 'outerwear' => 'outerwear', 'accessories' => 'accessories'];
        $clean = collect($values ?? [])
            ->filter(fn ($v) => is_string($v))
            ->map(fn (string $v) => $labels[mb_strtolower(trim($v))] ?? mb_substr(trim($v), 0, self::CUSTOM_MAX))
            ->filter()
            ->unique(fn (string $v) => mb_strtolower($v))
            ->values()
            ->all();

        return $clean === [] ? null : $clean;
    }
}

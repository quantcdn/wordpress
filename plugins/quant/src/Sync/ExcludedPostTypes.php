<?php

declare(strict_types=1);

namespace Quant\Sync;

use Quant\Core\Environment;

/**
 * Public post types that are never published to Quant.
 *
 * Some plugins register an internal type as public. InfiniteWP does so for its
 * activity log (`iwp_log`): each entry has a URL, and that URL shows a copy of
 * the home page.
 */
final class ExcludedPostTypes
{
    public const DEFAULTS = ['iwp_log'];

    public const VARIABLE = 'QUANT_EXCLUDED_POST_TYPES';

    /** Posts and pages are the site itself, so neither the variable nor the filter can exclude them. */
    private const REQUIRED = ['post', 'page'];

    /**
     * @return array<string>
     */
    public static function all(): array
    {
        $extra = array_map('trim', explode(',', Environment::raw(self::VARIABLE) ?? ''));

        /** This filter is documented in v2.0.8; it sets the public post types that are never published. */
        $types = (array) apply_filters('quant_excluded_post_types', array_merge(self::DEFAULTS, $extra));
        $types = array_filter($types, static fn(mixed $type): bool => is_string($type) && $type !== '');

        return array_values(array_unique(array_diff($types, self::REQUIRED)));
    }

    public static function contains(string $postType): bool
    {
        return in_array($postType, self::all(), true);
    }
}

<?php
/**
 * Site Health's page cache test looks at the headers of the home page. Cipi
 * says how nginx answered in X-Cache-Status (HIT, MISS, BYPASS…), which
 * WordPress knows only from 7.0: before, a site cached by Cipi was told it
 * has no page cache. This adds the header where WordPress lacks it.
 */

namespace Cipi\Cache;

// Asked for by its address: nothing. Not exit: Composer's autoloader can load
// this file before WordPress (Bedrock), and exit would end that process.
if (! defined('ABSPATH')) {
    return;
}

final class PageCacheTest
{
    public function register(): void
    {
        add_filter('site_status_page_cache_supported_cache_headers', [self::class, 'headers']);
    }

    /**
     * @param  array<string, (callable(string): bool)|null>  $headers  header => does this value say "cached"?
     * @return array<string, (callable(string): bool)|null>
     */
    public static function headers($headers): array
    {
        $headers = is_array($headers) ? $headers : [];
        if (! array_key_exists('x-cache-status', $headers)) {
            $headers['x-cache-status'] = static fn (string $value): bool => preg_match('/(^| |,)HIT(,| |$)/i', $value) === 1;
        }

        return $headers;
    }
}

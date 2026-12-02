<?php
/**
 * Plugin Name:       Cipi Cache
 * Plugin URI:        https://github.com/cipi-sh/cache-wp
 * Description:       Purges the pages of Cipi's nginx page cache that a change touches - the post, its archives, the home page, the feeds - and leaves the rest warm.
 * Version:           1.1.1
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * Author:            Cipi
 * Author URI:        https://cipi.sh
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       cipi-cache
 */

if (! defined('ABSPATH')) {
    exit;
}

define('CIPI_CACHE_VERSION', '1.1.1');
define('CIPI_CACHE_FILE', __FILE__);

// The classes in src/ are loaded by Composer's autoloader: the zip has its own, in vendor/;
// installed with `composer require`, the site's loads them.
if (is_readable(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

add_action('plugins_loaded', static function (): void {
    if (! class_exists(Cipi\Cache\Purger::class)) {
        add_action('admin_notices', static function (): void {
            if (current_user_can('activate_plugins')) {
                echo '<div class="notice notice-error"><p>Cipi Cache does nothing: its classes are not loaded. Install the zip of a release, or run <code>composer dump-autoload</code> in the plugin’s folder.</p></div>';
            }
        });

        return;
    }

    $app = (string) apply_filters('cipi_cache_app', Cipi\Cache\Purger::detectApp());
    // A multisite's sites share the app and its cache: "every page" is every
    // page of the site WordPress is on — https://shop.example.com/* — asked
    // when the change happens, since a request can move between sites.
    $site = is_multisite() ? static fn (): string => Cipi\Cache\Rules::path(home_url('/')) . '*' : null;
    $purger = new Cipi\Cache\Purger($app, null, $site);
    $settings = new Cipi\Cache\Settings();

    (new Cipi\Cache\Hooks($purger, $settings))->register();
    (new Cipi\Cache\NoCache())->register();
    (new Cipi\Cache\PageCacheTest())->register();
    (new Cipi\Cache\Admin($purger, $settings))->register();
    (new Cipi\Cache\Api($purger, $settings))->register();
    if (defined('WP_CLI') && WP_CLI) {
        WP_CLI::add_command('cipi-cache', new Cipi\Cache\Command($purger, $settings));
    }

    /**
     * For a theme or another plugin: cipi_cache_purge(['/landing/', '/events/*']);
     * Purged with everything else of the request, at its end.
     */
    $GLOBALS['cipi_cache_purger'] = $purger;
});

/**
 * Purge pages from code: paths (/x/), prefixes (/x/*) or URLs of the site.
 * Pass true to purge every page — of this site, on a multisite.
 *
 * @param  list<string>|string|true  $pages
 */
function cipi_cache_purge($pages): void
{
    $purger = $GLOBALS['cipi_cache_purger'] ?? null;
    if (! $purger instanceof Cipi\Cache\Purger) {
        return;
    }
    if ($pages === true) {
        $purger->everything('cipi_cache_purge(true)');

        return;
    }
    $purger->addMany((array) $pages, 'cipi_cache_purge()');
}

<?php
/**
 * Plugin Name: Cipi Demo
 * Description: Sample blog content and a deploy status page, to test WordPress apps on Cipi (cipi app create --wordpress): releases, shared/, wp-config.php, uploads, cron, asset build.
 * Version:     1.0.0
 * Author:      Cipi demo
 * License:     MIT
 *
 * A must-use plugin: WordPress loads it on its own, nothing to activate.
 * Remove wp-content/mu-plugins/cipi-demo.php and cipi-demo/ to get a plain WordPress.
 */

defined('ABSPATH') || exit;

define('CIPI_DEMO_VERSION', '1.0.0');
define('CIPI_DEMO_DIR', __DIR__ . '/cipi-demo');

require_once CIPI_DEMO_DIR . '/class-cipi-demo-status.php';
require_once CIPI_DEMO_DIR . '/class-cipi-demo-seeder.php';

/*
 * Sample content, once, on the first request after WordPress is installed
 * (or: wp cipi-demo seed).
 */
add_action('init', ['Cipi_Demo_Seeder', 'maybe_seed'], 20);

/*
 * Cron heartbeat: an event every minute that writes the time it ran.
 * Cipi sets DISABLE_WP_CRON and runs wp-cron.php from the app's crontab, so the
 * heartbeat keeps beating with no visitors at all.
 */
add_filter('cron_schedules', static function (array $schedules): array {
    $schedules['cipi_demo_minute'] = ['interval' => 60, 'display' => 'Every minute (Cipi demo)'];
    return $schedules;
});
add_action('cipi_demo_heartbeat', static function (): void {
    update_option('cipi_demo_cron_last', time(), false);
});
add_action('init', static function (): void {
    if (!wp_installing() && !wp_next_scheduled('cipi_demo_heartbeat')) {
        wp_schedule_event(time(), 'cipi_demo_minute', 'cipi_demo_heartbeat');
    }
});

/* The status, as a page ([cipi_demo_status]) and as JSON (/wp-json/cipi-demo/v1/status). */
add_shortcode('cipi_demo_status', ['Cipi_Demo_Status', 'render']);
add_action('rest_api_init', static function (): void {
    register_rest_route('cipi-demo/v1', '/status', [
        'methods'             => 'GET',
        'permission_callback' => '__return_true',
        'callback'            => static function () {
            $response = rest_ensure_response(Cipi_Demo_Status::report(current_user_can('manage_options')));
            $response->header('Cache-Control', 'no-store');
            return $response;
        },
    ]);
});

/* Which release answered, at the bottom of every page and in the toolbar. */
add_action('wp_footer', ['Cipi_Demo_Status', 'footer_badge'], 100);
add_action('admin_bar_menu', static function (WP_Admin_Bar $bar): void {
    if (!current_user_can('manage_options')) {
        return;
    }
    $release = Cipi_Demo_Status::release();
    $bar->add_node([
        'id'    => 'cipi-demo-release',
        'title' => 'Release ' . esc_html($release['name'] ?? '—'),
        'href'  => esc_url(home_url('/deploy-status/')),
    ]);
}, 100);

/* WP-CLI: wp cipi-demo status | wp cipi-demo seed [--force] */
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('cipi-demo status', static function (array $args, array $assoc): void {
        $rows = array_map(static fn (array $c): array => [
            'check' => $c['label'],
            'state' => $c['state'],
            'value' => $c['value'],
        ], Cipi_Demo_Status::checks(true));
        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, ['check', 'state', 'value']);
    }, ['shortdesc' => 'What the Cipi demo checks: release, shared files, database, cron, uploads.']);

    WP_CLI::add_command('cipi-demo seed', static function (array $args, array $assoc): void {
        if (get_option('cipi_demo_seeded') && empty($assoc['force'])) {
            WP_CLI::warning('Already seeded. Use --force to add the sample content again.');
            return;
        }
        Cipi_Demo_Seeder::seed();
        update_option('cipi_demo_seeded', ['version' => CIPI_DEMO_VERSION, 'at' => time()], false);
        WP_CLI::success('Sample content created.');
    }, ['shortdesc' => 'Creates the sample posts, pages and images.', 'synopsis' => [
        ['type' => 'flag', 'name' => 'force', 'optional' => true, 'description' => 'Seed even if already done.'],
    ]]);
}

<?php
/**
 * What a Cipi WordPress app should look like from the inside, checked at every
 * request: the release that answered, Cipi's wp-config.php and .env from
 * shared/, the uploads in shared/, the database, the cron, the asset build.
 */

defined('ABSPATH') || exit;

final class Cipi_Demo_Status
{
    /** The release serving this request: releases/<n> and the commit Deployer wrote in REVISION. */
    public static function release(): array
    {
        $root = untrailingslashit(ABSPATH);
        $real = realpath($root) ?: $root;
        $name = preg_match('#/releases/([^/]+)$#', $real, $m) ? $m[1] : null;
        $revision = null;
        if (is_readable($real . '/REVISION')) {
            $revision = trim((string) file_get_contents($real . '/REVISION')) ?: null;
        }

        return ['path' => $real, 'name' => $name, 'revision' => $revision];
    }

    /**
     * @return list<array{key: string, label: string, state: string, value: string, hint: string}>
     *         state: ok | warn | info
     */
    public static function checks(bool $detailed = false): array
    {
        global $wpdb;
        $checks = [];
        $add = static function (string $key, string $label, string $state, string $value, string $hint = '') use (&$checks): void {
            $checks[] = compact('key', 'label', 'state', 'value', 'hint');
        };

        // Release
        $release = self::release();
        if ($release['name'] !== null) {
            $add('release', 'Release', 'ok', 'releases/' . $release['name'] . ($detailed ? ' (' . $release['path'] . ')' : ''));
        } else {
            $add('release', 'Release', 'warn', $detailed ? $release['path'] : 'not in releases/',
                'Not served from releases/<n>: is this a Cipi WordPress app (cipi app create --wordpress)?');
        }
        $add('revision', 'Commit', $release['revision'] ? 'ok' : 'info',
            $release['revision'] ? substr($release['revision'], 0, 12) : 'no REVISION file',
            $release['revision'] ? '' : 'Deployer writes the deployed commit to REVISION in the release.');

        // wp-config.php and .env from shared/
        $config = ABSPATH . 'wp-config.php';
        $config_real = realpath($config) ?: $config;
        $from_shared = is_link($config) && str_contains($config_real, '/shared/');
        $add('wp_config', 'wp-config.php', $from_shared ? 'ok' : 'warn',
            $from_shared ? 'linked from shared/' . ($detailed ? ' (' . $config_real . ')' : '') : ($detailed ? $config_real : 'not linked from shared/'),
            $from_shared ? '' : 'Cipi links shared/wp-config.php into every release, in place of the repository\'s.');
        $add('env', 'Environment type', 'info', wp_get_environment_type(),
            'WP_ENVIRONMENT_TYPE in the .env: sudo cipi app env <app>');

        // Database
        $server = method_exists($wpdb, 'db_server_info') ? (string) $wpdb->db_server_info() : '';
        $ok = (bool) $wpdb->get_var('SELECT 1');
        $add('database', 'Database', $ok ? 'ok' : 'warn',
            $ok ? trim(($detailed ? DB_NAME . ' on ' : '') . ($server ?: $wpdb->db_version())) : 'no answer');

        // Uploads in shared/
        $uploads = wp_upload_dir(null, false);
        $link = WP_CONTENT_DIR . '/uploads';
        $shared = is_link($link) && str_contains((string) realpath($link), '/shared/');
        $writable = wp_is_writable($uploads['basedir']);
        $add('uploads', 'Uploads', $shared && $writable ? 'ok' : 'warn',
            ($shared ? 'shared/' : 'in the release') . ($writable ? ', writable' : ', NOT writable') . ($detailed ? ' (' . (realpath($uploads['basedir']) ?: $uploads['basedir']) . ')' : ''),
            $shared ? 'Files uploaded before this release are still here: check the images of the sample posts.' : 'wp-content/uploads should be a link to shared/wp-content/uploads, or uploads are lost at the next deploy.');
        $seeded = (array) get_option('cipi_demo_images', []);
        if ($seeded) {
            $missing = array_filter($seeded, static fn ($id) => !is_file((string) get_attached_file((int) $id)));
            $add('uploads_kept', 'Sample images', $missing ? 'warn' : 'ok',
                count($seeded) - count($missing) . ' of ' . count($seeded) . ' on disk',
                $missing ? 'Some images uploaded by an earlier release are gone: uploads are not shared.' : '');
        }

        // Code from Git
        $mods = defined('DISALLOW_FILE_MODS') && DISALLOW_FILE_MODS;
        $add('file_mods', 'DISALLOW_FILE_MODS', $mods ? 'ok' : 'warn', $mods ? 'true' : 'false',
            $mods ? 'Plugins, themes and core come from Git, not from wp-admin.' : 'A plugin installed from wp-admin lives in the release and is gone at the next deploy.');

        // Cron
        $last = (int) get_option('cipi_demo_cron_last', 0);
        $disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        if ($last === 0) {
            $add('cron', 'Cron', 'info', 'no run yet' . ($disabled ? ' (DISABLE_WP_CRON)' : ''),
                'Cipi runs wp-cron.php every minute from the app\'s crontab: wait a minute and reload.');
        } else {
            $ago = time() - $last;
            $add('cron', 'Cron', $ago <= 180 ? 'ok' : 'warn',
                sprintf('last run %s ago%s', human_time_diff($last), $disabled ? ', DISABLE_WP_CRON' : ', on page views'),
                $ago <= 180 ? '' : 'No run in the last 3 minutes: check the app\'s crontab (crontab -l as the app user).');
        }

        // Optional asset build (cipi app create --wordpress --node-build="npm run build")
        $build_file = get_stylesheet_directory() . '/assets/build-info.json';
        $build = is_readable($build_file) ? json_decode((string) file_get_contents($build_file), true) : null;
        $add('build', 'Asset build', is_array($build) ? 'ok' : 'info',
            is_array($build) ? sprintf('built %s with Node %s', $build['builtAt'] ?? '?', $build['node'] ?? '?') : 'not built',
            is_array($build) ? '' : 'Optional: --node-build="npm run build" writes the theme\'s assets/build-info.json at every deploy.');

        // Runtime
        $opcache = function_exists('opcache_get_status') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN);
        $add('php', 'PHP', 'info', PHP_VERSION . ' (' . PHP_SAPI . ($opcache ? ', OPcache on' : '') . ')');
        $add('wordpress', 'WordPress', 'info', get_bloginfo('version') . ', theme ' . wp_get_theme()->get('Name'));
        $add('https', 'HTTPS', is_ssl() ? 'ok' : 'info', is_ssl() ? 'yes' : 'no',
            is_ssl() ? '' : 'Plain HTTP: fine before the certificate (sudo cipi ssl install <app>).');
        $add('object_cache', 'Object cache', 'info', wp_using_ext_object_cache() ? 'persistent (drop-in)' : 'none',
            'sudo cipi cache <app> object on — then the Redis Object Cache plugin.');
        $cipi_cache = in_array('cipi-cache/cipi-cache.php', (array) get_option('active_plugins', []), true);
        $add('cipi_cache', 'Cipi Cache plugin', 'info', $cipi_cache ? 'active' : 'inactive',
            'Committed in wp-content/plugins/cipi-cache: activate it after sudo cipi cache <app> on.');
        $add('rendered', 'Rendered at', 'info', gmdate('Y-m-d H:i:s') . ' UTC',
            'With the page cache on, an older time here means the page came from nginx\'s cache.');

        return $checks;
    }

    /** For the REST route: paths and database name only for administrators. */
    public static function report(bool $detailed): array
    {
        $release = self::release();
        $checks = self::checks($detailed);

        return [
            'ok'       => !in_array('warn', array_column($checks, 'state'), true),
            'release'  => $release['name'],
            'revision' => $release['revision'],
            'checks'   => array_map(static fn (array $c): array => array_diff_key($c, ['hint' => 0]), $checks),
        ];
    }

    /** [cipi_demo_status] */
    public static function render(): string
    {
        $checks = self::checks(current_user_can('manage_options'));
        $icons = ['ok' => '✓', 'warn' => '!', 'info' => 'i'];
        $out = '<div class="cipi-demo-status"><table><tbody>';
        foreach ($checks as $c) {
            $out .= sprintf(
                '<tr class="is-%1$s"><td class="cipi-demo-state" title="%1$s">%2$s</td><th scope="row">%3$s</th><td><code>%4$s</code>%5$s</td></tr>',
                esc_attr($c['state']),
                $icons[$c['state']] ?? '',
                esc_html($c['label']),
                esc_html($c['value']),
                $c['hint'] !== '' ? '<br><small>' . esc_html($c['hint']) . '</small>' : ''
            );
        }
        $out .= '</tbody></table>';
        $out .= '<p><small>JSON: <a href="' . esc_url(rest_url('cipi-demo/v1/status')) . '"><code>/wp-json/cipi-demo/v1/status</code></a> · WP-CLI: <code>wp cipi-demo status</code></small></p></div>';

        return $out . self::styles();
    }

    public static function footer_badge(): void
    {
        $r = self::release();
        $parts = array_filter([
            'Cipi demo',
            $r['name'] !== null ? 'release ' . $r['name'] : 'not a release',
            $r['revision'] ? substr($r['revision'], 0, 7) : null,
            'PHP ' . PHP_VERSION,
            'rendered ' . gmdate('H:i:s') . ' UTC',
        ]);
        printf(
            '<div class="cipi-demo-badge"><a href="%s">%s</a></div>%s',
            esc_url(home_url('/deploy-status/')),
            esc_html(implode(' · ', $parts)),
            self::styles()
        );
    }

    private static function styles(): string
    {
        static $printed = false;
        if ($printed) {
            return '';
        }
        $printed = true;

        return '<style>
.cipi-demo-badge{position:fixed;right:12px;bottom:12px;z-index:9999;font:12px/1.4 ui-monospace,SFMono-Regular,Menlo,monospace;background:#0f1720;color:#ccfbf1;padding:6px 10px;border-radius:4px;box-shadow:0 2px 8px rgba(0,0,0,.25)}
.cipi-demo-badge a{color:inherit;text-decoration:none}
.cipi-demo-status table{width:100%;border-collapse:collapse;font-size:.9em}
.cipi-demo-status th,.cipi-demo-status td{padding:.55em .6em;border-bottom:1px solid rgba(127,127,127,.25);text-align:left;vertical-align:top}
.cipi-demo-status th{white-space:nowrap;font-weight:600}
.cipi-demo-status small{opacity:.75}
.cipi-demo-state{width:1.6em;text-align:center;font-weight:700;border-radius:3px}
.cipi-demo-status .is-ok .cipi-demo-state{color:#0f766e}
.cipi-demo-status .is-warn .cipi-demo-state{color:#b91c1c}
.cipi-demo-status .is-info .cipi-demo-state{color:#64748b}
</style>';
    }
}

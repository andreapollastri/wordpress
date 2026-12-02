<?php
/**
 * The Cipi Cache page (its own menu, a React page made of WordPress's own
 * components: the connection, how Cipi caches the site, the settings, the
 * last purges), the toolbar menu, and the purge links in the lists of posts.
 */

namespace Cipi\Cache;

// Asked for by its address: nothing. Not exit: Composer's autoloader can load
// this file before WordPress (Bedrock), and exit would end that process.
if (! defined('ABSPATH')) {
    return;
}

final class Admin
{
    public const CAP = 'manage_options';

    public const SLUG = 'cipi-cache';

    /** The log, a page of its own under the menu. */
    public const LOG_SLUG = 'cipi-cache-log';

    /** The pages' hooks, as WordPress names them: the settings, the log. */
    public const HOOKS = ['toplevel_page_cipi-cache' => 'settings', 'cipi-cache_page_cipi-cache-log' => 'log'];

    /**
     * Cipi's mark (cipi.sh) in one colour: four squares, the top right one with its prompt (>_) cut out.
     * One path, so WordPress paints it in the colours of the admin menu.
     */
    public const MARK = 'M2 2h28v28H2zM2 34h28v28H2zM34 34h28v28H34zM34 2h28v28H34zM41.41 7.59 49.83 16 41.41 24.41 38.59 21.59 44.17 16 38.59 10.41zM49 20h8v4h-8z';

    public function __construct(private Purger $purger, private Settings $settings) {}

    /** The mark as an SVG, filled with $fill (a colour, or currentColor). */
    public static function markSvg(string $fill): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><path fill="' . $fill . '" fill-rule="evenodd" d="' . self::MARK . '"/></svg>';
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('init', [$this, 'settings']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
        add_action('admin_bar_menu', [$this, 'toolbar'], 100);
        add_action('wp_enqueue_scripts', [$this, 'toolbarStyle']);
        add_action('admin_enqueue_scripts', [$this, 'toolbarStyle']);
        add_action('admin_init', [$this, 'oldAddress']);
        add_action('admin_post_cipi_cache_purge', [$this, 'handlePurge']);
        add_filter('post_row_actions', [$this, 'rowAction'], 10, 2);
        add_filter('page_row_actions', [$this, 'rowAction'], 10, 2);
        add_filter('plugin_action_links_' . plugin_basename(CIPI_CACHE_FILE), [$this, 'pluginLinks']);
        add_action('admin_notices', [$this, 'notice']);
    }

    public static function pageUrl(string $slug = self::SLUG): string
    {
        return admin_url('admin.php?page=' . $slug);
    }

    public function menu(): void
    {
        $icon = 'data:image/svg+xml;base64,' . base64_encode(self::markSvg('#a7aaad'));
        add_menu_page('Cipi Cache', 'Cipi Cache', self::CAP, self::SLUG, [$this, 'page'], $icon, 81);
        add_submenu_page(self::SLUG, 'Cipi Cache', 'Settings', self::CAP, self::SLUG, [$this, 'page']);
        add_submenu_page(self::SLUG, 'Log ‹ Cipi Cache', 'Log', self::CAP, self::LOG_SLUG, [$this, 'page']);
    }

    /** Registered on init, not admin_init: the settings page saves through the REST API. */
    public function settings(): void
    {
        register_setting('cipi_cache', Settings::OPTION, [
            'type' => 'object',
            'default' => ['enabled' => true, 'mode' => Settings::MODE_SMART, 'always' => []],
            'sanitize_callback' => [Settings::class, 'sanitize'],
            'show_in_rest' => ['schema' => Settings::schema()],
        ]);
    }

    /** The page was under Tools before: a bookmark to it still gets there. */
    public function oldAddress(): void
    {
        global $pagenow;
        if ($pagenow === 'tools.php' && ($_GET['page'] ?? '') === self::SLUG) {
            wp_safe_redirect(self::pageUrl());
            exit;
        }
    }

    /** @param  list<string>|array<string, string>  $links */
    public function pluginLinks(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(self::pageUrl()) . '">Settings</a>');

        return $links;
    }

    public function assets(string $hook): void
    {
        if (! isset(self::HOOKS[$hook])) {
            return;
        }
        // Built by `npm run build` (js/ → assets/): page.asset.php lists the scripts of WordPress the page uses.
        $dir = dirname(CIPI_CACHE_FILE) . '/assets/';
        if (! is_file($dir . 'page.asset.php')) {
            return;
        }
        $asset = require $dir . 'page.asset.php';
        $url = plugin_dir_url(CIPI_CACHE_FILE) . 'assets/';
        wp_enqueue_style('cipi-cache-admin', $url . 'page.css', ['wp-components'], $asset['version']);
        wp_style_add_data('cipi-cache-admin', 'rtl', 'replace');
        wp_enqueue_script('cipi-cache-admin', $url . 'page.js', $asset['dependencies'], $asset['version'], true);
        wp_add_inline_script('cipi-cache-admin', 'window.cipiCache = ' . wp_json_encode($this->boot(self::HOOKS[$hook])) . ';', 'before');
    }

    /**
     * What the page shows when it opens, so it has no loading state.
     *
     * @param  string  $view  `settings` or `log`
     * @return array<string, mixed>
     */
    public function boot(string $view = 'settings'): array
    {
        $app = $this->purger->app();

        return [
            'app' => $app,
            'validApp' => Purger::validApp($app),
            'canRun' => Purger::canRun(),
            'command' => 'sudo ' . Purger::HELPER . ' ' . $app . ' <page>…',
            'settings' => $this->settings->all(),
            // How Cipi caches the site is asked of Cipi: only on the page that shows it.
            'cache' => $view === 'settings' ? $this->purger->status()->rows($app) : [],
            'log' => self::logRows($this->settings),
            'version' => CIPI_CACHE_VERSION,
            'view' => $view,
            'logUrl' => self::pageUrl(self::LOG_SLUG),
        ];
    }

    public function page(): void
    {
        ?>
        <div class="wrap cipi-cache-wrap">
            <h1 class="screen-reader-text">Cipi Cache</h1>
            <div id="cipi-cache-root"></div>
            <noscript><p>This page needs JavaScript.</p></noscript>
        </div>
        <?php
    }

    /** @param  \WP_Admin_Bar  $bar */
    public function toolbar($bar): void
    {
        if (! current_user_can(self::CAP)) {
            return;
        }
        $bar->add_node([
            'id' => 'cipi-cache',
            'title' => '<span class="ab-icon" aria-hidden="true">' . self::markSvg('currentColor') . '</span><span class="ab-label">Cipi Cache</span>',
            'href' => self::pageUrl(),
            'meta' => ['title' => 'Cipi Cache'],
        ]);
        $bar->add_node(['parent' => 'cipi-cache', 'id' => 'cipi-cache-settings', 'title' => 'Settings', 'href' => self::pageUrl()]);
        $bar->add_node(['parent' => 'cipi-cache', 'id' => 'cipi-cache-log', 'title' => 'Log', 'href' => self::pageUrl(self::LOG_SLUG)]);
        if (! is_admin()) {
            $host = sanitize_text_field(wp_unslash((string) ($_SERVER['HTTP_HOST'] ?? '')));
            $uri = wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '/'));
            $path = Rules::path(set_url_scheme('http://' . $host . $uri));
            $bar->add_node(['parent' => 'cipi-cache', 'id' => 'cipi-cache-this', 'title' => 'Purge this page', 'href' => self::purgeUrl('page', $path)]);
        }
        $bar->add_node(['parent' => 'cipi-cache', 'id' => 'cipi-cache-all', 'title' => 'Purge every page', 'href' => self::purgeUrl('all')]);
    }

    /** The mark in the toolbar, of the admin and of the site: on a phone it is all the toolbar shows. */
    public function toolbarStyle(): void
    {
        if (! is_admin_bar_showing() || ! current_user_can(self::CAP)) {
            return;
        }
        wp_add_inline_style('admin-bar', '#wpadminbar #wp-admin-bar-cipi-cache>.ab-item .ab-icon{display:inline-flex;align-items:center;height:24px;margin-right:6px}#wpadminbar #wp-admin-bar-cipi-cache>.ab-item .ab-icon svg{width:16px;height:16px}@media screen and (max-width:782px){#wpadminbar #wp-admin-bar-cipi-cache{display:block}#wpadminbar #wp-admin-bar-cipi-cache>.ab-item{width:52px;text-align:center}#wpadminbar #wp-admin-bar-cipi-cache>.ab-item .ab-icon{height:38px;margin:0;justify-content:center;width:52px}#wpadminbar #wp-admin-bar-cipi-cache>.ab-item .ab-icon svg{width:26px;height:26px}}');
    }

    /** @param  array<string, string>  $actions */
    public function rowAction(array $actions, \WP_Post $post): array
    {
        if (current_user_can(self::CAP) && $post->post_status === 'publish') {
            $actions['cipi_cache'] = '<a href="' . esc_url(self::purgeUrl('post', (string) $post->ID)) . '">Purge from cache</a>';
        }

        return $actions;
    }

    public static function purgeUrl(string $what, string $target = ''): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=cipi_cache_purge&what=' . rawurlencode($what) . '&target=' . rawurlencode($target)), 'cipi_cache_purge');
    }

    /** The toolbar and the lists of posts: purge, then back where the click was. */
    public function handlePurge(): void
    {
        if (! current_user_can(self::CAP)) {
            wp_die('You are not allowed to do this.', 403);
        }
        check_admin_referer('cipi_cache_purge');
        $what = sanitize_key((string) ($_GET['what'] ?? ''));
        $target = wp_unslash((string) ($_GET['target'] ?? ''));
        switch ($what) {
            case 'all':
                $this->purger->everything(Reason::of('by_hand'));
                break;
            case 'post':
                $post = get_post((int) $target);
                if ($post instanceof \WP_Post) {
                    $this->purger->addMany(Rules::forPost($post), Reason::of('by_hand_post', $post->post_name));
                }
                break;
            case 'page':
                $this->purger->add($target, Reason::of('by_hand'));
                break;
        }
        $result = $this->purger->flush();
        $this->settings->record($result);
        set_transient('cipi_cache_notice_' . get_current_user_id(), $result, 60);
        wp_safe_redirect(wp_get_referer() ?: self::pageUrl());
        exit;
    }

    public function notice(): void
    {
        $key = 'cipi_cache_notice_' . get_current_user_id();
        $result = get_transient($key);
        if (! is_array($result)) {
            return;
        }
        delete_transient($key);
        $class = $result['ok'] ? 'notice-success' : 'notice-error';
        echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><p><strong>Cipi Cache.</strong> ' . esc_html(self::purged($result)) . '</p></div>';
    }

    /**
     * What a purge did, in a sentence.
     *
     * @param  array{ok: bool, everything: bool, pages: list<string>, output: string, sites?: list<string>}  $result
     */
    public static function purged(array $result): string
    {
        if (! $result['ok']) {
            return 'The cache could not be purged: ' . $result['output'];
        }
        if ($result['everything']) {
            return 'Every cached page was purged.';
        }

        return ($result['sites'] ?? []) !== [] && count($result['pages']) === count($result['sites'])
            ? 'Every cached page of this site was purged.'
            : self::pages(count($result['pages'])) . ' purged from the cache.';
    }

    /**
     * What a connection check found: `ok`, `off` (Cipi answers, the page cache is off) or `error`, and a sentence.
     *
     * @param  array{ok: bool, output: string}  $result
     * @return array{state: string, text: string}
     */
    public static function checked(array $result, string $app): array
    {
        if (! $result['ok']) {
            return ['state' => 'error', 'text' => 'Cipi could not be reached: ' . $result['output']];
        }
        if (str_contains($result['output'], 'is off')) {
            return ['state' => 'off', 'text' => 'Cipi answers, and the page cache of this app is off: turn it on with sudo cipi cache ' . $app . ' on (or from the Cipi panel).'];
        }

        return ['state' => 'ok', 'text' => 'Cipi answers: this site can purge its pages.'];
    }

    /**
     * The log, put into words for the reader.
     *
     * @return list<array{time: int, when: string, why: string, purged: string, ok: bool, output: string}>
     */
    public static function logRows(Settings $settings): array
    {
        $rows = [];
        foreach ($settings->log() as $row) {
            $rows[] = [
                'time' => (int) $row['time'],
                'when' => wp_date('Y-m-d H:i:s', (int) $row['time']),
                'why' => Reason::labels((array) $row['reasons']),
                'purged' => $row['everything'] ? 'every page' : (! empty($row['sites']) && (int) $row['sites'] === (int) $row['count'] ? 'every page of this site' : self::loggedPages($row)),
                'ok' => (bool) $row['ok'],
                'output' => (string) $row['output'],
            ];
        }

        return $rows;
    }

    /** "1 page", "3 pages". */
    public static function pages(int $count): string
    {
        return $count === 1 ? '1 page' : $count . ' pages';
    }

    /**
     * "3 pages: /a/ /b/ /c/", the first six of a purge in the log.
     *
     * @param  array<string, mixed>  $row
     */
    private static function loggedPages(array $row): string
    {
        $count = (int) $row['count'];
        $shown = implode(' ', array_slice((array) $row['pages'], 0, 6)) . ($count > 6 ? ' …' : '');

        return self::pages($count) . ': ' . $shown;
    }
}

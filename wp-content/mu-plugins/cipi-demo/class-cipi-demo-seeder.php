<?php
/**
 * The sample blog: categories, posts with featured images (uploaded to
 * wp-content/uploads, which Cipi keeps in shared/), two pages, a comment,
 * the Cipi Blog child theme and pretty permalinks (nginx's try_files).
 */

defined('ABSPATH') || exit;

final class Cipi_Demo_Seeder
{
    public static function maybe_seed(): void
    {
        if (wp_installing() || !is_blog_installed() || get_option('cipi_demo_seeded')) {
            return;
        }
        // One request seeds: add_option() fails when another one got there first.
        if (!add_option('cipi_demo_seeding', time(), '', false)) {
            if (time() - (int) get_option('cipi_demo_seeding') < 300) {
                return;
            }
            update_option('cipi_demo_seeding', time(), false);
        }
        try {
            self::seed();
            update_option('cipi_demo_seeded', ['version' => CIPI_DEMO_VERSION, 'at' => time()], false);
        } catch (Throwable $e) {
            error_log('Cipi demo: seeding failed: ' . $e->getMessage());
        } finally {
            delete_option('cipi_demo_seeding');
        }
    }

    public static function seed(): void
    {
        // The child theme committed in the repository.
        if (wp_get_theme('cipi-blog')->exists() && get_stylesheet() !== 'cipi-blog') {
            switch_theme('cipi-blog');
        }

        // Pretty permalinks: on nginx nothing to write, the vhost sends them to index.php.
        global $wp_rewrite;
        $wp_rewrite->set_permalink_structure('/%year%/%monthnum%/%postname%/');
        flush_rewrite_rules(false);
        update_option('posts_per_page', 6);

        // WordPress's own samples make room for these.
        foreach (['hello-world' => 'post', 'sample-page' => 'page'] as $slug => $type) {
            $p = get_page_by_path($slug, OBJECT, $type);
            if ($p && $p->post_status !== 'trash') {
                wp_trash_post($p->ID);
            }
        }

        $deploys = self::category('Deploys', 'How a release goes live, and back.');
        $notes = self::category('Server notes', 'What the server keeps between releases.');

        $images = [
            'releases' => self::image('releases.jpg', 'Releases, side by side'),
            'shared'   => self::image('shared.jpg', 'What outlives a release'),
            'rollback' => self::image('rollback.jpg', 'One step back'),
        ];
        update_option('cipi_demo_images', array_values(array_filter($images)), false);

        $posts = [
            [
                'title'    => 'Hello from a release',
                'days'     => 6,
                'cat'      => $deploys,
                'image'    => 'releases',
                'excerpt'  => 'This site is a commit: every deploy checks it out into a folder of its own and switches to it in one step.',
                'body'     => [
                    'This WordPress was not uploaded over SFTP: it is a Git repository. Every deploy checks the commit out into <code>releases/&lt;n&gt;</code>, links what has to survive from <code>shared/</code>, and only then moves <code>current</code> to it.',
                    'Look at the bottom-right corner of the page: the badge says which release rendered it, and which commit. Push a change, deploy, reload — the number goes up and the page never answers with half of each.',
                    'The <a href="/deploy-status/">Deploy status</a> page checks the rest: Cipi\'s wp-config.php, the uploads, the database, the cron.',
                ],
                'comment'  => 'First comment, written by the demo. Comments live in the database, so they survive every deploy too.',
            ],
            [
                'title'   => 'What lives in shared/',
                'days'    => 5,
                'cat'     => $notes,
                'image'   => 'shared',
                'excerpt' => 'The uploads, the .env and the wp-config.php that reads it: three things a deploy never replaces.',
                'body'    => [
                    'A release is replaced whole at the next deploy. What must outlive it lives once, in <code>shared/</code>, and is linked into each release:',
                    '<strong>wp-content/uploads</strong> — the images of these posts were uploaded once, by the first release that ran. If they still show after a few deploys, the link works.',
                    '<strong>.env</strong> — the database, the salts, WP_HOME and WP_SITEURL. Change them with <code>sudo cipi app env &lt;app&gt;</code>.',
                    '<strong>wp-config.php</strong> — written by Cipi, reads the .env. A wp-config.php committed in the repository is replaced by it at every deploy.',
                ],
            ],
            [
                'title'   => 'Rolling back',
                'days'    => 4,
                'cat'     => $deploys,
                'image'   => 'rollback',
                'excerpt' => 'A deploy that fails leaves the site as it was. A deploy that succeeds and is wrong is one command away from the previous one.',
                'body'    => [
                    'Deployer keeps the last releases on disk. When one goes live and turns out to be wrong, <code>sudo cipi deploy &lt;app&gt; --rollback</code> moves <code>current</code> back to the previous release.',
                    'Try it: deploy twice, note the release number in the badge, roll back, reload. The uploads and the database are untouched — they were never in the release.',
                ],
            ],
            [
                'title'   => 'Cron without visitors',
                'days'    => 3,
                'cat'     => $notes,
                'image'   => 'releases',
                'excerpt' => 'WordPress\'s cron runs every minute from the app\'s crontab, not when someone happens to load a page.',
                'body'    => [
                    'Cipi sets <code>DISABLE_WP_CRON</code> and adds <code>wp-cron.php</code> of the live release to the app\'s crontab, every minute.',
                    'This demo schedules an event every minute that writes the time it ran: the Deploy status page shows how long ago. Leave the site alone for a few minutes and check again.',
                ],
            ],
            [
                'title'   => 'Plugins come from Git',
                'days'    => 2,
                'cat'     => $notes,
                'image'   => 'shared',
                'excerpt' => 'DISALLOW_FILE_MODS: no installs or updates from wp-admin. Commit the plugin, deploy.',
                'body'    => [
                    'A plugin installed from wp-admin would be written into the current release, and the next deploy would replace that release without it. So Cipi turns file changes off in the .env, and plugins, themes and WordPress itself come from the repository.',
                    'This repository commits one: <strong>Cipi Cache</strong>, in <code>wp-content/plugins/cipi-cache</code>. Turn the page cache on with <code>sudo cipi cache &lt;app&gt; on</code>, activate the plugin, and an edit purges the pages it touches.',
                ],
            ],
            [
                'title'   => 'Building assets at deploy time',
                'days'    => 1,
                'cat'     => $deploys,
                'image'   => 'rollback',
                'excerpt' => 'An optional build step runs in the new release before it goes live.',
                'body'    => [
                    'With <code>--node-build="npm run build"</code> Cipi runs the command in each new release before <code>current</code> moves. Here the build only writes <code>assets/build-info.json</code> in the theme — enough to see on the Deploy status page that it ran, and when.',
                    'A build that fails stops the deploy: the site stays on the release it had.',
                ],
            ],
        ];

        $first = 0;
        foreach ($posts as $p) {
            $id = wp_insert_post([
                'post_type'     => 'post',
                'post_status'   => 'publish',
                'post_title'    => $p['title'],
                'post_excerpt'  => $p['excerpt'],
                'post_content'  => self::blocks($p['body']),
                'post_date'     => gmdate('Y-m-d H:i:s', time() - $p['days'] * DAY_IN_SECONDS),
                'post_category' => array_filter([$p['cat']]),
                'tags_input'    => ['cipi', 'demo'],
            ], true);
            if (is_wp_error($id)) {
                throw new RuntimeException($id->get_error_message());
            }
            $first = $first ?: $id;
            if (!empty($images[$p['image']])) {
                set_post_thumbnail($id, $images[$p['image']]);
            }
            if (!empty($p['comment'])) {
                wp_insert_comment([
                    'comment_post_ID'      => $id,
                    'comment_author'       => 'Cipi demo',
                    'comment_author_email' => 'demo@example.com',
                    'comment_content'      => $p['comment'],
                    'comment_approved'     => 1,
                ]);
            }
        }

        self::page('deploy-status', 'Deploy status', "<!-- wp:paragraph -->\n<p>Checked at every request — reload after a deploy.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:shortcode -->\n[cipi_demo_status]\n<!-- /wp:shortcode -->");
        self::page('about', 'About', self::blocks([
            'A sample blog to try WordPress apps on <a href="https://cipi.sh">Cipi</a>: a Git repository with WordPress, a child theme, a plugin and a must-use plugin, deployed in releases.',
            'Everything here was written by the demo the first time the site ran. Delete it, or keep writing.',
        ]));
    }

    /** Paragraph blocks from HTML strings. */
    private static function blocks(array $paragraphs): string
    {
        return implode("\n\n", array_map(
            static fn (string $p): string => "<!-- wp:paragraph -->\n<p>{$p}</p>\n<!-- /wp:paragraph -->",
            $paragraphs
        ));
    }

    private static function category(string $name, string $description): int
    {
        $term = term_exists($name, 'category');
        if (!$term) {
            $term = wp_insert_term($name, 'category', ['description' => $description]);
        }

        return is_wp_error($term) ? 0 : (int) $term['term_id'];
    }

    private static function page(string $slug, string $title, string $content): void
    {
        if (get_page_by_path($slug)) {
            return;
        }
        wp_insert_post([
            'post_type'    => 'page',
            'post_status'  => 'publish',
            'post_name'    => $slug,
            'post_title'   => $title,
            'post_content' => $content,
        ]);
    }

    /** Uploads one of the demo's images as an attachment: wp-content/uploads/<year>/<month>/. */
    private static function image(string $file, string $title): int
    {
        $source = CIPI_DEMO_DIR . '/images/' . $file;
        if (!is_readable($source)) {
            return 0;
        }
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $upload = wp_upload_bits('cipi-demo-' . $file, null, (string) file_get_contents($source));
        if (!empty($upload['error'])) {
            error_log('Cipi demo: upload failed: ' . $upload['error']);
            return 0;
        }
        $type = wp_check_filetype($upload['file']);
        $id = wp_insert_attachment([
            'post_mime_type' => $type['type'],
            'post_title'     => $title,
            'post_status'    => 'inherit',
        ], $upload['file']);
        if (is_wp_error($id) || !$id) {
            return 0;
        }
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $upload['file']));
        update_post_meta($id, '_wp_attachment_image_alt', $title);

        return (int) $id;
    }
}

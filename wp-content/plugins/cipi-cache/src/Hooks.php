<?php
/**
 * The events of WordPress that change what a visitor sees, and the pages
 * each one touches. Everything is collected during the request and purged
 * once, at `shutdown`, in one call to Cipi.
 *
 * | Event                                         | Purged                                        |
 * | --------------------------------------------- | --------------------------------------------- |
 * | A post published, updated, unpublished        | the post, its archives, the listings          |
 * | Its slug or its parent changed                | the old address too                           |
 * | A post trashed or deleted                     | the same, from before it went                 |
 * | A comment approved, edited, removed           | the post (its comment pages and feed)          |
 * | A term edited or deleted                      | the term, its parents, the listings           |
 * | Stock or price of a WooCommerce product       | the product, its categories, the shop         |
 * | A menu, a widget, the theme, the Customizer,  | every page (they are on every page)           |
 * | the site's title or permalinks, an update     |                                               |
 *
 * Drafts, revisions, autosaves and private content are never public pages:
 * changing them purges nothing.
 */

namespace Cipi\Cache;

// Asked for by its address: nothing. Not exit: Composer's autoloader can load
// this file before WordPress (Bedrock), and exit would end that process.
if (! defined('ABSPATH')) {
    return;
}

final class Hooks
{
    /** Options whose change shows on every page. */
    public const SITE_OPTIONS = [
        'blogname', 'blogdescription', 'permalink_structure', 'category_base', 'tag_base',
        'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'sidebars_widgets',
        'site_icon', 'date_format', 'time_format', 'WPLANG', 'theme_mods_',
    ];

    public function __construct(private Purger $purger, private Settings $settings) {}

    public function register(): void
    {
        // What code asks for (cipi_cache_purge(), a button) is purged even with the events off.
        add_action('shutdown', [$this, 'flush'], 100);
        if (! $this->settings->enabled()) {
            return;
        }

        add_action('transition_post_status', [$this, 'onTransition'], 10, 3);
        add_action('pre_post_update', [$this, 'rememberLink'], 10, 1);
        add_action('post_updated', [$this, 'onUpdated'], 10, 3);
        add_action('wp_trash_post', [$this, 'onRemove'], 10, 1);
        add_action('before_delete_post', [$this, 'onRemove'], 10, 1);

        add_action('wp_insert_comment', [$this, 'onComment'], 10, 2);
        add_action('edit_comment', [$this, 'onCommentId'], 10, 1);
        add_action('transition_comment_status', [$this, 'onCommentStatus'], 10, 3);
        add_action('deleted_comment', [$this, 'onCommentId'], 10, 1);
        add_action('trashed_comment', [$this, 'onCommentId'], 10, 1);

        add_action('edited_term', [$this, 'onTerm'], 10, 3);
        add_action('pre_delete_term', [$this, 'onTermGoing'], 10, 2);

        $everywhere = [
            'wp_update_nav_menu' => 'menu_updated',
            'wp_delete_nav_menu' => 'menu_deleted',
            'switch_theme' => 'theme_switched',
            'customize_save_after' => 'customizer_saved',
            'update_option_sidebars_widgets' => 'widgets_changed',
            // Block themes: templates, template parts, global styles and navigation are on every page.
            'save_post_wp_template' => 'template_saved',
            'save_post_wp_template_part' => 'template_part_saved',
            'save_post_wp_global_styles' => 'global_styles_saved',
            'save_post_wp_navigation' => 'navigation_saved',
        ];
        foreach ($everywhere as $hook => $code) {
            add_action($hook, fn () => $this->purger->everything(Reason::of($code)));
        }
        // The files of WordPress, of a plugin or of a theme: on a multisite every site runs them.
        add_action('upgrader_process_complete', fn () => $this->purger->everything(Reason::of('upgrade'), true));
        add_action('updated_option', [$this, 'onOption'], 10, 1);
        // A plugin turned on or off can change every page: its scripts, styles, widgets, shortcodes.
        // For one site of a multisite, that site; for the network, every site.
        add_action('activated_plugin', fn (string $plugin, $network = false) => $this->purger->everything(Reason::of('plugin_activated', $plugin), (bool) $network), 10, 2);
        add_action('deactivated_plugin', fn (string $plugin, $network = false) => $this->purger->everything(Reason::of('plugin_deactivated', $plugin), (bool) $network), 10, 2);

        // WooCommerce: stock and price change without the product being saved.
        foreach (['woocommerce_product_set_stock', 'woocommerce_variation_set_stock', 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status'] as $hook) {
            add_action($hook, [$this, 'onProduct'], 10, 1);
        }

    }

    /** Before an update: where the post is now, if it is public. */
    public function rememberLink(int $postId): void
    {
        $post = get_post($postId);
        if ($post instanceof \WP_Post && $post->post_status === 'publish' && self::public($post)) {
            $link = get_permalink($post);
            if (is_string($link)) {
                update_post_meta($postId, '_cipi_cache_old_link', $link);
            }
        }
    }

    public function onTransition(string $new, string $old, \WP_Post $post): void
    {
        if (! self::public($post) || ($new !== 'publish' && $old !== 'publish')) {
            return;
        }
        $this->post($post, $new === 'publish' ? ($old === 'publish' ? 'updated' : 'published') : 'unpublished');
    }

    public function onUpdated(int $postId, \WP_Post $after, \WP_Post $before): void
    {
        if (! self::public($after) || ($after->post_status !== 'publish' && $before->post_status !== 'publish')) {
            return;
        }
        $this->post($after, 'updated');
        delete_post_meta($postId, '_cipi_cache_old_link');
    }

    public function onRemove(int $postId): void
    {
        $post = get_post($postId);
        if ($post instanceof \WP_Post && $post->post_status === 'publish' && self::public($post)) {
            $this->post($post, 'removed');
        }
    }

    public function onComment(int $id, $comment): void
    {
        if (is_object($comment) && (string) ($comment->comment_approved ?? '') === '1') {
            $this->commentPost((int) $comment->comment_post_ID);
        }
    }

    public function onCommentId(int $id): void
    {
        $comment = get_comment($id);
        if ($comment) {
            $this->commentPost((int) $comment->comment_post_ID);
        }
    }

    public function onCommentStatus(string $new, string $old, $comment): void
    {
        if (is_object($comment) && ($new === 'approved' || $old === 'approved')) {
            $this->commentPost((int) $comment->comment_post_ID);
        }
    }

    public function onTerm(int $termId, int $ttId, string $taxonomy, string $why = 'term_edited'): void
    {
        $tax = get_taxonomy($taxonomy);
        $term = get_term($termId, $taxonomy);
        if ($tax !== false && ! empty($tax->public) && $term instanceof \WP_Term) {
            $this->purger->addMany(Rules::forTerm($term), Reason::of($why, $taxonomy, $term->slug));
        }
    }

    public function onTermGoing(int $termId, string $taxonomy): void
    {
        $this->onTerm($termId, 0, $taxonomy, 'term_deleted');
    }

    public function onOption(string $option): void
    {
        foreach (self::SITE_OPTIONS as $o) {
            if ($option === $o || (str_ends_with($o, '_') && str_starts_with($option, $o)) || str_starts_with($option, 'widget_')) {
                $this->purger->everything(Reason::of('option', $option));

                return;
            }
        }
    }

    /** @param  mixed  $product  a WC_Product, or its id */
    public function onProduct($product): void
    {
        $id = is_object($product) && method_exists($product, 'get_id') ? (int) $product->get_id() : (int) $product;
        if (is_object($product) && method_exists($product, 'get_parent_id') && (int) $product->get_parent_id() > 0) {
            $id = (int) $product->get_parent_id();
        }
        $post = $id > 0 ? get_post($id) : null;
        if ($post instanceof \WP_Post && $post->post_status === 'publish') {
            $this->post($post, 'stock');
        }
    }

    public function flush(): void
    {
        if (! $this->purger->pending()) {
            return;
        }
        if ($this->settings->enabled() && $this->settings->mode() === Settings::MODE_ALL) {
            $this->purger->everything(Reason::of('mode_all'));
        }
        $this->purger->addMany($this->settings->alwaysPurge());
        $this->settings->record($this->purger->flush());
    }

    private function post(\WP_Post $post, string $why): void
    {
        $this->purger->addMany(Rules::forPost($post), Reason::of("post_{$why}", $post->post_type, $post->post_name));
    }

    private function commentPost(int $postId): void
    {
        $post = get_post($postId);
        if ($post instanceof \WP_Post && $post->post_status === 'publish' && self::public($post)) {
            $link = get_permalink($post);
            if (is_string($link)) {
                $this->purger->add(Rules::prefix($link), Reason::of('comment', $post->post_name));
                $this->purger->add(Rules::path(home_url('/comments/feed/')) . '*');
            }
        }
    }

    /** A post a visitor can see: not a revision, an autosave, a menu item or a private type. */
    public static function public(\WP_Post $post): bool
    {
        if (wp_is_post_revision($post) || wp_is_post_autosave($post)) {
            return false;
        }
        if (in_array($post->post_type, ['nav_menu_item', 'revision', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block', 'wp_global_styles', 'wp_navigation', 'wp_template', 'wp_template_part'], true)) {
            // Templates and global styles are on every page: register() sends their saves to everything().
            return false;
        }
        $type = get_post_type_object($post->post_type);

        return $type !== null && ! empty($type->public);
    }
}

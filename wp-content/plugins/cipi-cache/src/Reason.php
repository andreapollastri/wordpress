<?php
/**
 * Why a purge happened, as the log keeps it: a code and what it is about
 * (`['post_updated', 'post', 'hello-world']`), put into words only when it
 * is shown, in English, not when saved.
 *
 * A reason may also be a plain string: a command (`wp cipi-cache purge --all`),
 * a function (`cipi_cache_purge()`), or a log written before reasons had codes.
 * It is shown as it is.
 */

namespace Cipi\Cache;

// Asked for by its address: nothing. Not exit: Composer's autoloader can load
// this file before WordPress (Bedrock), and exit would end that process.
if (! defined('ABSPATH')) {
    return;
}

final class Reason
{
    /**
     * @param  string  ...$about  what the reason is about: a post type and a slug, an option…
     * @return list<string>
     */
    public static function of(string $code, string ...$about): array
    {
        return [$code, ...$about];
    }

    /** @param  mixed  $reason  a reason from the log */
    public static function label($reason): string
    {
        if (is_string($reason)) {
            return $reason;
        }
        if (! is_array($reason) || ! isset($reason[0]) || ! is_string($reason[0])) {
            return '';
        }
        $code = $reason[0];
        $about = array_map('strval', array_slice(array_values($reason), 1));
        if (str_starts_with($code, 'post_') && isset($about[0])) {
            $about[0] = self::postType($about[0]);
        }
        if (str_starts_with($code, 'term_') && isset($about[0])) {
            $about[0] = self::taxonomy($about[0]);
        }
        if ($code === 'option' && isset($about[0])) {
            $about[0] = self::option($about[0]);
        }
        $words = self::words($code);
        if ($words === null) {
            return trim($code . ' ' . implode(' ', $about));
        }
        try {
            return vsprintf($words, $about);
        } catch (\ValueError) {
            return trim($code . ' ' . implode(' ', $about));
        }
    }

    /** @param  iterable<mixed>  $reasons */
    public static function labels(iterable $reasons): string
    {
        $labels = [];
        foreach ($reasons as $reason) {
            $labels[] = self::label($reason);
        }

        return implode('; ', array_filter($labels));
    }

    private static function words(string $code): ?string
    {
        return match ($code) {
            'post_published' => 'Published: %1$s “%2$s”',
            'post_updated' => 'Updated: %1$s “%2$s”',
            'post_unpublished' => 'Unpublished: %1$s “%2$s”',
            'post_removed' => 'Trashed or deleted: %1$s “%2$s”',
            'post_stock' => 'Stock changed: %1$s “%2$s”',
            'comment' => 'Comment on “%s”',
            'term_edited' => 'Edited: %1$s “%2$s”',
            'term_deleted' => 'Deleted: %1$s “%2$s”',
            'menu_updated' => 'A menu was saved',
            'menu_deleted' => 'A menu was deleted',
            'theme_switched' => 'The theme was switched',
            'customizer_saved' => 'The Customizer was saved',
            'widgets_changed' => 'The widgets were changed',
            'template_saved' => 'A template was saved',
            'template_part_saved' => 'A template part was saved',
            'global_styles_saved' => 'The global styles were saved',
            'navigation_saved' => 'A navigation menu was saved',
            'upgrade' => 'WordPress, a plugin or a theme was updated',
            'plugin_activated' => 'Plugin activated: %s',
            'plugin_deactivated' => 'Plugin deactivated: %s',
            'option' => 'Setting changed: %s',
            'mode_all' => 'Every page on any change, as set in the settings',
            'by_hand' => 'Purged by hand',
            'by_hand_post' => 'Purged by hand: “%s”',
            'connection_check' => 'Connection check',
            default => null,
        };
    }

    /**
     * A setting that is on every page, by its name in Settings or Appearance: "Site title", not
     * "blogname". An option this does not know keeps the name WordPress stores it under.
     */
    private static function option(string $option): string
    {
        if (str_starts_with($option, 'theme_mods_')) {
            return 'Theme customizations “' . substr($option, strlen('theme_mods_')) . '”';
        }
        if (str_starts_with($option, 'widget_')) {
            return 'Widgets “' . substr($option, strlen('widget_')) . '”';
        }

        return match ($option) {
            'blogname' => 'Site title',
            'blogdescription' => 'Tagline',
            'permalink_structure' => 'Permalink structure',
            'category_base' => 'Category base',
            'tag_base' => 'Tag base',
            'show_on_front' => 'What the home page shows',
            'page_on_front' => 'Home page',
            'page_for_posts' => 'Posts page',
            'posts_per_page' => 'Posts per page',
            'sidebars_widgets' => 'Widgets',
            'site_icon' => 'Site icon',
            'date_format' => 'Date format',
            'time_format' => 'Time format',
            'WPLANG' => 'Site language',
            default => $option,
        };
    }

    /** English names for built-in types; the type name for custom or missing types. */
    private static function postType(string $type): string
    {
        return match ($type) {
            'post' => 'Post',
            'page' => 'Page',
            'product' => 'Product',
            default => $type,
        };
    }

    /** English names for built-in taxonomies; the taxonomy name for custom or missing ones. */
    private static function taxonomy(string $taxonomy): string
    {
        return match ($taxonomy) {
            'category' => 'Category',
            'post_tag' => 'Tag',
            'product_cat' => 'Product category',
            default => $taxonomy,
        };
    }
}

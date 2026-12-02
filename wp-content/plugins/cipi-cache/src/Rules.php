<?php
/**
 * Which pages a change touches.
 *
 * A post is on more pages than its own: the home page and the blog page list
 * it, so do its categories, tags and other terms, its author's page, the
 * archives of its year, month and day, the archive of its post type, the
 * feeds and the sitemaps. Every one of them is purged as a prefix, so its
 * pagination (/page/2/), its feed (/feed/) and its AMP version go with it.
 *
 * The lists are filterable: `cipi_cache_post_pages` (for a post),
 * `cipi_cache_term_pages` (for a term), `cipi_cache_pages` (everything, last).
 */

namespace Cipi\Cache;

// Asked for by its address: nothing. Not exit: Composer's autoloader can load
// this file before WordPress (Bedrock), and exit would end that process.
if (! defined('ABSPATH')) {
    return;
}

final class Rules
{
    /** @return list<string> the pages a post is on — its own first */
    public static function forPost(\WP_Post $post): array
    {
        $pages = [];
        $link = get_permalink($post);
        if (is_string($link) && $link !== '') {
            // The post, its comment pages, its feed, its AMP page.
            $pages[] = self::prefix($link);
        }
        // Where it was before a change of slug or status (set by Hooks).
        $old = get_post_meta($post->ID, '_cipi_cache_old_link', true);
        if (is_string($old) && $old !== '' && $old !== $link) {
            $pages[] = self::prefix($old);
        }

        $pages = array_merge($pages, self::listings());

        $type = get_post_type_object($post->post_type);
        if ($type !== null && ! empty($type->has_archive)) {
            $archive = get_post_type_archive_link($post->post_type);
            if (is_string($archive) && $archive !== '') {
                $pages[] = self::prefix($archive);
            }
        }

        foreach (get_object_taxonomies($post->post_type) as $taxonomy) {
            $tax = get_taxonomy($taxonomy);
            if ($tax === false || empty($tax->public)) {
                continue;
            }
            $terms = get_the_terms($post, $taxonomy);
            if (! is_array($terms)) {
                continue;
            }
            foreach ($terms as $term) {
                foreach (self::termAndParents($term) as $t) {
                    $l = get_term_link($t);
                    if (is_string($l)) {
                        $pages[] = self::prefix($l);
                    }
                }
            }
        }

        if (post_type_supports($post->post_type, 'author')) {
            $author = get_author_posts_url((int) $post->post_author);
            if (is_string($author) && $author !== '') {
                $pages[] = self::prefix($author);
            }
        }

        if ($post->post_type === 'post') {
            $time = strtotime((string) $post->post_date);
            if ($time !== false) {
                [$y, $m, $d] = [(int) gmdate('Y', $time), (int) gmdate('m', $time), (int) gmdate('d', $time)];
                foreach ([get_year_link($y), get_month_link($y, $m), get_day_link($y, $m, $d)] as $l) {
                    if (is_string($l) && $l !== '') {
                        $pages[] = self::prefix($l);
                    }
                }
            }
        }

        // A page's parents list it in their menus and children blocks: their own
        // page, exact — as a prefix a parent would take every sibling with it.
        if (is_post_type_hierarchical($post->post_type)) {
            foreach (get_post_ancestors($post) as $ancestor) {
                $l = get_permalink($ancestor);
                if (is_string($l)) {
                    $pages[] = self::path($l);
                }
            }
        }

        if ($post->post_type === 'product' && function_exists('wc_get_page_id')) {
            $shop = wc_get_page_id('shop');
            if ($shop > 0) {
                $l = get_permalink($shop);
                if (is_string($l)) {
                    $pages[] = self::prefix($l);
                }
            }
        }

        $pages = apply_filters('cipi_cache_post_pages', $pages, $post);

        return self::unique($pages);
    }

    /** @return list<string> a term's own pages, its parents', and the listings */
    public static function forTerm(\WP_Term $term): array
    {
        $pages = [];
        foreach (self::termAndParents($term) as $t) {
            $l = get_term_link($t);
            if (is_string($l)) {
                $pages[] = self::prefix($l);
            }
        }
        $pages = array_merge($pages, self::listings());
        $pages = apply_filters('cipi_cache_term_pages', $pages, $term);

        return self::unique($pages);
    }

    /**
     * The pages that list the latest content: the home page and its
     * pagination, the blog page when the front page is static, the feeds,
     * the sitemaps.
     *
     * @return list<string>
     */
    public static function listings(): array
    {
        $home = home_url('/');
        $pages = [self::path($home), self::path(home_url('/page/')) . '*'];
        $blog = (int) get_option('page_for_posts');
        if (get_option('show_on_front') === 'page' && $blog > 0) {
            $l = get_permalink($blog);
            if (is_string($l)) {
                $pages[] = self::prefix($l);
            }
        }
        $pages[] = self::path(home_url('/feed/')) . '*';
        $pages[] = self::path(home_url('/comments/feed/')) . '*';
        // WordPress's own sitemaps, and Yoast's, Rank Math's, SEOPress's.
        $pages[] = self::path(home_url('/wp-sitemap')) . '*';
        $pages[] = self::path(home_url('/sitemap')) . '*';

        return $pages;
    }

    /** @return list<\WP_Term> */
    private static function termAndParents(\WP_Term $term): array
    {
        $out = [$term];
        foreach (get_ancestors($term->term_id, $term->taxonomy, 'taxonomy') as $id) {
            $t = get_term((int) $id, $term->taxonomy);
            if ($t instanceof \WP_Term) {
                $out[] = $t;
            }
        }

        return $out;
    }

    /** The page and everything under it. */
    public static function prefix(string $url): string
    {
        $path = rtrim(self::path($url), '*');
        // The home page as a prefix would be every page of the site.
        if ($path === '' || $path === '/' || preg_match('#^https?://[^/]+/$#', $path)) {
            return $path;
        }

        return $path . '*';
    }

    /**
     * What the helper is given for a URL of this site: its path — every
     * domain of the app — on a single site; the URL itself on a multisite,
     * where another site is another domain of the same app.
     */
    public static function path(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return '';
        }
        $path = $parts['path'] ?? '/';
        if ($path === '') {
            $path = '/';
        }
        if (function_exists('is_multisite') && is_multisite() && isset($parts['host'])) {
            return ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $path;
        }

        return $path;
    }

    /**
     * @param  array<mixed>  $pages
     * @return list<string>
     */
    public static function unique(array $pages): array
    {
        $out = [];
        foreach ($pages as $page) {
            if (is_string($page) && $page !== '' && $page !== '*' && ! in_array($page, $out, true)) {
                $out[] = $page;
            }
        }
        // A prefix covers its pages: /news/* makes /news/ and /news/page/2/ unneeded.
        $prefixes = array_map(fn ($p) => rtrim($p, '*'), array_filter($out, fn ($p) => str_ends_with($p, '*')));
        $out = array_values(array_filter($out, function ($p) use ($prefixes) {
            foreach ($prefixes as $pre) {
                $self = str_ends_with($p, '*') && rtrim($p, '*') === $pre;
                if (! $self && str_starts_with(rtrim($p, '*'), $pre)) {
                    return false;
                }
            }

            return true;
        }));

        return $out;
    }
}

<?php
/**
 * Cipi Blog — child theme of Twenty Twenty-Five.
 */

defined('ABSPATH') || exit;

add_action('wp_enqueue_scripts', static function (): void {
    wp_enqueue_style('cipi-blog', get_stylesheet_uri(), [], wp_get_theme()->get('Version'));
});

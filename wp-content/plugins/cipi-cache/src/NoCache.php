<?php
/**
 * DONOTCACHEPAGE: the constant WooCommerce and many other plugins define to
 * say "do not cache this page". Page cache plugins read it in PHP; nginx
 * cannot, so on Cipi it meant nothing and the page was cached all the same.
 *
 * Cipi never keeps a response that says Cache-Control: no-store. So the page
 * is held in a buffer from template_redirect, and if the constant is defined
 * by the time it is sent — a shortcode or a template may define it while the
 * page is being made — the no-cache headers go out with it.
 */

namespace Cipi\Cache;

// Asked for by its address: nothing. Not exit: Composer's autoloader can load
// this file before WordPress (Bedrock), and exit would end that process.
if (! defined('ABSPATH')) {
    return;
}

final class NoCache
{
    /** @var callable(): void */
    private $send;

    /** @param  (callable(): void)|null  $send  sends the headers; tests record it instead */
    public function __construct(?callable $send = null)
    {
        $this->send = $send ?? static function (): void {
            if (headers_sent()) {
                return;   // something flushed the page early: too late for headers
            }
            // nginx would take X-Accel-Expires before Cache-Control.
            header_remove('X-Accel-Expires');
            nocache_headers();
            // Seen with curl -I: why this page is never a HIT.
            header('X-Cipi-Cache: not cached (DONOTCACHEPAGE)');
        };
    }

    public function register(): void
    {
        add_action('template_redirect', [$this, 'watch'], 0);
    }

    /** From template_redirect: the front end only, after the theme's functions.php. */
    public function watch(): void
    {
        /**
         * Return false to cache a page even when a plugin defines DONOTCACHEPAGE.
         */
        if (apply_filters('cipi_cache_donotcachepage', true)) {
            ob_start([$this, 'check']);
        }
    }

    /** The page's output, as it is sent: unchanged, with the headers if asked. */
    public function check(string $buffer): string
    {
        if (self::asked()) {
            ($this->send)();
        }

        return $buffer;
    }

    public static function asked(): bool
    {
        return defined('DONOTCACHEPAGE') && (bool) constant('DONOTCACHEPAGE');
    }
}

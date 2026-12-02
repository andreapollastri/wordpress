=== Cipi Cache ===
Contributors: cipi
Tags: cache, nginx, purge, page cache, cipi
Requires at least: 6.6
Tested up to: 6.8
Requires PHP: 8.1
Stable tag: 1.1.1
License: MIT
License URI: https://opensource.org/licenses/MIT

Purges the pages of Cipi's nginx page cache that a change touches — the post, its archives, the home page, the feeds — and leaves the rest warm.

== Description ==

On a Cipi server (https://cipi.sh), `cipi cache <app> on` has nginx keep the pages WordPress makes and answer visitors without running PHP. This plugin purges, when something changes, the pages that change touches:

* a post: its page, its categories, tags and terms, its author, its year, its type's archive, the home page, the blog page, the feeds, the sitemaps — and its old address after a change of slug;
* a comment: its post and the comments feed;
* a term: itself, its parents and the listings;
* WooCommerce stock: the product, its categories, the shop;
* a menu, widgets, the theme, block templates, the site's settings, an update, a plugin activated or deactivated: every page.

A page that defines `DONOTCACHEPAGE` (WooCommerce and many plugins do) is sent with no-cache headers, so nginx does not keep it, and says so in a header (`X-Cipi-Cache: not cached (DONOTCACHEPAGE)`).

On a multisite, what is on every page of one site (a menu, its theme, Purge every page) purges every page of that site, not of the network.

Everything a request changes is sent to Cipi once, at its end. Cipi Cache has its own menu: the connection, how Cipi caches the site (on or off, how long a page is kept, the size, on disk or in memory, the paths never cached — each with the `cipi cache` command that changes it on the server) and the settings, and the log of the last purges; the toolbar leads there from every page, with Purge this page and Purge every page; WP-CLI has `wp cipi-cache purge` and `wp cipi-cache status`.

The plugin is in English.

== Installation ==

1. On the server, turn the page cache on: `sudo cipi cache <app> on` (or from the Cipi panel).
2. Install and activate the plugin: `wp plugin install https://github.com/cipi-sh/cache-wp/releases/latest/download/cipi-cache.zip --activate`, or upload the zip under Plugins → Add New.
3. Cipi Cache → Check the connection.

== Changelog ==

= 1.1.1 =
* The first save of the settings, on a site that had never saved them, kept "Also purge, every time" empty, with a PHP warning ("Array to string conversion"). The pages are now kept. Saving again was the way around it.

= 1.1.0 =
* Tools → Cipi Cache shows how Cipi caches the site: on or off, how long a page is kept, the size, on disk or in memory, the pages it holds, the paths never cached — each with the `cipi cache` command that changes it on the server. `wp cipi-cache status` says it in one line. Needs a current Cipi (`sudo cipi self-update`).
* A plugin activated or deactivated purges every page, as an update of one already did. The log says which plugin; several at once are one call to Cipi.
* A page that defines `DONOTCACHEPAGE` is not cached: it is sent with no-cache headers, and a header says why (`X-Cipi-Cache`). Filter `cipi_cache_donotcachepage` to turn it off.
* Multisite: a menu, a theme, widgets, Purge every page purge every page of that site, no longer of every site of the network. `wp cipi-cache purge --network` for all of them.
* Site Health detects the page cache on WordPress before 7.0.
* The log says why in words ("Updated: Post “hello-world”", "Plugin activated: …"), each reason once; a deleted term says Deleted, not edited.
* Notices and the log count pages as English does: "1 page purged", "3 pages purged".

= 1.0.0 =
* First release.

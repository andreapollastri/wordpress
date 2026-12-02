# Cipi Cache for WordPress

Purges the pages of [Cipi](https://cipi.sh)'s nginx page cache that a change in WordPress touches — the post, its categories and tags, its author, its archives, the home page, the feeds, the sitemaps — and leaves the rest of the cache warm.

On a Cipi server, `cipi cache <app> on` has nginx keep the pages WordPress makes and answer the next visitors without running PHP ([Page cache](https://cipi.sh/docs/page-cache)). A page then stays the old one until it expires. This plugin makes an edit show up at once, without emptying every page of the site.

## Install

The app has to be a Cipi app with the page cache on:

```bash
sudo cipi cache blog on            # on the server — or the app's Page cache tab in the Cipi panel
```

Then, as the app's user (`ssh blog@your-server`), with WP-CLI:

```bash
cd ~/htdocs
wp plugin install https://github.com/cipi-sh/cache-wp/releases/latest/download/cipi-cache.zip --activate
wp cipi-cache status               # Cipi: … file(s) purged — the connection works
```

Or without WP-CLI: download [`cipi-cache.zip`](https://github.com/cipi-sh/cache-wp/releases/latest/download/cipi-cache.zip), then **Plugins → Add New → Upload Plugin**, and activate it. With Composer (Bedrock): `composer require cipi-sh/cache-wp`.

**Cipi Cache → Check the connection** (its own menu in wp-admin, or the toolbar) says whether the site reaches Cipi. That is all: there is nothing to configure.

## What is purged, and when

| Change | Purged |
| --- | --- |
| A post published, updated or unpublished | The post (with its comment pages, its feed, its AMP page), its categories, tags and other public terms with their parents, its author, its year, the archive of its type, the home page and its pagination, the blog page, the feeds, the sitemaps |
| Its slug or its parent changed | The old address too |
| A post trashed or deleted | The same, from before it went |
| A comment approved, edited, removed | The post and the comments feed |
| A category, tag or other term edited or deleted | The term, its parents, the listings |
| WooCommerce: stock or stock status of a product or a variation | The product, its categories, the shop |
| A menu, widgets, the theme, the Customizer, block templates or global styles, the site's title, tagline, permalinks or reading settings, an update of WordPress, a plugin or a theme, a plugin activated or deactivated | Every page — they are on every page |
| A draft, a revision, an autosave, a type that is not public | Nothing |

Every change of a request is gathered and sent to Cipi **once, at its end**: saving a post with ten categories is one call.

A page is purged on **every domain and alias of the app**, over http and https, with its `?utm_…` variants. A page with a `*` is every page under it: `/category/news/*` takes `/category/news/page/2/` and its feed along.

## How it purges

Cipi keeps the cached pages as files that belong to nginx; the app's user cannot delete them. It may ask root for exactly one thing about them, without a password, and only for its own app:

```bash
sudo /usr/local/bin/cipi-cache-clear blog                                   # every page
sudo /usr/local/bin/cipi-cache-clear blog /hello-world/ '/category/news/*'  # those pages
```

That is what the plugin runs, with `proc_open` (no shell) or, where that is disabled, `exec` with each argument quoted. Cipi checks every page before it deletes anything: a path, a `*` at its end, or a URL on one of the app's own domains.

The app is the Linux user PHP runs as — on Cipi, the app's name. Define `CIPI_CACHE_APP` in `wp-config.php` if it is another.

## How the cache is set up

**Cipi Cache → Settings → The page cache** shows how Cipi caches the site: on or off, how long a page is kept, the size, on disk or in memory, the pages it holds now, whether a deploy empties it, the paths never cached — each with the `cipi cache` command that changes it.

None of it is set in WordPress. It is the server's, and the plugin only reads it, with the command it purges with:

```bash
sudo /usr/local/bin/cipi-cache-clear blog --status     # one line of JSON; nothing is deleted
```

What needs a look is in bold: the cache off, memory asked for and not mounted, the app suspended. A Cipi from before `--status` says on or off and nothing more: the plugin shows that, and `sudo cipi self-update`.

## Pages that ask not to be cached

WooCommerce and many plugins define `DONOTCACHEPAGE` on a page that must not be cached: a form with a one-time token, a page made for one visitor. Page cache plugins read it in PHP; nginx cannot. So the plugin holds the page from `template_redirect` and, if the constant is defined by the time it is sent — even by a shortcode or the footer — sends WordPress's no-cache headers with it (`Cache-Control: no-store, private…`). Cipi never keeps such a response: the page is made by PHP for every visitor. To turn it off: `add_filter('cipi_cache_donotcachepage', '__return_false');`

Such a page says so, in a header of its own: `curl -sI https://example.com/page/ | grep -i x-cipi-cache` → `X-Cipi-Cache: not cached (DONOTCACHEPAGE)`. When every page of a site says it, a plugin defines the constant everywhere, and the cache is off without anything having turned it off: that header is where it shows.

The constant is one way to keep a page out. What nginx cannot know is that a page differs from visitor to visitor without a cookie it has heard of — a price by country, a language by browser, an A/B test, a cookie of your own: such a page, cached, is one visitor's version given to the others. Define `DONOTCACHEPAGE` on it, send `Cache-Control: private` (`nocache_headers()`), or keep its path out on the server: `sudo cipi cache blog exclude add '/pricing*'`. The same for a landing page that reads `utm_…` or `gclid` in PHP: a link with tracking parameters shares one cached copy, made for the first click.

## Settings

**Cipi Cache → Settings**, in its own menu of wp-admin:

- **Purge on changes** — off, and only what you purge by hand (or code asks for) is purged.
- **What to purge** — the pages a change touches (default), or every page on any change: simpler, and fine for a small site.
- **Also purge, every time** — pages that show content from elsewhere: a landing page with the latest posts (`/`, `/events/*`).

**Cipi Cache → Log** shows the last purges: when, why, what, and what Cipi answered.

The toolbar has **Cipi Cache**, on every page of the admin and of the site, with **Settings**, **Log**, **Purge this page** and **Purge every page**; the lists of posts and pages have **Purge from cache**.

The page is React with WordPress's own components (`@wordpress/components`). It saves the settings through `/wp/v2/settings`, and purges and checks through `/wp-json/cipi-cache/v1/`, for who may manage options only.

## WP-CLI

```bash
wp cipi-cache purge /hello-world/ '/category/news/*'
wp cipi-cache purge --post=123          # the pages that post is on
wp cipi-cache purge --all               # every page of the site
wp cipi-cache purge --network           # a multisite: every page of every site
wp cipi-cache status                    # the app, whether Cipi answers, how the cache is set up, the last purges
```

```
$ wp cipi-cache status
App:      blog
Enabled:  yes
Mode:     the pages a change touches
Cipi:     Page cache of 'blog': 0 file(s) purged for 1 page(s)
Cache:    on — a page is kept 10 minutes, up to 256 MB on disk; now 412 pages, 8.8 MB
Excluded: /cart* /feed
```

## From a theme or a plugin

```php
cipi_cache_purge(['/landing/', '/events/*']);   // purged with the rest, at the end of the request
cipi_cache_purge(true);                          // every page (of this site, on a multisite)

// More pages for a post: a custom listing that shows it
add_filter('cipi_cache_post_pages', function (array $pages, WP_Post $post) {
    if ($post->post_type === 'event') {
        $pages[] = '/calendar/*';
    }
    return $pages;
}, 10, 2);
```

Filters: `cipi_cache_post_pages` (`$pages, $post`), `cipi_cache_term_pages` (`$pages, $term`), `cipi_cache_app` (the app's name), `cipi_cache_donotcachepage` (`false`: cache a page even when it defines `DONOTCACHEPAGE`).

## Multisite

The sites of a network are one Cipi app, with one cache. Each site's pages are sent as whole URLs (`https://shop.example.com/x/`), so a change on one site leaves the cache of the others — and so does what is on every page of one site: a menu, its theme, its widgets, *Purge every page*, `cipi_cache_purge(true)` purge **every page of that site** (`https://shop.example.com/*`), not of the network. A site's administrator cannot empty the cache of the others.

Every site is purged by what changes them all: an update of WordPress, of a plugin or of a theme, a plugin activated or deactivated for the network, `wp cipi-cache purge --network`.

Every site's domain has to be a domain or an alias of the same Cipi app. In a network in sub-folders the main site's pages are a prefix of the others' (`https://example.com/*`): its *every page* takes theirs along.

## Troubleshooting

| It says | Meaning |
| --- | --- |
| `sudo: a password is required` | The app was created before purging by page existed: `sudo cipi self-update` on the server adds the rule |
| `The page cache of 'blog' is off` | Turn it on: `sudo cipi cache blog on`, or from the panel |
| `Not a page of 'blog'` | A URL on a domain that is not the app's: add it as an alias (`cipi alias add`) |
| `proc_open and exec are disabled` | This PHP may not run commands; the plugin cannot reach Cipi. Not the case on a Cipi app |
| `Cipi on this server is too old to tell the site` | The page cache's settings are read from a current Cipi: `sudo cipi self-update` on the server. Purging works all the same |
| A page is never a `HIT` | `curl -sI <url>` — `X-Cipi-Cache: not cached (DONOTCACHEPAGE)`: a plugin asks for it ([above](#pages-that-ask-not-to-be-cached)). Otherwise the page sets a cookie, has a query string, or is one of the paths kept out (**Cipi Cache → Settings → Never cached**) |
| Site Health: *Page cache is not detected* | WordPress reads `X-Cache-Status`, the header Cipi answers with, from 7.0; the plugin adds it before. The test asks for the home page: with the cache on, a `MISS` there (just purged) turns into `HIT` at the next visit |

## Requirements

WordPress 6.6+, PHP 8.1+, on a Cipi server whose apps can purge by page — a current Cipi (`sudo cipi self-update`).

The plugin is in English, as the rest of Cipi, whatever the language of the site.

## The page in wp-admin

Its source is in `js/`: React components with JSX, built with [`@wordpress/scripts`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-scripts/), as WordPress's guides do it. The `@wordpress/*` packages are not bundled: they are the scripts WordPress already has, listed by the build in `assets/page.asset.php`.

```bash
npm ci
npm start                          # builds again on every change
npm run build                      # js/ → assets/
npm run lint:js && npm run lint:css
```

`assets/` is committed, built: a Composer install, and the release zip, take it as it is. CI checks that it is what `js/` builds to.

## Tests

```bash
composer dump-autoload    # once, and after adding a class: the classes in src/ are loaded by it
php tests/run.php
```

WordPress is stood in for, and every command the plugin would run is recorded instead.

A class goes in `src/`, one per file, named as the file (`Cipi\Cache\NoCache` → `src/NoCache.php`): nothing else lists it. The plugin has no dependencies; Composer only writes the autoloader, kept out of git (`vendor/`) and put in the zip.

## Releasing

Set the version in `cipi-cache.php` (the header and `CIPI_CACHE_VERSION`), `readme.txt` (`Stable tag`) and `CHANGELOG.md`, then push a tag with that version — `1.2.3`, or `v1.2.3`. The `release` workflow builds `cipi-cache.zip` (`scripts/build-zip.sh`: the plugin in a `cipi-cache/` folder with its autoloader and its page as `assets/` holds it, every file linted) and attaches it to the release of that tag, which it creates when there is none. For a tag already pushed: **Actions → release → Run workflow**, with the tag.

## License

MIT

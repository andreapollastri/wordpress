# Cipi WordPress demo

A sample blog to test WordPress apps on [Cipi](https://cipi.sh) — `cipi app create --wordpress`: a Git repository deployed in releases, with zero downtime.

- **WordPress 7.1.5**, committed whole (the classic layout: the app's docroot is the repository's root).
- **Cipi Blog** — a child theme of Twenty Twenty-Five, in `wp-content/themes/cipi-blog`.
- **Cipi Cache** — the plugin for Cipi's page cache, committed in `wp-content/plugins/cipi-cache` (inactive).
- **Cipi Demo** — a must-use plugin (`wp-content/mu-plugins`) that writes the sample content and checks the deploy at every request.
- An optional, dependency-free **asset build** (`npm run build`).

There is no `wp-config.php`: Cipi links its own from `shared/` into every release, and it reads `shared/.env`.

## Deploy it

```bash
unzip cipi-wordpress-demo.zip && cd cipi-wordpress-demo
git init -b main && git add -A && git commit -m "Cipi WordPress demo"
git remote add origin git@github.com:<you>/cipi-wordpress-demo.git
git push -u origin main
```

On the server:

```bash
sudo cipi app create --wordpress --user=blog --domain=blog.example.com \
  --repository=git@github.com:<you>/cipi-wordpress-demo.git --branch=main \
  --node-build="npm run build"          # optional: the asset build
```

Add the deploy key Cipi prints to the repository (read-only is enough), then:

```bash
sudo cipi deploy blog
```

Open the site: WordPress asks for its title and the admin account (`/wp-admin/install.php`). On the first request after the install, the demo writes the sample blog — six posts with images, two categories, a comment, the *About* and *Deploy status* pages — switches to the Cipi Blog theme and turns on pretty permalinks.

## What to look at

**The badge** at the bottom right of every page: the release that rendered it, the commit, PHP, the time.

**`/deploy-status/`** (also `/wp-json/cipi-demo/v1/status`, and `wp cipi-demo status` with WP-CLI):

| Check | Expected on Cipi |
| --- | --- |
| Release | `releases/<n>` — the number goes up at every deploy |
| Commit | the commit Deployer wrote to `REVISION` |
| wp-config.php | linked from `shared/` |
| Database | MariaDB/MySQL answers |
| Uploads | `shared/`, writable |
| Sample images | 3 of 3 on disk — uploaded by the first release, still there after the next ones |
| DISALLOW_FILE_MODS | `true` |
| Cron | last run less than a minute or two ago (`DISABLE_WP_CRON`, the app's crontab runs `wp-cron.php`) |
| Asset build | built at deploy time, when the app has `--node-build` |

Paths and the database name are shown only to a logged-in administrator.

## Things to try

1. **A new release**: change some code (the theme's `style.css`, say — the posts are in the database, not in Git), commit, push, `sudo cipi deploy blog`. The badge shows the next release; images and posts are still there.
2. **Rollback**: `sudo cipi deploy blog --rollback` — the badge goes back one release.
3. **A failed deploy**: delete `wp-settings.php`, commit, push, deploy. Cipi refuses the release (*wp-settings.php not found*) and the site stays on the one it had.
4. **The webhook**: point the repository's push webhook at what `cipi app show blog` says; a push deploys on its own.
5. **The page cache**: `sudo cipi cache blog on`, then activate *Cipi Cache* in wp-admin. With the cache on, *Rendered at* stops changing on reload; edit a post and its page is purged.
6. **The object cache**: `sudo cipi cache blog object on`.
7. **WP-CLI**: `sudo cipi package install wp-cli`, then as the app's user `wp cipi-demo status` from any folder.
8. **The environment**: `sudo cipi app env blog` — set `WP_ENVIRONMENT_TYPE=staging` and reload the status page.

## Files

```
wp-content/
  mu-plugins/cipi-demo.php          the demo (loaded by WordPress on its own)
  mu-plugins/cipi-demo/             its classes and the three sample images
  themes/cipi-blog/                 the child theme
  plugins/cipi-cache/               Cipi Cache 1.1.1 (release layout: src/ + vendor/autoload.php)
scripts/build.mjs                   the asset build: writes themes/cipi-blog/assets/build-info.json
package.json, package-lock.json     no dependencies: `npm run build` (or `npm ci && npm run build`)
```

To get a plain WordPress back, delete `wp-content/mu-plugins/cipi-demo.php` and `wp-content/mu-plugins/cipi-demo/`.

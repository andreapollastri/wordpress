<?php
/**
 * Collects the pages to purge during a request and asks Cipi to purge them
 * once, at the end of it.
 *
 * Cipi keeps the pages of an app in nginx's cache, as files that belong to
 * nginx. The app's own user may ask root for one thing about them, without a
 * password: `sudo /usr/local/bin/cipi-cache-clear <app> [<page>…]`. That is
 * what this class runs — with every page of the request in one call. The
 * same command with `--status` says how the cache is set up, and only reads.
 *
 * A page is a path (`/hello-world/`: every domain of the app, http and https,
 * with its `?utm_…` variants), a prefix (`/category/news/*`), or a full URL
 * (`https://shop.example.com/x/`: that host only — the multisite case).
 */

namespace Cipi\Cache;

// Asked for by its address: nothing. Not exit: Composer's autoloader can load
// this file before WordPress (Bedrock), and exit would end that process.
if (! defined('ABSPATH')) {
    return;
}

final class Purger
{
    public const HELPER = '/usr/local/bin/cipi-cache-clear';

    /** What the helper takes at once. */
    public const MAX_PER_CALL = 500;

    /** Past this, one clear of everything is cheaper and as correct. */
    public const CLEAR_ABOVE = 1500;

    /** @var array<string, true> */
    private array $pages = [];

    private bool $everything = false;

    /** @var array<string, true> on a multisite: the sites whose every page goes, each as one prefix */
    private array $sites = [];

    /** @var list<string|list<string>> why, for the log: a string, or a code and what it is about (see Reason) */
    private array $reasons = [];

    /** @var callable(list<string>): array{0: int, 1: string} runs the command: [exit code, output] */
    private $runner;

    /** @var (callable(): ?string)|null on a multisite: every page of the site a change is on, as one prefix */
    private $site;

    /**
     * @param  string  $app  the app's name on the server (its Linux user)
     * @param  callable|null  $runner  for tests; the default runs the command with proc_open or exec
     * @param  callable|null  $site  on a multisite: gives `https://shop.example.com/*`, every page of the
     *                               site WordPress is on when it is called (the sites share one Cipi app,
     *                               and one cache); null on a single site
     */
    public function __construct(private string $app, ?callable $runner = null, ?callable $site = null)
    {
        $this->runner = $runner ?? [self::class, 'run'];
        $this->site = $site;
    }

    public function app(): string
    {
        return $this->app;
    }

    /**
     * One page, a prefix, or a URL; anything else is dropped.
     *
     * @param  string|list<string>  $reason  a string, or Reason::of(…)
     */
    public function add(string $page, string|array $reason = ''): void
    {
        $page = self::normalize($page);
        if ($page === null) {
            return;
        }
        $this->pages[$page] = true;
        $this->remember($reason);
    }

    /**
     * @param  iterable<string>  $pages
     * @param  string|list<string>  $reason  a string, or Reason::of(…)
     */
    public function addMany(iterable $pages, string|array $reason = ''): void
    {
        foreach ($pages as $page) {
            $this->add((string) $page, $reason);
        }
    }

    /**
     * Every page: a menu, a widget, the theme — what is on every page. Of the
     * app; on a multisite, of the site the change is on, unless $network.
     *
     * @param  string|list<string>  $reason  a string, or Reason::of(…)
     */
    public function everything(string|array $reason = '', bool $network = false): void
    {
        // On a multisite the sites share the app's cache: a menu saved on one
        // site is every page of that site, not of the others. $network is for
        // what changes them all — an update, a plugin activated for the network.
        $scope = $network ? null : $this->siteScope();
        if ($scope !== null) {
            $this->sites[$scope] = true;
        } else {
            $this->everything = true;
        }
        $this->remember($reason);
    }

    /** Every page of the site WordPress is on now, as one prefix — null on a single site. */
    private function siteScope(): ?string
    {
        if ($this->site === null) {
            return null;
        }
        $scope = ($this->site)();
        $scope = is_string($scope) ? self::normalize($scope) : null;

        // A prefix on a host of its own, or nothing: never a bare "/*", which is every site.
        return $scope !== null && str_ends_with($scope, '*') && preg_match('#^https?://#', $scope) ? $scope : null;
    }

    /** @param  string|list<string>  $reason */
    private function remember(string|array $reason): void
    {
        if ($reason !== '' && $reason !== [] && count($this->reasons) < 20 && ! in_array($reason, $this->reasons, true)) {
            $this->reasons[] = $reason;
        }
    }

    /**
     * How Cipi has this app's cache set up — on or off, how long a page is
     * kept, the size, on disk or in memory, the paths kept out, the pages it
     * holds now: `sudo cipi-cache-clear <app> --status`, which only reads.
     */
    public function status(): Status
    {
        if (! self::validApp($this->app)) {
            return Status::fromAnswer(2, "Not an app name: '{$this->app}'");
        }
        [$code, $out] = ($this->runner)(['sudo', '-n', self::HELPER, $this->app, '--status']);

        return Status::fromAnswer((int) $code, (string) $out);
    }

    public function pending(): bool
    {
        return $this->everything || $this->sites !== [] || $this->pages !== [];
    }

    /** @return list<string> */
    public function pages(): array
    {
        $pages = array_keys($this->pages);
        sort($pages);

        return $pages;
    }

    /** Whether what was collected is every page of the app. */
    public function wantsEverything(): bool
    {
        return $this->everything || (count($this->pages) > self::CLEAR_ABOVE && $this->siteScope() === null);
    }

    /**
     * Asks Cipi to purge what was collected, and forgets it.
     *
     * `everything`: every page of the app. `sites`: on a multisite, the sites
     * whose every page went (each a prefix, also in `pages`).
     *
     * @return array{ok: bool, everything: bool, sites: list<string>, pages: list<string>, output: string, reasons: list<string|list<string>>}
     */
    public function flush(): array
    {
        $pages = $this->pages();
        $everything = $this->wantsEverything();
        $sites = array_keys($this->sites);
        if (! $everything && count($pages) > self::CLEAR_ABOVE && ($scope = $this->siteScope()) !== null && ! in_array($scope, $sites, true)) {
            // Past that many pages one clear is cheaper: of this site, on a multisite.
            $sites[] = $scope;
        }
        if ($everything) {
            $sites = [];
        } elseif ($sites !== []) {
            // A site that goes whole takes its pages along: they are not sent again.
            $pages = array_values(array_filter($pages, static function (string $page) use ($sites): bool {
                foreach ($sites as $site) {
                    if (str_starts_with($page, substr($site, 0, -1))) {
                        return false;
                    }
                }

                return true;
            }));
            $pages = array_merge($sites, $pages);
        }
        $reasons = $this->reasons;
        $this->pages = [];
        $this->sites = [];
        $this->everything = false;
        $this->reasons = [];

        if (! self::validApp($this->app)) {
            return ['ok' => false, 'everything' => $everything, 'sites' => $sites, 'pages' => $pages, 'output' => "Not an app name: '{$this->app}'", 'reasons' => $reasons];
        }

        $outputs = [];
        $ok = true;
        $calls = $everything ? [[]] : array_chunk($pages, self::MAX_PER_CALL);
        foreach ($calls as $chunk) {
            [$code, $out] = ($this->runner)(array_merge(['sudo', '-n', self::HELPER, $this->app], $chunk));
            $outputs[] = trim($out);
            $ok = $ok && $code === 0;
        }

        return ['ok' => $ok, 'everything' => $everything, 'sites' => $sites, 'pages' => $everything ? [] : $pages, 'output' => implode("\n", array_filter($outputs)), 'reasons' => $reasons];
    }

    /**
     * A page as the helper takes it, or null. Query strings go (a page with
     * one is not cached unless it is only tracking, and the path purges those
     * variants too); fragments go; the characters of a path stay as the
     * browser sends them.
     */
    public static function normalize(string $page): ?string
    {
        $page = trim($page);
        if ($page === '') {
            return null;
        }
        $prefix = str_ends_with($page, '*');
        if ($prefix) {
            $page = rtrim($page, '*');
        }
        $host = '';
        $scheme = '';
        if (preg_match('#^(https?)://([^/?\#]+)(.*)$#i', $page, $m)) {
            $scheme = strtolower($m[1]);
            $host = strtolower($m[2]);
            $page = $m[3] === '' ? '/' : $m[3];
            if (! preg_match('/^[a-z0-9.-]{1,253}(:[0-9]{1,5})?$/', $host)) {
                return null;
            }
        }
        $page = preg_replace('/[?#].*$/s', '', $page) ?? '';
        if ($page === '' || $page[0] !== '/') {
            return null;
        }
        // Encode what a browser would (spaces, accents), keep what it would not.
        $page = preg_replace_callback('#[^A-Za-z0-9._~%:@!,;=+/-]#', fn ($c) => rawurlencode($c[0]), $page) ?? '';
        $page = preg_replace('#/{2,}#', '/', $page) ?? $page;
        if (strlen($page) > 2048) {
            return null;
        }

        return ($host !== '' ? "{$scheme}://{$host}" : '') . $page . ($prefix ? '*' : '');
    }

    public static function validApp(string $app): bool
    {
        return (bool) preg_match('/^[a-z][a-z0-9]{2,31}$/', $app);
    }

    /**
     * The app this WordPress runs as: CIPI_CACHE_APP if defined, else the
     * Linux user PHP runs as (on Cipi, the app's user is the app's name).
     */
    public static function detectApp(): string
    {
        if (defined('CIPI_CACHE_APP') && is_string(CIPI_CACHE_APP)) {
            return CIPI_CACHE_APP;
        }
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $info = posix_getpwuid(posix_geteuid());
            if (is_array($info) && isset($info['name'])) {
                return (string) $info['name'];
            }
        }

        return (string) get_current_user();
    }

    /** Whether PHP may start a command at all (some hosts disable it). */
    public static function canRun(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return (function_exists('proc_open') && ! in_array('proc_open', $disabled, true))
            || (function_exists('exec') && ! in_array('exec', $disabled, true));
    }

    /**
     * Runs the command without a shell where it can (proc_open with an array),
     * each argument quoted where it cannot.
     *
     * @param  list<string>  $argv
     * @return array{0: int, 1: string}
     */
    public static function run(array $argv): array
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (function_exists('proc_open') && ! in_array('proc_open', $disabled, true)) {
            $proc = @proc_open($argv, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($proc)) {
                $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);

                return [proc_close($proc), $out];
            }
        }
        if (function_exists('exec') && ! in_array('exec', $disabled, true)) {
            $lines = [];
            $code = 1;
            @exec(implode(' ', array_map('escapeshellarg', $argv)) . ' 2>&1', $lines, $code);

            return [$code, implode("\n", $lines)];
        }

        return [127, 'PHP may not run commands here (proc_open and exec are disabled)'];
    }
}

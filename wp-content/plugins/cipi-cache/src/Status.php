<?php
/**
 * How Cipi has the app's page cache set up, as the app itself may read it:
 *
 *   sudo /usr/local/bin/cipi-cache-clear <app> --status
 *
 * answers with one line of JSON — on or off, how long a page is kept, the
 * size, on disk or in memory, the paths kept out, the pages held now — and
 * changes nothing. This class reads that answer and puts it into words, for
 * Cipi Cache → Settings and `wp cipi-cache status`. Nothing here is a setting
 * of the plugin: each one is changed on the server, with the `cipi cache`
 * command shown next to it (or from the Cipi panel).
 *
 * A Cipi from before `--status` takes it for a page to purge and refuses it
 * ("not a page of …"), or, with the cache off, has nothing to empty: that is
 * a server to update (`sudo cipi self-update`), not an error.
 */

namespace Cipi\Cache;

// Asked for by its address: nothing. Not exit: Composer's autoloader can load
// this file before WordPress (Bedrock), and exit would end that process.
if (! defined('ABSPATH')) {
    return;
}

final class Status
{
    /** Cipi answered: data() is how the cache is set up. */
    public const OK = 'ok';

    /** A Cipi from before it could say: only on or off is known. */
    public const OLDER = 'older';

    /** Cipi was not reached, or what it said is not an answer. */
    public const FAILED = 'failed';

    /** @param  array<string, mixed>  $data */
    private function __construct(private string $state, private array $data, private string $output) {}

    /** From what the command answered: its exit code, and its output. */
    public static function fromAnswer(int $code, string $output): self
    {
        $output = trim($output);
        if ($code === 0) {
            // The answer is a line of JSON; a warning of sudo's may come with it.
            foreach (preg_split('/\R/', $output) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] !== '{') {
                    continue;
                }
                $json = json_decode($line, true);
                if (is_array($json) && is_bool($json['enabled'] ?? null)) {
                    return new self(self::OK, self::clean($json), '');
                }
            }
        }
        if (str_contains($output, 'not a page of')) {
            return new self(self::OLDER, ['enabled' => true], $output);
        }
        if ($code === 0 && str_contains($output, 'nothing to empty')) {
            return new self(self::OLDER, ['enabled' => false], $output);
        }

        return new self(self::FAILED, [], $output !== '' ? $output : "exit code {$code}");
    }

    public function state(): string
    {
        return $this->state;
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        return $this->data;
    }

    /** What Cipi said, when it was not an answer. */
    public function output(): string
    {
        return $this->output;
    }

    /**
     * What is shown: a label, what it is, and the commands that change it —
     * to run on the server.
     *
     * `attention` is for what the admin should look at; `hint`, the values a
     * command takes.
     *
     * @return list<array{label: string, value: string, commands: list<string>, hint: string, attention: bool}>
     */
    public function rows(string $app): array
    {
        $cipi = "sudo cipi cache {$app}";
        $row = static fn (string $label, string $value, array $commands = [], bool $attention = false, string $hint = ''): array => ['label' => $label, 'value' => $value, 'commands' => $commands, 'hint' => $hint, 'attention' => $attention];

        if ($this->state === self::FAILED) {
            return [$row('Page cache', 'Cipi did not say: ' . $this->output, [], true)];
        }
        $d = $this->data;
        if ($this->state === self::OLDER) {
            return [
                $d['enabled'] ? $row('Page cache', 'on', ["{$cipi} off"]) : $row('Page cache', 'off — PHP makes every page, and there is nothing to purge', ["{$cipi} on"], true),
                $row('Its settings', 'Cipi on this server is too old to tell the site: update it', ['sudo cipi self-update'], true),
            ];
        }

        $rows = [];
        if (! $d['supported']) {
            $rows[] = $row('Page cache', 'not available for this kind of app', [], true);
        } elseif (! $d['enabled']) {
            $rows[] = $row('Page cache', 'off — PHP makes every page, and there is nothing to purge', ["{$cipi} on"], true);
        } elseif ($d['suspended']) {
            $rows[] = $row('Page cache', 'on, but the app is suspended: no page is served', ["sudo cipi app unsuspend {$app}"], true);
        } elseif (! $d['active']) {
            $rows[] = $row('Page cache', 'on in Cipi\'s settings, but nginx is not caching: turn it on again', ["{$cipi} on"], true);
        } else {
            $rows[] = $row('Page cache', 'on — nginx answers visitors with the pages it keeps', ["{$cipi} off"]);
        }
        if ($d['supported'] && $d['enabled']) {
            if ($d['ttl'] !== '') {
                $rows[] = $row('A page is kept', self::duration($d['ttl']), ["{$cipi} ttl <time>"], false, '30s · 10m · 1h · 7d');
            }
            if ($d['size'] !== '') {
                $rows[] = $row('Size', 'up to ' . self::size($d['size']), ["{$cipi} size <size>"], false, '256m · 2g');
            }
            if ($d['storage'] === 'memory' && ! $d['in_memory']) {
                $rows[] = $row('Where', 'on disk — memory was asked for, and is not mounted', ["{$cipi} storage memory"], true);
            } elseif ($d['in_memory']) {
                $rows[] = $row('Where', 'in memory (empty after a restart of the server)', ["{$cipi} storage disk"]);
            } else {
                $rows[] = $row('Where', 'on disk', ["{$cipi} storage memory"]);
            }
            $rows[] = $row('It holds', Admin::pages($d['files']) . ', ' . self::bytes($d['bytes']));
            $rows[] = $d['clear_on_deploy']
                ? $row('After a deploy', 'emptied', ["{$cipi} on --no-deploy-clear"])
                : $row('After a deploy', 'not emptied', ["{$cipi} on --deploy-clear"]);
            // Besides what Cipi keeps out for every app.
            $never = 'what Cipi never caches: signed-in visitors, carts, wp-admin, query strings (tracking ones apart)';
            $rows[] = $d['exclude'] === []
                ? $row('Never cached', "no path of this site's own — only {$never}", ["{$cipi} exclude add <path>"], false, "/cart* · /feed")
                : $row('Never cached', implode(' ', $d['exclude']) . " — and {$never}", ["{$cipi} exclude add <path>", "{$cipi} exclude remove <path>"], false, "/cart* · /feed");
        }
        if ($d['cipi'] !== '') {
            $rows[] = $row('Cipi', $d['cipi']);
        }

        return $rows;
    }

    /** One line: "on — a page is kept 10 minutes, up to 256 MB on disk; now 412 pages, 8.8 MB". */
    public function line(): string
    {
        if ($this->state === self::FAILED) {
            return 'unknown — ' . $this->output;
        }
        $d = $this->data;
        if ($this->state === self::OLDER) {
            return ($d['enabled'] ? 'on' : 'off') . ' — this Cipi does not say more: sudo cipi self-update';
        }
        if (! $d['supported']) {
            return 'not available for this kind of app';
        }
        if (! $d['enabled']) {
            return 'off';
        }
        $where = $d['in_memory'] ? 'in memory' : ($d['storage'] === 'memory' ? 'on disk (memory asked for, not mounted)' : 'on disk');
        $line = $d['suspended'] ? 'on, the app suspended' : ($d['active'] ? 'on' : 'on, nginx not caching');
        $line .= $d['ttl'] !== '' ? ' — a page is kept ' . self::duration($d['ttl']) : ' —';
        $line .= $d['size'] !== '' ? ', up to ' . self::size($d['size']) . " {$where}" : ", {$where}";

        return $line . '; now ' . Admin::pages($d['files']) . ', ' . self::bytes($d['bytes']);
    }

    /** "10m" → "10 minutes", "1h" → "1 hour". */
    public static function duration(string $ttl): string
    {
        if (! preg_match('/^([1-9][0-9]{0,6})([smhd])$/', $ttl, $m)) {
            return $ttl;
        }
        $unit = ['s' => 'second', 'm' => 'minute', 'h' => 'hour', 'd' => 'day'][$m[2]];

        return $m[1] . ' ' . $unit . ($m[1] === '1' ? '' : 's');
    }

    /** "256m" → "256 MB", "2g" → "2 GB". */
    public static function size(string $size): string
    {
        return preg_match('/^([1-9][0-9]{0,5})([mg])$/', $size, $m) ? $m[1] . ($m[2] === 'g' ? ' GB' : ' MB') : $size;
    }

    /** 9175040 → "8.8 MB". */
    public static function bytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 1, '.', '') . ' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1, '.', '') . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0, '.', '') . ' KB';
        }

        return max(0, $bytes) . ' B';
    }

    /**
     * What the plugin shows of the answer, each field of the kind it is said
     * to be — the rest is dropped.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    private static function clean(array $json): array
    {
        $exclude = [];
        foreach (is_array($json['exclude'] ?? null) ? $json['exclude'] : [] as $path) {
            if (is_string($path) && preg_match('#^/[A-Za-z0-9._~%/*-]{0,127}$#', $path) && count($exclude) < 100) {
                $exclude[] = $path;
            }
        }
        $text = static fn (string $key, string $pattern): string => is_string($json[$key] ?? null) && preg_match($pattern, $json[$key]) ? $json[$key] : '';
        $count = static fn (string $key): int => is_int($json[$key] ?? null) ? max(0, $json[$key]) : 0;

        return [
            'enabled' => $json['enabled'] === true,
            'active' => ($json['active'] ?? null) === true,
            'supported' => ($json['supported'] ?? true) !== false,
            'suspended' => ($json['suspended'] ?? null) === true,
            'ttl' => $text('ttl', '/^[1-9][0-9]{0,6}[smhd]$/'),
            'size' => $text('size', '/^[1-9][0-9]{0,5}[mg]$/'),
            'storage' => ($json['storage'] ?? '') === 'memory' ? 'memory' : 'disk',
            'in_memory' => ($json['in_memory'] ?? null) === true,
            'clear_on_deploy' => ($json['clear_on_deploy'] ?? true) !== false,
            'exclude' => $exclude,
            'files' => $count('files'),
            'bytes' => $count('bytes'),
            'cipi' => $text('cipi', '/^[0-9]+(\.[0-9]+){1,3}$/'),
        ];
    }
}

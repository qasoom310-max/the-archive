<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AbdullahChatSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Describes the WhatsApp chat exports the owner uploaded for Abdullah
 * (Settings → Abdullah → Abdullah on the website) WITHOUT revealing any of
 * their content: only counts, file types, sizes, the shape of the data
 * (field names that repeat across many messages) and the date range.
 *
 * The output is read through a GitHub Actions log, and the repository is
 * public, so it must never print a message, a name, a phone number or a
 * file name from inside an export. Field names are printed only when they
 * look like schema (letters, repeat across most objects); anything else is
 * shown as "*".
 *
 *   php artisan abdullah:chat-stats
 */
final class AbdullahChatStatsCommand extends Command
{
    protected $signature = 'abdullah:chat-stats';

    protected $description = 'Count the uploaded Abdullah chat exports without printing any of their content.';

    /** Largest single text entry that is parsed (bigger ones are only counted). */
    private const PARSE_LIMIT = 150 * 1024 * 1024;

    private const MEDIA = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'opus', 'ogg', 'mp3', 'm4a', 'aac', 'mp4', 'mov', '3gp', 'pdf', 'vcf', 'webm', 'doc', 'docx', 'xls', 'xlsx'];

    /** @var array<string, int> extension => files */
    private array $types = [];

    private int $textFiles = 0;

    private int $skippedLarge = 0;

    private int $unreadable = 0;

    /** @var array<string, array{files: int, items: int, keys: array<string, int>}> */
    private array $shapes = [];

    private int $messages = 0;

    private int $arabic = 0;

    private ?int $first = null;

    private int $characters = 0;

    /** @var array<int, int> */
    private array $yearCounts = [];

    /** @var array<string, int> */
    private array $messageTypes = [];

    /** @var list<int> text messages in each chat */
    private array $perChat = [];

    /** @var list<int> days between a chat's first and last message */
    private array $spanDays = [];

    private ?int $last = null;

    public function handle(): int
    {
        @ini_set('memory_limit', '1536M');

        $disk = Storage::disk('local');
        $files = array_values(array_filter(
            $disk->files(AbdullahChatSource::FOLDER),
            fn (string $p): bool => ! str_starts_with(basename($p), '.'),
        ));
        $leftovers = count($disk->directories(AbdullahChatSource::FOLDER . '/tmp'));

        $this->line('Uploaded files: ' . count($files) . ($leftovers > 0 ? " (plus {$leftovers} unfinished upload(s) in tmp)" : ''));

        foreach ($files as $i => $path) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $size = (int) $disk->size($path);
            $this->line(sprintf('  file %d: .%s, %s', $i + 1, $ext, $this->human($size)));

            $full = $disk->path($path);
            if ($ext === 'zip') {
                $this->zip($full);
            } else {
                $this->count($ext);
                if ($size <= self::PARSE_LIMIT) {
                    $this->text($ext, (string) file_get_contents($full));
                } else {
                    $this->skippedLarge++;
                }
            }
        }

        $this->newLine();
        $this->line('Inside, by type:');
        ksort($this->types);
        foreach ($this->types as $ext => $n) {
            $this->line(sprintf('  .%s: %d%s', $ext === '' ? '(none)' : $ext, $n, in_array($ext, self::MEDIA, true) ? ' (media, not used)' : ''));
        }
        $this->line("Text files read: {$this->textFiles}" . ($this->skippedLarge > 0 ? ", too big to read: {$this->skippedLarge}" : '') . ($this->unreadable > 0 ? ", unreadable: {$this->unreadable}" : ''));

        $this->newLine();
        $this->line('Data shapes (lists of records):');
        uasort($this->shapes, fn (array $a, array $b): int => $b['items'] <=> $a['items']);
        foreach (array_slice($this->shapes, 0, 8, true) as $sig => $s) {
            arsort($s['keys']);
            $keys = array_keys(array_filter($s['keys'], fn (int $n): bool => $n >= max(1, (int) ($s['items'] * 0.3))));
            $this->line(sprintf('  %s: %d records in %d file(s); fields: %s', $sig, $s['items'], $s['files'], $keys === [] ? '-' : implode(', ', array_slice($keys, 0, 15))));
        }

        $this->newLine();
        $this->line("Messages found: {$this->messages} (with Arabic letters: {$this->arabic})");
        $this->line('Dates: ' . ($this->first === null ? 'not found' : date('Y-m', $this->first) . ' to ' . date('Y-m', (int) $this->last)));
        $this->line('Text characters: ' . $this->characters . ' (about ' . (int) ceil($this->characters / 3) . ' tokens)');
        $this->line('Text messages per chat: ' . $this->spread($this->perChat));
        $this->line('Days covered per chat: ' . $this->spread($this->spanDays));
        arsort($this->messageTypes);
        $this->line('Message types: ' . ($this->messageTypes === [] ? '-' : implode(', ', array_map(
            fn (string $k, int $n): string => "{$k} {$n}",
            array_keys(array_slice($this->messageTypes, 0, 10, true)),
            array_slice($this->messageTypes, 0, 10, true),
        ))));
        if ($this->first !== null) {
            $years = [];
            foreach ($this->yearCounts as $y => $n) {
                $years[] = "{$y}: {$n}";
            }
            $this->line('Messages by year: ' . implode(', ', $years));
        }

        return self::SUCCESS;
    }

    private function zip(string $full): void
    {
        $zip = new ZipArchive();
        if ($zip->open($full) !== true) {
            $this->warn('  could not open the zip');
            $this->unreadable++;

            return;
        }

        $this->line('  entries in zip: ' . $zip->numFiles);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false || str_ends_with($stat['name'], '/')) {
                continue;
            }
            $base = basename($stat['name']);
            if (str_starts_with($base, '.') || str_starts_with($stat['name'], '__MACOSX/')) {
                continue;
            }
            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            $this->count($ext);

            if (in_array($ext, ['json', 'txt', 'csv', 'html', 'htm'], true)) {
                if ($stat['size'] > self::PARSE_LIMIT) {
                    $this->skippedLarge++;

                    continue;
                }
                $body = $zip->getFromIndex($i);
                if ($body === false) {
                    $this->unreadable++;

                    continue;
                }
                $this->text($ext, $body);
            }
        }
        $zip->close();
    }

    private function count(string $ext): void
    {
        $this->types[$ext] = ($this->types[$ext] ?? 0) + 1;
    }

    private function text(string $ext, string $body): void
    {
        $this->textFiles++;
        $body = (string) preg_replace('/^\xEF\xBB\xBF/', '', $body);

        if ($ext === 'json') {
            $data = json_decode($body, true);
            if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
                $this->unreadable++;

                return;
            }
            $seen = [];
            $this->walk($data, '$', 0, $seen);

            return;
        }

        if ($ext === 'txt') {
            // WhatsApp's own text export: "[12/03/2022, 14:05:11] Name: text" or "12/03/2022, 14:05 - Name: text".
            if (preg_match_all('/^\[?(\d{1,2})[\/.](\d{1,2})[\/.](\d{2,4}),? \d{1,2}:\d{2}[^\n]*$/mu', $body, $m, PREG_SET_ORDER) > 0) {
                foreach ($m as $row) {
                    $this->messages++;
                    if (preg_match('/\p{Arabic}/u', $row[0]) === 1) {
                        $this->arabic++;
                    }
                    $year = (int) $row[3];
                    $this->date(mktime(0, 0, 0, 1, 1, $year < 100 ? 2000 + $year : $year) ?: null);
                }
            }

            return;
        }

        if ($ext === 'csv') {
            $lines = preg_split('/\r\n|\n|\r/', trim($body)) ?: [];
            $header = str_getcsv((string) array_shift($lines), escape: '\\');
            $keys = [];
            foreach ($header as $h) {
                $keys[$this->safeKey((string) $h)] = count($lines);
            }
            $this->shape('csv rows', count($lines), $keys);
            $this->messages += count($lines);
            $this->arabic += count(array_filter($lines, fn (string $l): bool => preg_match('/\p{Arabic}/u', $l) === 1));
        }
    }

    /**
     * Find every list of records inside a JSON document and tally it.
     *
     * @param  array<string, true>  $seen
     */
    private function walk(mixed $node, string $path, int $depth, array &$seen): void
    {
        if (! is_array($node) || $depth > 6) {
            return;
        }

        if (array_is_list($node)) {
            $objects = array_filter($node, fn ($v): bool => is_array($v) && ! array_is_list($v));
            if (count($objects) > 0) {
                $keys = [];
                foreach ($objects as $o) {
                    foreach (array_keys($o) as $k) {
                        $sk = $this->safeKey((string) $k);
                        $keys[$sk] = ($keys[$sk] ?? 0) + 1;
                    }
                }
                $sig = $path . '[]';
                $first = isset($seen[$sig]);
                $seen[$sig] = true;
                $this->shape($sig, count($objects), $keys, ! $first);
                $this->messageFields($objects);
            }
            foreach (array_slice($node, 0, 5000) as $v) {
                $this->walk($v, $path . '[]', $depth + 1, $seen);
            }

            return;
        }

        // An object. Many keys that do not look like schema (phone numbers, chat ids) = a map.
        $map = count($node) > 20;
        foreach ($node as $k => $v) {
            $this->walk($v, $path . '.' . ($map ? '*' : $this->safeKey((string) $k)), $depth + 1, $seen);
        }
    }

    /** @param  array<int, array<string, mixed>>  $objects */
    private function messageFields(array $objects): void
    {
        $sample = reset($objects);
        if (! is_array($sample)) {
            return;
        }
        $textKey = null;
        $dateKey = null;
        $typeKey = null;
        foreach (array_keys($sample) as $k) {
            $k = (string) $k;
            if ($textKey === null && preg_match('/^(message|msg)?_?(body|text|content)$|^(message|msg)$/i', $k) === 1) {
                $textKey = $k;
            }
            if ($typeKey === null && preg_match('/^(message|msg)?_?type$/i', $k) === 1) {
                $typeKey = $k;
            }
            if ($dateKey === null && preg_match('/(date|time|timestamp)/i', $k) === 1) {
                $dateKey = $k;
            }
        }
        if ($textKey === null) {
            return;
        }

        $inThisList = 0;
        $from = null;
        $to = null;
        foreach ($objects as $o) {
            if ($typeKey !== null && is_string($o[$typeKey] ?? null)) {
                // A message type ("text", "image"…) is schema, not content — but only print tidy words.
                $type = preg_match('/^[A-Za-z_]{1,20}$/', $o[$typeKey]) === 1 ? strtolower($o[$typeKey]) : '*';
                $this->messageTypes[$type] = ($this->messageTypes[$type] ?? 0) + 1;
            }
            $t = $o[$textKey] ?? null;
            if (! is_string($t) || trim($t) === '') {
                continue;
            }
            $inThisList++;
            $this->characters += mb_strlen($t);
            if ($dateKey !== null) {
                $when = $this->toTime($o[$dateKey] ?? null);
                if ($when !== null) {
                    $from = $from === null ? $when : min($from, $when);
                    $to = $to === null ? $when : max($to, $when);
                }
            }
            $this->messages++;
            if (preg_match('/\p{Arabic}/u', $t) === 1) {
                $this->arabic++;
            }
            if ($dateKey !== null) {
                $this->date($this->toTime($o[$dateKey] ?? null));
            }
        }
        $this->perChat[] = $inThisList;
        if ($from !== null && $to !== null) {
            $this->spanDays[] = (int) round(($to - $from) / 86400);
        }
    }

    private function toTime(mixed $v): ?int
    {
        if (is_int($v) || is_float($v) || (is_string($v) && ctype_digit($v))) {
            $n = (int) $v;
            if ($n > 100_000_000_000) {
                $n = intdiv($n, 1000);
            }

            return $n > 0 ? $n : null;
        }
        if (is_string($v) && $v !== '') {
            $t = strtotime($v);

            return $t === false ? null : $t;
        }

        return null;
    }

    private function date(?int $t): void
    {
        // Ignore nonsense dates (before WhatsApp existed, or in the future).
        if ($t === null || $t < 1_230_768_000 || $t > time() + 86_400) {
            return;
        }
        $year = (int) date('Y', $t);
        $this->yearCounts[$year] = ($this->yearCounts[$year] ?? 0) + 1;
        ksort($this->yearCounts);
        $this->first = $this->first === null ? $t : min($this->first, $t);
        $this->last = $this->last === null ? $t : max($this->last, $t);
    }

    /** @param  array<string, int>  $keys */
    private function shape(string $sig, int $items, array $keys, bool $newFile = true): void
    {
        $s = $this->shapes[$sig] ?? ['files' => 0, 'items' => 0, 'keys' => []];
        $s['files'] += $newFile ? 1 : 0;
        $s['items'] += $items;
        foreach ($keys as $k => $n) {
            $s['keys'][$k] = ($s['keys'][$k] ?? 0) + $n;
        }
        $this->shapes[$sig] = $s;
    }

    /** A field name is printed only if it looks like schema; anything else could be personal. */
    private function safeKey(string $k): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z_ \-]{0,30}$/', $k) === 1 ? $k : '*';
    }

    /** @param  list<int>  $values */
    private function spread(array $values): string
    {
        if ($values === []) {
            return '-';
        }
        sort($values);
        $n = count($values);

        return sprintf('min %d, middle %d, max %d (%d chats)', $values[0], $values[intdiv($n, 2)], $values[$n - 1], $n);
    }

    private function human(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024) . ' KB';
    }
}

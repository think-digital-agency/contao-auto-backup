<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Sync;

/**
 * Compares the website with the Dropbox and decides what to do.
 *
 * <folder>/aktuell        latest version of all files
 * <folder>/archiv/<time>  replaced and deleted files
 */
class SyncPlan
{
    public const KEEP_DAYS = 180;

    /** @var array<array{string, int, int}> Relative path, size, modification time */
    public array $uploads = [];

    /** @var array<array{from_path: string, to_path: string}> */
    public array $moves = [];

    /** @var array<string> */
    public array $deletes = [];

    /** @var array<string> Files whose names only differ in upper and lower case */
    public array $conflicts = [];

    public int $bytes = 0;

    /**
     * Dropbox ignores case and stores umlauts in the composed form.
     */
    public static function key(string $path): string
    {
        if (class_exists(\Normalizer::class)) {
            $path = \Normalizer::normalize($path) ?: $path;
        }

        return mb_strtolower($path, 'UTF-8');
    }

    /**
     * @param array<string, array{int, int, string}> $local  Size, modification time and hash by relative path
     * @param array<string, string>                  $remote Hash by path below the backup folder
     */
    public static function create(array $local, array $remote, string $folder, int $now): self
    {
        $plan = new self();
        $archive = $folder.'/archiv/'.gmdate('Y-m-d_H-i-s', $now);
        $current = [];
        $months = [];
        $expired = [];

        foreach ($remote as $path => $hash) {
            if (0 === strpos($path, 'aktuell/')) {
                $current[self::key(substr($path, 8))] = [substr($path, 8), $hash];
            } elseif (preg_match('#^archiv/(\d{4}-\d{2}-\d{2})[^/]*/#', $path, $match)) {
                if (strtotime($match[1].' UTC') < $now - self::KEEP_DAYS * 86400) {
                    $expired[$folder.'/'.rtrim($match[0], '/')] = true;
                } elseif (null !== ($month = self::dumpMonth($path))) {
                    $months[$month] = true;
                }
            }
        }

        $seen = [];

        foreach ($local as $path => [$size, $mtime, $hash]) {
            $key = self::key($path);

            if (isset($seen[$key])) {
                $plan->conflicts[] = $path;
                continue;
            }

            $seen[$key] = true;

            if (isset($current[$key])) {
                if ($current[$key][1] === $hash) {
                    continue;
                }

                $plan->move($folder, $current[$key][0], $archive);
            }

            $plan->uploads[] = [$path, $size, $mtime];
            $plan->bytes += $size;
        }

        foreach ($current as $key => [$path]) {
            if (isset($seen[$key])) {
                continue;
            }

            // Contao removes old dumps every day, one per month is enough for the archive
            $month = self::dumpMonth($path);

            if (null !== $month && isset($months[$month])) {
                $plan->deletes[] = $folder.'/aktuell/'.$path;
                continue;
            }

            if (null !== $month) {
                $months[$month] = true;
            }

            $plan->move($folder, $path, $archive);
        }

        $plan->deletes = array_merge($plan->deletes, array_keys($expired));

        // The most important files first
        usort($plan->uploads, static fn (array $a, array $b): int => [0 !== strpos($a[0], 'var/backups/'), $a[1] > 4194304] <=> [0 !== strpos($b[0], 'var/backups/'), $b[1] > 4194304]);

        return $plan;
    }

    private function move(string $folder, string $path, string $archive): void
    {
        $this->moves[] = ['from_path' => $folder.'/aktuell/'.$path, 'to_path' => $archive.'/'.$path];
    }

    private static function dumpMonth(string $path): ?string
    {
        return preg_match('#(?:^|/)var/backups/backup__(\d{6})\d{8}\.sql(\.gz)?$#', $path, $match) ? $match[1] : null;
    }
}

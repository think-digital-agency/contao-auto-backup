<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Tests\Sync;

use PHPUnit\Framework\TestCase;
use ThinkDigital\ContaoAutoBackup\Sync\SyncPlan;

class SyncPlanTest extends TestCase
{
    private const NOW = 1798027200; // 2026-12-23 12:00 UTC

    public function testUploadsNewAndChangedFilesOnly(): void
    {
        $plan = $this->plan(
            ['same.txt' => [1, 5, 'a'], 'changed.txt' => [2, 5, 'new'], 'added.txt' => [3, 5, 'c']],
            ['aktuell/same.txt' => 'a', 'aktuell/changed.txt' => 'old']
        );

        $this->assertSame(['changed.txt', 'added.txt'], array_column($plan->uploads, 0));
        $this->assertSame(5, $plan->bytes);
        $this->assertSame([['from_path' => '/x/aktuell/changed.txt', 'to_path' => '/x/archiv/2026-12-23_12-00-00/changed.txt']], $plan->moves);
        $this->assertSame([], $plan->deletes);
    }

    public function testDeletedFilesAreArchived(): void
    {
        $plan = $this->plan([], ['aktuell/files/gone.txt' => 'a']);

        $this->assertSame('/x/archiv/2026-12-23_12-00-00/files/gone.txt', $plan->moves[0]['to_path']);
    }

    public function testCaseAndUnicodeFormDoNotMatter(): void
    {
        $plan = $this->plan(["files/U\u{0308}ber.txt" => [1, 1, 'a']], ["aktuell/files/\u{00FC}ber.TXT" => 'a']);

        $this->assertSame([[], []], [$plan->uploads, $plan->moves]);
    }

    public function testNamesThatOnlyDifferInCaseAreReported(): void
    {
        $plan = $this->plan(['a.txt' => [1, 1, 'a'], 'A.txt' => [1, 1, 'b']], []);

        $this->assertSame(['a.txt'], array_column($plan->uploads, 0));
        $this->assertSame(['A.txt'], $plan->conflicts);
    }

    public function testKeepsOneArchivedDumpPerMonth(): void
    {
        $plan = $this->plan([], [
            'aktuell/var/backups/backup__20261101000100.sql.gz' => 'a',
            'aktuell/var/backups/backup__20261102000100.sql.gz' => 'b',
            'aktuell/var/backups/backup__20261201000100.sql.gz' => 'c',
            'archiv/2026-12-05_00-00-00/var/backups/backup__20261202000100.sql.gz' => 'd',
        ]);

        $this->assertSame(['/x/aktuell/var/backups/backup__20261101000100.sql.gz'], array_column($plan->moves, 'from_path'));
        $this->assertSame([
            '/x/aktuell/var/backups/backup__20261102000100.sql.gz',
            '/x/aktuell/var/backups/backup__20261201000100.sql.gz',
        ], $plan->deletes);
    }

    public function testRemovesExpiredArchives(): void
    {
        $plan = $this->plan([], ['archiv/2026-06-01_00-00-00/a.txt' => 'a', 'archiv/2026-06-01_00-00-00/b.txt' => 'b', 'archiv/2026-12-01_00-00-00/a.txt' => 'a', 'archiv/notes/a.txt' => 'a']);

        $this->assertSame(['/x/archiv/2026-06-01_00-00-00'], $plan->deletes);
        $this->assertSame([], $plan->moves);
    }

    public function testDatabaseDumpsAreUploadedFirst(): void
    {
        $plan = $this->plan(['big.mp4' => [9000000, 1, 'a'], 'small.txt' => [1, 1, 'b'], 'var/backups/x.sql.gz' => [9000000, 1, 'c']], []);

        $this->assertSame(['var/backups/x.sql.gz', 'small.txt', 'big.mp4'], array_column($plan->uploads, 0));
    }

    private function plan(array $local, array $remote): SyncPlan
    {
        return SyncPlan::create($local, $remote, '/x', self::NOW);
    }
}

<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Tests\Cron;

use Contao\CoreBundle\Doctrine\Backup\Backup;
use Contao\CoreBundle\Doctrine\Backup\BackupManager;
use Contao\CoreBundle\Doctrine\Backup\Config\CreateConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ThinkDigital\ContaoAutoBackup\Cron\BackupCron;

class BackupCronTest extends TestCase
{
    private const FILENAME = 'backup__20261223000200.sql.gz';

    public function testCreatesBackupAndLogsSuccess(): void
    {
        $manager = $this->createManager();
        $manager->expects($this->once())->method('create');

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('log')
            ->with('info', 'Database backup created: '.self::FILENAME)
        ;

        (new BackupCron($manager, $logger))();
    }

    public function testLogsErrorAndDoesNotThrow(): void
    {
        $manager = $this->createManager();
        $manager->method('create')->willThrowException(new \RuntimeException('disk full'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('log')
            ->with('error', 'Database backup failed: disk full')
        ;

        (new BackupCron($manager, $logger))();
    }

    public function testWorksWithoutLogger(): void
    {
        $manager = $this->createManager();
        $manager->expects($this->once())->method('create');

        (new BackupCron($manager))();
    }

    /**
     * @return BackupManager&\PHPUnit\Framework\MockObject\MockObject
     */
    private function createManager()
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->method('createCreateConfig')->willReturn(new CreateConfig(new Backup(self::FILENAME)));

        return $manager;
    }
}

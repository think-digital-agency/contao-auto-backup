<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Cron;

use Contao\CoreBundle\Doctrine\Backup\BackupManager;
use Contao\CoreBundle\Monolog\ContaoContext;
use Psr\Log\LoggerInterface;
use ThinkDigital\ContaoAutoBackup\Notification\AlertMailer;
use ThinkDigital\ContaoAutoBackup\Sync\Synchronizer;

/**
 * Creates the backup within the running process. Starting a separate console
 * process would fail on hosts where no PHP binary can be found or executed.
 */
class BackupCron
{
    private BackupManager $backupManager;

    private ?LoggerInterface $logger;

    private ?Synchronizer $synchronizer;

    private ?AlertMailer $alerts;

    public function __construct(BackupManager $backupManager, ?LoggerInterface $logger = null, ?Synchronizer $synchronizer = null, ?AlertMailer $alerts = null)
    {
        $this->backupManager = $backupManager;
        $this->synchronizer = $synchronizer;
        $this->logger = $logger;
        $this->alerts = $alerts;
    }

    public function __invoke(): void
    {
        $this->backup();
    }

    /**
     * Saves the database and then starts the Dropbox backup.
     *
     * @return bool False if the database could not be saved
     */
    public function backup(): bool
    {
        // Keep going if the visitor disconnects or the dump takes longer
        ignore_user_abort(true);

        if (\function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        try {
            $config = $this->backupManager->createCreateConfig();
            $this->backupManager->create($config);
        } catch (\Throwable $exception) {
            // Do not rethrow, other cron jobs must not be affected
            $this->log('error', 'Database backup failed: '.$exception->getMessage(), 'ERROR');

            if (null !== $this->alerts) {
                $this->alerts->report(AlertMailer::DATABASE, $exception->getMessage());
            }

            $this->startSync();

            return false;
        }

        $this->log('info', 'Database backup created: '.$config->getBackup()->getFilename(), 'CRON');

        if (null !== $this->alerts) {
            $this->alerts->resolve(AlertMailer::DATABASE);
        }

        $this->startSync();

        return true;
    }

    /**
     * Only takes effect if a Dropbox is connected.
     */
    private function startSync(): void
    {
        if (null === $this->synchronizer) {
            return;
        }

        try {
            $this->synchronizer->start();
        } catch (\Throwable $exception) {
            $this->log('error', 'Dropbox backup failed: '.$exception->getMessage(), 'ERROR');
        }
    }

    private function log(string $level, string $message, string $action): void
    {
        if (null !== $this->logger) {
            $this->logger->log($level, $message, ['contao' => new ContaoContext(__CLASS__, $action)]);
        }
    }
}

<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Cron;

use Contao\CoreBundle\Cron\Cron;
use ThinkDigital\ContaoAutoBackup\Sync\Synchronizer;

/**
 * Continues a running Dropbox backup. Does nothing the rest of the day.
 */
class DropboxCron
{
    private Synchronizer $synchronizer;

    public function __construct(Synchronizer $synchronizer)
    {
        $this->synchronizer = $synchronizer;
    }

    public function __invoke(string $scope = Cron::SCOPE_WEB): void
    {
        if (!$this->synchronizer->isRunning()) {
            return;
        }

        ignore_user_abort(true);

        if (\function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $this->synchronizer->run($this->getSeconds($scope));
    }

    private function getSeconds(string $scope): int
    {
        // Without these functions the visitor has to wait until the cron job has finished
        $detached = Cron::SCOPE_CLI === $scope || \function_exists('fastcgi_finish_request') || \function_exists('litespeed_finish_request');
        $seconds = $detached ? 45 : 10;
        $limit = (int) \ini_get('max_execution_time');

        return $limit > 0 ? max(3, min($seconds, (int) ($limit / 2))) : $seconds;
    }
}

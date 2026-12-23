<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\EventListener;

use Contao\BackendUser;
use Contao\System;
use ThinkDigital\ContaoAutoBackup\Storage\ConnectionStore;
use ThinkDigital\ContaoAutoBackup\Sync\Synchronizer;

/**
 * Warns administrators on the back end start page if the Dropbox backup is overdue.
 */
class SystemMessagesListener
{
    private ConnectionStore $connections;

    private Synchronizer $synchronizer;

    public function __construct(ConnectionStore $connections, Synchronizer $synchronizer)
    {
        $this->connections = $connections;
        $this->synchronizer = $synchronizer;
    }

    public function __invoke(): string
    {
        if (!BackendUser::getInstance()->isAdmin) {
            return '';
        }

        $foreign = $this->connections->isForeign();

        if (!$foreign && (null === $this->connections->get() || !$this->synchronizer->isOverdue())) {
            return '';
        }

        System::loadLanguageFile('auto_backup');

        return '<p class="tl_error">'.$GLOBALS['TL_LANG']['auto_backup'][$foreign ? 'foreign' : 'overdue'].'</p>';
    }
}

<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup;

use Symfony\Component\HttpKernel\Bundle\Bundle;

class ContaoAutoBackupBundle extends Bundle
{
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}

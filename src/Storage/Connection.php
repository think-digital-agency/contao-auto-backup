<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Storage;

class Connection
{
    public string $appKey;

    public string $token;

    public string $account;

    public string $folder;

    public function __construct(string $appKey, string $token, string $account, string $folder)
    {
        $this->appKey = $appKey;
        $this->token = $token;
        $this->account = $account;
        $this->folder = $folder;
    }
}

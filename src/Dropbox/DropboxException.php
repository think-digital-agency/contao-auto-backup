<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Dropbox;

class DropboxException extends \RuntimeException
{
    /** Network problem, rate limit or server error: try again later */
    public const TEMPORARY = 'temporary';

    /** The connection was revoked or the code is invalid */
    public const AUTH = 'auth';

    /** The Dropbox account is full */
    public const SPACE = 'space';

    /** The request was rejected, trying again does not help */
    public const REJECTED = 'rejected';

    private string $type;

    private int $retryAfter;

    private array $error;

    public function __construct(string $type, string $message, int $retryAfter = 0, array $error = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);

        $this->type = $type;
        $this->retryAfter = $retryAfter;
        $this->error = $error;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getRetryAfter(): int
    {
        return $this->retryAfter;
    }

    /**
     * The "error" part of the Dropbox response.
     */
    public function getError(): array
    {
        return $this->error;
    }
}

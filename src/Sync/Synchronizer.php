<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Sync;

use Contao\CoreBundle\Monolog\ContaoContext;
use Psr\Log\LoggerInterface;
use ThinkDigital\ContaoAutoBackup\Dropbox\ContentHash;
use ThinkDigital\ContaoAutoBackup\Dropbox\DropboxClient;
use ThinkDigital\ContaoAutoBackup\Dropbox\DropboxException;
use ThinkDigital\ContaoAutoBackup\Notification\AlertMailer;
use ThinkDigital\ContaoAutoBackup\Storage\Connection;
use ThinkDigital\ContaoAutoBackup\Storage\ConnectionStore;
use ThinkDigital\ContaoAutoBackup\Storage\StateStore;

/**
 * Copies the website to the Dropbox in short steps. Each call of run() continues
 * where the last one stopped, so no server time limit can break a backup.
 */
class Synchronizer
{
    /** Files up to this size are uploaded in parallel, larger ones in chunks */
    private const CHUNK = 8388608;

    private const PARALLEL_FILES = 12;

    private const PARALLEL_BYTES = 16777216;

    private const COMMIT_FILES = 96;

    private const MAX_ATTEMPTS = 12;

    /** Three days */
    private const MAX_AGE = 259200;

    private ConnectionStore $connections;

    private StateStore $states;

    private DropboxClient $dropbox;

    private FileScanner $scanner;

    private ?LoggerInterface $logger;

    private ?AlertMailer $alerts;

    private float $deadline = 0;

    private array $state = [];

    public function __construct(ConnectionStore $connections, StateStore $states, DropboxClient $dropbox, FileScanner $scanner, ?LoggerInterface $logger = null, ?AlertMailer $alerts = null)
    {
        $this->connections = $connections;
        $this->states = $states;
        $this->dropbox = $dropbox;
        $this->scanner = $scanner;
        $this->logger = $logger;
        $this->alerts = $alerts;
    }

    /**
     * Requests a new backup. If there is one in progress, the next one follows directly.
     */
    public function start(): void
    {
        if (null === $this->connections->get()) {
            if (null !== $this->alerts && $this->connections->isForeign()) {
                $this->alerts->report(AlertMailer::PAUSED, '');
            }

            return;
        }

        if ($this->isRunning()) {
            $this->states->write('again', [true]);

            return;
        }

        $this->states->write('state', ['phase' => 'scan', 'started' => time(), 'attempts' => 0, 'wait' => 0] + $this->getSummary());
    }

    /**
     * Forgets the progress.
     */
    public function reset(): void
    {
        foreach (['state', 'remote', 'plan', 'again'] as $name) {
            $this->states->delete($name);
        }
    }

    public function isRunning(): bool
    {
        return !\in_array($this->getStatus()['phase'] ?? 'idle', ['idle', 'failed'], true);
    }

    /**
     * Whether the last backup failed or is too old.
     */
    public function isOverdue(): bool
    {
        $status = $this->getStatus();

        return 'failed' === ($status['phase'] ?? null) || ($status['last'] ?? $status['started'] ?? 0) < time() - self::MAX_AGE;
    }

    public function getStatus(): array
    {
        return $this->states->read('state');
    }

    /**
     * Works for the given number of seconds.
     */
    public function run(int $seconds): void
    {
        if (!$this->isRunning() || !$connection = $this->connections->get()) {
            return;
        }

        if (!$this->states->lock()) {
            return;
        }

        try {
            $this->deadline = microtime(true) + $seconds;
            $this->state = $this->states->read('state');

            if (($this->state['wait'] ?? 0) > time()) {
                return;
            }

            $this->dropbox->authenticate($connection->appKey, $connection->token);

            while ($this->isRunning() && !$this->isOver()) {
                $this->step($connection);
            }
        } catch (DropboxException $exception) {
            $this->handle($exception);
        } catch (\Throwable $exception) {
            $this->fail($exception->getMessage());
        } finally {
            $this->states->unlock();
        }
    }

    private function step(Connection $connection): void
    {
        $folder = '/'.$connection->folder;

        switch ($this->state['phase']) {
            case 'scan':
                $this->scan();
                break;

            case 'list':
                $this->list($folder);
                break;

            case 'plan':
                $this->plan($folder);
                break;

            case 'move':
                $this->batch('move', 'moves', 'upload');
                break;

            case 'upload':
                $this->upload($folder);
                break;

            case 'delete':
                $this->batch('delete', 'deletes', 'finish');
                break;

            case 'finish':
                $this->finish();
                break;

            default:
                throw new \RuntimeException('Unknown phase '.$this->state['phase']);
        }
    }

    /**
     * Calculates the hash of all new and changed files.
     */
    private function scan(): void
    {
        $files = $this->scanner->scan();

        if (!isset($files['composer.json'])) {
            throw new \RuntimeException('composer.json not found, the backup was not changed');
        }

        $known = $this->states->read('hashes');
        $hashes = [];
        $complete = true;

        foreach ($files as $path => [$size, $mtime]) {
            $path = (string) $path;

            if (isset($known[$path]) && $known[$path][0] === $size && $known[$path][1] === $mtime) {
                $hashes[$path] = $known[$path];
            } elseif ($this->isOver()) {
                $complete = false;
            } elseif (null !== ($hash = ContentHash::ofFile($this->scanner->getAbsolutePath($path)))) {
                $hashes[$path] = [$size, $mtime, $hash];
            } else {
                $this->skip($path, 'not readable');
            }
        }

        $this->states->write('hashes', $hashes);

        if ($complete) {
            $this->states->delete('remote');
            $this->save(['phase' => 'list', 'cursor' => null]);
        }
    }

    /**
     * Fetches the list of all files in the backup folder.
     */
    private function list(string $folder): void
    {
        $result = $this->dropbox->listFolder($folder, $this->state['cursor'] ?? null);
        $remote = null === ($this->state['cursor'] ?? null) ? [] : $this->states->read('remote');
        $length = \strlen($folder) + 1;

        foreach ($result['entries'] as $entry) {
            if ('file' !== $entry['.tag']) {
                continue;
            }

            // Only the last part of path_display is guaranteed to have the correct case
            $remote[substr($entry['path_display'], $length)] = $entry['content_hash'] ?? '';
        }

        $this->states->write('remote', $remote);
        $this->save($result['has_more'] ? ['cursor' => $result['cursor']] : ['phase' => 'plan', 'cursor' => null]);
    }

    private function plan(string $folder): void
    {
        $plan = SyncPlan::create($this->states->read('hashes'), $this->states->read('remote'), $folder, $this->state['started']);

        foreach ($plan->conflicts as $path) {
            $this->skip($path, 'another file has the same name in different case');
        }

        $this->states->write('plan', ['uploads' => $plan->uploads, 'moves' => $plan->moves, 'deletes' => $plan->deletes]);
        $this->states->delete('remote');

        $this->save([
            'phase' => 'move',
            'position' => 0,
            'files' => \count($plan->uploads),
            'bytes' => $plan->bytes,
            'filesDone' => 0,
            'bytesDone' => 0,
        ]);
    }

    /**
     * Moves or deletes many files with a single request.
     */
    private function batch(string $kind, string $key, string $nextPhase): void
    {
        if ($job = $this->state['job'] ?? null) {
            if (!$this->dropbox->checkJob($kind, $job)) {
                sleep(1);

                return;
            }

            $this->save(['job' => null, 'position' => $this->state['position'] + 500]);
        }

        $entries = \array_slice($this->states->read('plan')[$key] ?? [], $this->state['position'], 500);

        if (!$entries) {
            $this->save(['phase' => $nextPhase, 'position' => 0]);

            return;
        }

        $job = 'move' === $kind ? $this->dropbox->moveBatch($entries) : $this->dropbox->deleteBatch($entries);

        $this->save(null === $job ? ['position' => $this->state['position'] + 500] : ['job' => $job]);
    }

    private function upload(string $folder): void
    {
        $queue = $this->states->read('plan')['uploads'] ?? [];
        $uploads = [];
        $count = \count($queue);

        while ($this->state['position'] < $count && !$this->isOver()) {
            if ($queue[$this->state['position']][1] > self::CHUNK) {
                $this->commit($uploads, $folder);
                $uploads = [];
                $this->uploadLarge($queue[$this->state['position']], $folder);
                continue;
            }

            $contents = [];
            $bytes = 0;

            // The files are read right before the upload, they may have changed since the scan
            for ($i = $this->state['position']; $i < $count && \count($contents) < self::PARALLEL_FILES && $bytes < self::PARALLEL_BYTES; ++$i) {
                if ($queue[$i][1] > self::CHUNK) {
                    break;
                }

                $content = @file_get_contents($this->scanner->getAbsolutePath($queue[$i][0]));

                if (false === $content) {
                    // Deleted in the meantime
                    ++$this->state['filesDone'];
                    $this->state['bytesDone'] += $queue[$i][1];
                } else {
                    $contents[$i] = $content;
                    $bytes += \strlen($content);
                }
            }

            $next = $i;
            $failed = null;

            foreach ($this->dropbox->startUploads($contents) as $i => $session) {
                if ($session instanceof DropboxException) {
                    $failed = $session;
                    continue;
                }

                $uploads[$i] = ['session' => $session, 'size' => \strlen($contents[$i]), 'path' => $queue[$i][0], 'mtime' => $queue[$i][2], 'planned' => $queue[$i][1]];
            }

            if (null !== $failed) {
                // Repeat the whole group later, files already uploaded are simply replaced
                throw $failed;
            }

            // Not saved before the files are visible in the Dropbox
            $this->state['position'] = $next;

            if (\count($uploads) >= self::COMMIT_FILES) {
                $this->commit($uploads, $folder);
                $uploads = [];
            }
        }

        $this->commit($uploads, $folder);

        if ($this->state['position'] >= $count) {
            $this->save(['phase' => 'delete', 'position' => 0]);
        }
    }

    private function commit(array $uploads, string $folder): void
    {
        $retry = $uploads;

        for ($attempt = 0; $retry; ++$attempt) {
            $open = $retry;
            $retry = [];
            $commits = [];

            foreach ($open as $key => $upload) {
                $commits[$key] = ['path' => $folder.'/aktuell/'.$upload['path']] + $upload;
            }

            foreach ($this->dropbox->finishUploads($commits) as $key => $result) {
                if ($result instanceof DropboxException) {
                    if (DropboxException::TEMPORARY === $result->getType() && $attempt < 5) {
                        $retry[$key] = $open[$key];
                        continue;
                    }

                    if (DropboxException::REJECTED !== $result->getType()) {
                        throw $result;
                    }

                    $badName = (bool) preg_match('/malformed_path|disallowed_name/', (string) json_encode($result->getError()));
                    $this->skip($open[$key]['path'], $badName ? 'file name not allowed by Dropbox' : $result->getMessage());
                }

                ++$this->state['filesDone'];
                $this->state['bytesDone'] += $open[$key]['planned'];
            }

            if ($retry) {
                sleep(1 + $attempt);
            }
        }

        $this->save(['attempts' => 0]);
    }

    private function uploadLarge(array $item, string $folder): void
    {
        [$path, $size, $mtime] = $item;
        $file = $this->scanner->getAbsolutePath($path);
        $large = $this->state['large'] ?? null;
        clearstatcache(true, $file);

        // Skip files that were changed or deleted during the upload, the next backup gets them
        if (@filesize($file) !== $size || @filemtime($file) !== $mtime || false === ($handle = @fopen($file, 'r'))) {
            $this->state['bytesDone'] += $size - ($large['offset'] ?? 0);
            $this->save(['large' => null, 'position' => $this->state['position'] + 1, 'filesDone' => $this->state['filesDone'] + 1]);

            return;
        }

        try {
            while ($large ? $large['offset'] < $size : true) {
                $offset = $large['offset'] ?? 0;
                fseek($handle, $offset);
                $chunk = (string) stream_get_contents($handle, self::CHUNK);

                if ('' === $chunk) {
                    throw new DropboxException(DropboxException::TEMPORARY, 'Cannot read '.$path);
                }

                if ($large) {
                    $this->dropbox->appendUpload($large['session'], $offset, $chunk, $offset + \strlen($chunk) >= $size);
                } else {
                    $large = ['session' => $this->dropbox->startUpload($chunk)];
                }

                $large['offset'] = $offset + \strlen($chunk);
                $this->save(['large' => $large, 'attempts' => 0, 'bytesDone' => $this->state['bytesDone'] + \strlen($chunk)]);

                if ($this->isOver() && $large['offset'] < $size) {
                    return;
                }
            }
        } catch (DropboxException $exception) {
            if (DropboxException::REJECTED !== $exception->getType() || !$large) {
                throw $exception;
            }

            // Dropbox knows best how much of the file has arrived
            $correct = $this->findCorrectOffset($exception->getError());

            if (null !== $correct && $correct !== $large['offset'] && $correct <= $size) {
                $this->save(['bytesDone' => $this->state['bytesDone'] + $correct - $large['offset'], 'large' => ['offset' => $correct] + $large]);

                return;
            }

            // The upload has expired, start again
            if (($this->state['attempts'] ?? 0) < 3) {
                $this->save(['bytesDone' => $this->state['bytesDone'] - $large['offset'], 'large' => null, 'attempts' => ($this->state['attempts'] ?? 0) + 1]);

                return;
            }

            throw $exception;
        } finally {
            fclose($handle);
        }

        $this->commit([['session' => $large['session'], 'size' => $size, 'path' => $path, 'mtime' => $mtime, 'planned' => 0]], $folder);
        $this->save(['large' => null, 'position' => $this->state['position'] + 1]);
    }

    private function findCorrectOffset(array $error): ?int
    {
        foreach ($error as $key => $value) {
            if ('correct_offset' === $key) {
                return (int) $value;
            }

            if (\is_array($value) && null !== ($offset = $this->findCorrectOffset($value))) {
                return $offset;
            }
        }

        return null;
    }

    private function finish(): void
    {
        $files = $this->state['files'];
        $skipped = $this->state['skipped'] ?? [];

        $this->states->delete('plan');
        $this->state = ['phase' => 'idle', 'last' => time(), 'files' => $files, 'bytes' => $this->state['bytes'], 'skipped' => $skipped, 'error' => null];
        $this->states->write('state', $this->state);

        $this->log('info', sprintf('Dropbox backup finished: %d new or changed files', $files), 'CRON');

        if ($skipped) {
            $this->log('error', 'Dropbox backup without these files: '.implode(', ', \array_slice($skipped, 0, 20)), 'ERROR');
        }

        if (null !== $this->alerts) {
            $this->alerts->resolve(AlertMailer::DROPBOX);
        }

        // A new database dump was created in the meantime
        if ($this->states->read('again')) {
            $this->states->delete('again');
            $this->start();
            $this->state = $this->getStatus();
        }
    }

    private function handle(DropboxException $exception): void
    {
        $attempts = ($this->state['attempts'] ?? 0) + 1;

        if (DropboxException::TEMPORARY !== $exception->getType() || $attempts > self::MAX_ATTEMPTS) {
            $this->fail($exception->getMessage(), $exception->getType());

            return;
        }

        // The position was not saved, so continue with the last finished group
        $this->state = $this->states->read('state');
        $this->save(['attempts' => $attempts, 'wait' => time() + max($exception->getRetryAfter(), min(900, 2 ** $attempts))]);
    }

    private function fail(string $message, string $type = 'other'): void
    {
        try {
            $this->reset();
            $this->states->write('state', ['phase' => 'failed', 'error' => $message, 'errorType' => $type] + $this->getSummary($this->state));
        } catch (\Throwable $exception) {
            // Not writable, at least the log entry remains
        }

        $this->log('error', 'Dropbox backup failed: '.$message, 'ERROR');

        if (null !== $this->alerts) {
            $this->alerts->report(AlertMailer::DROPBOX, $message, $type);
        }
    }

    /**
     * The time of the last successful backup survives everything else.
     */
    private function getSummary(?array $state = null): array
    {
        return ['last' => ($state ?? $this->getStatus())['last'] ?? null];
    }

    private function skip(string $path, string $reason): void
    {
        $entry = $path.' ('.$reason.')';

        if (!\in_array($entry, $this->state['skipped'] ?? [], true)) {
            $this->state['skipped'][] = $entry;
        }
    }

    private function save(array $changes): void
    {
        $this->state = $changes + $this->state;
        $this->states->write('state', $this->state);
    }

    private function isOver(): bool
    {
        return microtime(true) >= $this->deadline;
    }

    private function log(string $level, string $message, string $action): void
    {
        if (null !== $this->logger) {
            $this->logger->log($level, $message, ['contao' => new ContaoContext(__CLASS__, $action)]);
        }
    }
}

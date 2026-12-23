<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Storage;

/**
 * Remembers the progress between two requests. Losing these files is harmless,
 * the next run compares everything with the Dropbox again.
 */
class StateStore
{
    private string $folder;

    /** @var resource|null */
    private $lock;

    public function __construct(string $projectDir)
    {
        $this->folder = $projectDir.'/var/auto-backup';
    }

    public function read(string $name): array
    {
        $data = json_decode((string) @file_get_contents($this->folder.'/'.$name.'.json'), true);

        return \is_array($data) ? $data : [];
    }

    public function write(string $name, array $data): void
    {
        $this->createFolder();
        $file = $this->folder.'/'.$name.'.json';
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        // Never leave a half written file behind
        if (false === @file_put_contents($file.'.tmp', $json) || !@rename($file.'.tmp', $file)) {
            throw new \RuntimeException('Cannot write to '.$this->folder);
        }
    }

    public function delete(string $name): void
    {
        @unlink($this->folder.'/'.$name.'.json');
    }

    public function lock(): bool
    {
        $this->createFolder();

        if (!$this->lock = @fopen($this->folder.'/lock', 'c') ?: null) {
            throw new \RuntimeException('Cannot write to '.$this->folder);
        }

        if (flock($this->lock, LOCK_EX | LOCK_NB)) {
            return true;
        }

        $this->unlock();

        return false;
    }

    public function unlock(): void
    {
        if (null !== $this->lock) {
            fclose($this->lock);
            $this->lock = null;
        }
    }

    private function createFolder(): void
    {
        self::createPrivateFolder($this->folder);
    }

    /**
     * Other users of the same server must not see which files the website has.
     */
    public static function createPrivateFolder(string $folder): void
    {
        if (!is_dir($folder)) {
            @mkdir($folder, 0770, true);
        }

        $permissions = (int) @fileperms($folder);

        if ($permissions & 0007) {
            @chmod($folder, $permissions & 0770);
        }
    }
}

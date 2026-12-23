<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Sync;

/**
 * Finds everything that Contao cannot restore by itself.
 */
class FileScanner
{
    private const FOLDERS = ['files', 'templates', 'contao', 'src', 'config', 'system/config', 'var/backups'];

    private const FILES = ['composer.json', 'composer.lock', '.env', '.env.local'];

    private const IGNORE = ['.DS_Store', 'Thumbs.db', 'desktop.ini'];

    private string $projectDir;

    public function __construct(string $projectDir)
    {
        $this->projectDir = $projectDir;
    }

    public function getAbsolutePath(string $path): string
    {
        return $this->projectDir.'/'.$path;
    }

    /**
     * @return array<string, array{int, int}> Size and modification time by relative path
     */
    public function scan(): array
    {
        $files = [];

        foreach (self::FILES as $path) {
            if (is_file($this->projectDir.'/'.$path)) {
                $files[$path] = [(int) filesize($this->projectDir.'/'.$path), (int) filemtime($this->projectDir.'/'.$path)];
            }
        }

        foreach (self::FOLDERS as $folder) {
            if (!is_dir($this->projectDir.'/'.$folder)) {
                continue;
            }

            // Links are not followed, they may point to anywhere on the server
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->projectDir.'/'.$folder, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );

            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->isLink() || !$file->isFile() || \in_array($file->getFilename(), self::IGNORE, true)) {
                    continue;
                }

                $files[substr($file->getPathname(), \strlen($this->projectDir) + 1)] = [(int) $file->getSize(), (int) $file->getMTime()];
            }
        }

        return $files;
    }
}

<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Dropbox;

/**
 * @see https://www.dropbox.com/developers/reference/content-hash
 */
class ContentHash
{
    private const BLOCK = 4194304;

    public static function ofString(string $content): string
    {
        $hashes = '';

        for ($offset = 0, $length = \strlen($content); $offset < $length; $offset += self::BLOCK) {
            $hashes .= hash('sha256', substr($content, $offset, self::BLOCK), true);
        }

        return hash('sha256', $hashes);
    }

    /**
     * Returns null if the file cannot be read.
     */
    public static function ofFile(string $path): ?string
    {
        if (false === ($handle = @fopen($path, 'r'))) {
            return null;
        }

        $hashes = '';

        while ('' !== ($block = (string) stream_get_contents($handle, self::BLOCK))) {
            $hashes .= hash('sha256', $block, true);
        }

        fclose($handle);

        return hash('sha256', $hashes);
    }
}

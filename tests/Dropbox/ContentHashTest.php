<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Tests\Dropbox;

use PHPUnit\Framework\TestCase;
use ThinkDigital\ContaoAutoBackup\Dropbox\ContentHash;

class ContentHashTest extends TestCase
{
    public function testEmptyContentMatchesTheDropboxDocumentation(): void
    {
        $this->assertSame('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', ContentHash::ofString(''));
    }

    public function testFileAndStringResultInTheSameHash(): void
    {
        $content = str_repeat('contao', 1000000);
        $file = (string) tempnam(sys_get_temp_dir(), 'hash');
        file_put_contents($file, $content);

        $expected = hash('sha256', hash('sha256', substr($content, 0, 4194304), true).hash('sha256', substr($content, 4194304), true));

        $this->assertSame($expected, ContentHash::ofString($content));
        $this->assertSame($expected, ContentHash::ofFile($file));
        unlink($file);
        $this->assertNull(ContentHash::ofFile($file));
    }
}

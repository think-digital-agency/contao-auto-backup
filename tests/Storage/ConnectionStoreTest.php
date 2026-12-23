<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Tests\Storage;

use Doctrine\DBAL\Connection as Database;
use PHPUnit\Framework\TestCase;
use ThinkDigital\ContaoAutoBackup\Storage\Connection;
use ThinkDigital\ContaoAutoBackup\Storage\ConnectionStore;

class ConnectionStoreTest extends TestCase
{
    private ?array $row = null;

    public function testTokenIsEncryptedAndCanBeRead(): void
    {
        $store = $this->createStore('secret', '/var/www/a');
        $store->save(new Connection('', 'refresh-token', 'a@example.org', 'example.org'));

        $this->assertStringNotContainsString('refresh-token', (string) base64_decode($this->row['token'], true));
        $this->assertSame('refresh-token', $store->get()->token);
        $this->assertFalse($store->isForeign());
    }

    public function testCopiesOfTheWebsiteCannotUseTheConnection(): void
    {
        $this->createStore('secret', '/var/www/a')->save(new Connection('', 'refresh-token', '', 'example.org'));

        foreach ([['secret', '/var/www/staging'], ['other', '/var/www/a']] as [$secret, $dir]) {
            $store = $this->createStore($secret, $dir);
            $this->assertNull($store->get());
            $this->assertTrue($store->isForeign());
        }
    }

    public function testDeploymentsStayConnected(): void
    {
        $this->createStore('secret', '/var/www/releases/1')->save(new Connection('', 'refresh-token', '', 'example.org'));

        $this->assertNotNull($this->createStore('secret', '/var/www/releases/2')->get());
    }

    public function testRefusesToWorkWithoutSecret(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->createStore('', '/var/www/a')->save(new Connection('', 'refresh-token', '', 'example.org'));
    }

    public function testMissingTableIsNoError(): void
    {
        $database = $this->createMock(Database::class);
        $database->method('fetchAssociative')->willThrowException(new \RuntimeException('no such table'));
        $database->method('fetchOne')->willThrowException(new \RuntimeException('no such table'));
        $store = new ConnectionStore($database, 'secret', '/var/www/a');

        $this->assertNull($store->get());
        $this->assertFalse($store->isForeign());
        $this->assertFalse($store->isInstalled());
    }

    private function createStore(string $secret, string $dir): ConnectionStore
    {
        $database = $this->createMock(Database::class);
        $database->method('fetchAssociative')->willReturnCallback(fn () => $this->row ?? false);
        $database->method('insert')->willReturnCallback(function (string $table, array $data): int {
            $this->row = $data;

            return 1;
        });

        return new ConnectionStore($database, $secret, $dir);
    }
}

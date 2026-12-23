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

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/auto-backup-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
    }

    public function testTokenIsEncryptedAndCanBeRead(): void
    {
        $store = $this->createStore('secret', $this->root.'/a');
        $store->save(new Connection('', 'refresh-token', 'a@example.org', 'example.org'));

        $this->assertStringNotContainsString('refresh-token', (string) base64_decode($this->row['token'], true));
        $this->assertSame('refresh-token', $store->get()->token);
        $this->assertFalse($store->isForeign());
    }

    public function testCopiesOfTheWebsiteCannotUseTheConnection(): void
    {
        $this->createStore('secret', $this->root.'/a')->save(new Connection('', 'refresh-token', '', 'example.org'));

        foreach ([['secret', $this->root.'/staging'], ['other', $this->root.'/a']] as [$secret, $dir]) {
            $store = $this->createStore($secret, $dir);
            $this->assertNull($store->get());
            $this->assertTrue($store->isForeign());
        }
    }

    public function testDeploymentsStayConnected(): void
    {
        $this->createStore('secret', $this->root.'/releases/1')->save(new Connection('', 'refresh-token', '', 'example.org'));

        $this->assertNotNull($this->createStore('secret', $this->root.'/releases/2')->get());
    }

    public function testRefusesToWorkWithoutSecret(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->createStore('', $this->root.'/a')->save(new Connection('', 'refresh-token', '', 'example.org'));
    }

    public function testMissingTableIsNoError(): void
    {
        $database = $this->createMock(Database::class);
        $database->method('fetchAssociative')->willThrowException(new \RuntimeException('no such table'));
        $database->method('fetchOne')->willThrowException(new \RuntimeException('no such table'));
        $store = new ConnectionStore($database, 'secret', $this->root.'/a');

        $this->assertNull($store->get());
        $this->assertFalse($store->isForeign());
        $this->assertFalse($store->isInstalled());
    }

    public function testBackupAloneDoesNotRevealTheToken(): void
    {
        $this->createStore('secret', $this->root.'/a')->save(new Connection('', 'refresh-token', '', 'example.org'));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->root.'/a/var/auto-backup/key')), -4));
        $this->assertSame(0, fileperms($this->root.'/a/var/auto-backup') & 0007);

        // Dump, application secret and path are known, the key file is not
        unlink($this->root.'/a/var/auto-backup/key');
        $store = $this->createStore('secret', $this->root.'/a');
        $this->assertNull($store->get());
        $this->assertTrue($store->isForeign());
    }

    public function testConnectionsOfVersion110AreUpgraded(): void
    {
        $dir = $this->root.'/a';
        $iv = random_bytes(12);
        $encrypted = openssl_encrypt('old-token', 'aes-256-gcm', hash_hmac('sha256', 'contao-auto-backup|'.$dir, 'secret', true), OPENSSL_RAW_DATA, $iv, $tag);
        $this->row = ['appKey' => '', 'token' => base64_encode($iv.$tag.$encrypted), 'account' => '', 'folder' => 'example.org'];

        $store = $this->createStore('secret', $dir);
        $this->assertSame('old-token', $store->get()->token);
        $store->upgrade();
        $this->assertStringStartsWith('v2:', $this->row['token']);
        $this->assertSame('old-token', $store->get()->token);
        $upgraded = $this->row['token'];
        $store->upgrade();
        $this->assertSame($upgraded, $this->row['token']);
    }

    private function createStore(string $secret, string $dir): ConnectionStore
    {
        $database = $this->createMock(Database::class);
        $database->method('fetchAssociative')->willReturnCallback(fn () => $this->row ?? false);
        $database->method('insert')->willReturnCallback(function (string $table, array $data): int {
            $this->row = $data;

            return 1;
        });

        $database->method('update')->willReturnCallback(function (string $table, array $data): int {
            $this->row = $data + $this->row;

            return 1;
        });

        return new ConnectionStore($database, $secret, $dir);
    }
}

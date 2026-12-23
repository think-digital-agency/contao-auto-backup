<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Storage;

use Doctrine\DBAL\Connection as Database;

/**
 * Keeps the Dropbox connection in the database. The token is encrypted with the
 * application secret, the installation path and a random key that only exists on
 * this server. A copy of the website, for example a staging system, can therefore
 * not overwrite the original backup, and a backup never contains everything that
 * is needed to decrypt the token.
 */
class ConnectionStore
{
    private const CIPHER = 'aes-256-gcm';

    /** Marks tokens that are encrypted with the key file, version 1.1.0 did not have one */
    private const PREFIX = 'v2:';

    private Database $database;

    private string $secret;

    private string $projectDir;

    public function __construct(Database $database, string $secret, string $projectDir)
    {
        $this->database = $database;
        $this->secret = $secret;

        // Every deployment has its own folder, but is still the same website
        $this->projectDir = (string) preg_replace('#/releases/[^/]+$#', '', $projectDir);
    }

    public function isInstalled(): bool
    {
        try {
            $this->database->fetchOne('SELECT COUNT(*) FROM tl_tda_auto_backup');
        } catch (\Throwable $exception) {
            return false;
        }

        return true;
    }

    public function get(): ?Connection
    {
        if (!$row = $this->getRow()) {
            return null;
        }

        if (null === ($token = $this->decrypt((string) $row['token']))) {
            return null;
        }

        return new Connection($row['appKey'], $token, $row['account'], $row['folder']);
    }

    /**
     * There is a connection, but it belongs to another installation or the secret was changed.
     */
    public function isForeign(): bool
    {
        $row = $this->getRow();

        return $row && null === $this->decrypt((string) $row['token']);
    }

    /**
     * Returns null if no address was entered yet and an empty string if alerts are turned off.
     */
    public function getAlertEmail(): ?string
    {
        return $this->getRow()['email'] ?? null;
    }

    public function setAlertEmail(string $email): void
    {
        $this->database->update('tl_tda_auto_backup', ['email' => $email], ['id' => 1]);
    }

    public function getLanguage(): string
    {
        return $this->getRow()['language'] ?? '';
    }

    public function getFolder(): string
    {
        return $this->getRow()['folder'] ?? '';
    }

    public function save(Connection $connection, ?string $email = null, string $language = ''): void
    {
        if ('' === $this->secret) {
            throw new \RuntimeException('The application secret (APP_SECRET) is empty');
        }

        // A new key for every connection, so older database dumps become useless
        $token = $this->encrypt($connection->token, $this->createServerKey());

        $this->database->executeStatement('DELETE FROM tl_tda_auto_backup');
        $this->database->insert('tl_tda_auto_backup', [
            'id' => 1,
            'tstamp' => time(),
            'appKey' => $connection->appKey,
            'token' => $token,
            'account' => $connection->account,
            'folder' => $connection->folder,
            'email' => $email,
            'language' => $language,
        ]);
    }

    public function remove(): void
    {
        $this->database->executeStatement('DELETE FROM tl_tda_auto_backup');
        @unlink($this->getKeyFile());
    }

    /**
     * Encrypts a token of version 1.1.0 again, this time with the key file.
     */
    public function upgrade(): void
    {
        $value = (string) ($this->getRow()['token'] ?? '');

        if ('' === $value || 0 === strpos($value, self::PREFIX) || null === ($token = $this->decrypt($value))) {
            return;
        }

        $this->database->update('tl_tda_auto_backup', ['token' => $this->encrypt($token, $this->createServerKey())], ['id' => 1]);
    }

    /**
     * Differs for every copy of the website.
     */
    public function getInstallationId(): string
    {
        return hash('sha256', $this->projectDir);
    }

    private function getRow(): ?array
    {
        try {
            return $this->database->fetchAssociative('SELECT * FROM tl_tda_auto_backup WHERE id=1') ?: null;
        } catch (\Throwable $exception) {
            // The table does not exist before the database has been updated
            return null;
        }
    }

    private function encrypt(string $value, string $serverKey): string
    {
        $iv = random_bytes(12);
        $encrypted = openssl_encrypt($value, self::CIPHER, $this->getKey($serverKey), OPENSSL_RAW_DATA, $iv, $tag);

        if (false === $encrypted) {
            throw new \RuntimeException('Encryption failed');
        }

        return self::PREFIX.base64_encode($iv.$tag.$encrypted);
    }

    private function decrypt(string $value): ?string
    {
        $serverKey = '';

        if (0 === strpos($value, self::PREFIX)) {
            $value = substr($value, \strlen(self::PREFIX));
            $serverKey = (string) @file_get_contents($this->getKeyFile());

            if ('' === $serverKey) {
                return null;
            }
        }

        $raw = (string) base64_decode($value, true);

        if (\strlen($raw) < 29) {
            return null;
        }

        $decrypted = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->getKey($serverKey), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return false === $decrypted ? null : $decrypted;
    }

    private function getKey(string $serverKey): string
    {
        return hash_hmac('sha256', 'contao-auto-backup|'.$this->projectDir.('' === $serverKey ? '' : '|'.$serverKey), $this->secret, true);
    }

    /**
     * This folder is neither part of the database dumps nor of the Dropbox backup.
     */
    private function getKeyFile(): string
    {
        return $this->projectDir.'/var/auto-backup/key';
    }

    private function createServerKey(): string
    {
        $file = $this->getKeyFile();
        $key = bin2hex(random_bytes(32));
        StateStore::createPrivateFolder(\dirname($file));

        if (false === @file_put_contents($file.'.tmp', $key) || !@chmod($file.'.tmp', 0600) || !@rename($file.'.tmp', $file)) {
            throw new \RuntimeException('Cannot write to '.\dirname($file));
        }

        return $key;
    }
}

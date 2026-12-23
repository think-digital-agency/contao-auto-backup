<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Storage;

use Doctrine\DBAL\Connection as Database;

/**
 * Keeps the Dropbox connection in the database. The token is encrypted with the
 * application secret and the installation path. A copy of the website, for
 * example a staging system, can therefore not overwrite the original backup.
 */
class ConnectionStore
{
    private const CIPHER = 'aes-256-gcm';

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

        $this->remove();
        $this->database->insert('tl_tda_auto_backup', [
            'id' => 1,
            'tstamp' => time(),
            'appKey' => $connection->appKey,
            'token' => $this->encrypt($connection->token),
            'account' => $connection->account,
            'folder' => $connection->folder,
            'email' => $email,
            'language' => $language,
        ]);
    }

    public function remove(): void
    {
        $this->database->executeStatement('DELETE FROM tl_tda_auto_backup');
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

    private function encrypt(string $value): string
    {
        $iv = random_bytes(12);
        $encrypted = openssl_encrypt($value, self::CIPHER, $this->getKey(), OPENSSL_RAW_DATA, $iv, $tag);

        if (false === $encrypted) {
            throw new \RuntimeException('Encryption failed');
        }

        return base64_encode($iv.$tag.$encrypted);
    }

    private function decrypt(string $value): ?string
    {
        $raw = (string) base64_decode($value, true);

        if (\strlen($raw) < 29) {
            return null;
        }

        $decrypted = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->getKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return false === $decrypted ? null : $decrypted;
    }

    private function getKey(): string
    {
        return hash_hmac('sha256', 'contao-auto-backup|'.$this->projectDir, $this->secret, true);
    }
}

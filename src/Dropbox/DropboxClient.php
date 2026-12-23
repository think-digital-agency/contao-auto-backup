<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Dropbox;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Uses OAuth with PKCE, so the app secret is neither needed nor shipped.
 * The scopes do not include reading file contents.
 */
class DropboxClient
{
    private const SCOPES = 'account_info.read files.metadata.read files.content.write';

    private string $defaultAppKey;

    private string $webUrl;

    private string $apiUrl;

    private string $contentUrl;

    private HttpClientInterface $http;

    private string $appKey = '';

    private string $refreshToken = '';

    private string $accessToken = '';

    private int $expires = 0;

    public function __construct(string $defaultAppKey, string $webUrl, string $apiUrl, string $contentUrl, ?HttpClientInterface $http = null)
    {
        $this->defaultAppKey = $defaultAppKey;
        $this->webUrl = $webUrl;
        $this->apiUrl = $apiUrl;
        $this->contentUrl = $contentUrl;
        $this->http = $http ?? HttpClient::create(['timeout' => 25, 'max_duration' => 120, 'max_redirects' => 0]);
    }

    public function hasDefaultAppKey(): bool
    {
        return '' !== $this->defaultAppKey;
    }

    public function authenticate(string $appKey, string $refreshToken): void
    {
        $this->appKey = $appKey ?: $this->defaultAppKey;
        $this->refreshToken = $refreshToken;
        $this->accessToken = '';
        $this->expires = 0;
    }

    public static function createVerifier(): string
    {
        return bin2hex(random_bytes(32));
    }

    public function getAuthorizeUrl(string $appKey, string $verifier): string
    {
        return $this->webUrl.'/oauth2/authorize?'.http_build_query([
            'client_id' => $appKey ?: $this->defaultAppKey,
            'response_type' => 'code',
            'token_access_type' => 'offline',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'scope' => self::SCOPES,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges the code for a refresh token and uses it from now on.
     */
    public function redeemCode(string $appKey, string $code, string $verifier): string
    {
        $this->authenticate($appKey, '');

        $data = $this->requestToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
        ]);

        if (empty($data['refresh_token'])) {
            throw new DropboxException(DropboxException::AUTH, 'Dropbox did not return a refresh token');
        }

        return $this->refreshToken = $data['refresh_token'];
    }

    public function getAccountLabel(): string
    {
        $account = $this->rpc('users/get_current_account', null);

        return (string) ($account['email'] ?? $account['name']['display_name'] ?? '');
    }

    public function revoke(): void
    {
        $this->rpc('auth/token/revoke', null);
    }

    public function exists(string $path): bool
    {
        try {
            $this->rpc('files/get_metadata', ['path' => $path]);
        } catch (DropboxException $exception) {
            if ('not_found' === ($exception->getError()['path']['.tag'] ?? null)) {
                return false;
            }

            throw $exception;
        }

        return true;
    }

    /**
     * @return array{entries: array, cursor: string, has_more: bool}
     */
    public function listFolder(string $path, ?string $cursor = null): array
    {
        if (null !== $cursor) {
            return $this->rpc('files/list_folder/continue', ['cursor' => $cursor]);
        }

        try {
            return $this->rpc('files/list_folder', ['path' => $path, 'recursive' => true, 'limit' => 2000]);
        } catch (DropboxException $exception) {
            if ('not_found' === ($exception->getError()['path']['.tag'] ?? null)) {
                return ['entries' => [], 'cursor' => '', 'has_more' => false];
            }

            throw $exception;
        }
    }

    /**
     * Starts a job and returns its ID, or null if it is already complete.
     *
     * @param array<array{from_path: string, to_path: string}> $entries
     */
    public function moveBatch(array $entries): ?string
    {
        return $this->startJob('files/move_batch_v2', ['entries' => $entries, 'autorename' => true]);
    }

    /**
     * @param array<string> $paths
     */
    public function deleteBatch(array $paths): ?string
    {
        return $this->startJob('files/delete_batch', [
            'entries' => array_map(static fn (string $path): array => ['path' => $path], $paths),
        ]);
    }

    /**
     * @return bool True if the job is complete
     */
    public function checkJob(string $kind, string $jobId): bool
    {
        $route = 'move' === $kind ? 'files/move_batch/check_v2' : 'files/delete_batch/check';
        $result = $this->rpc($route, ['async_job_id' => $jobId]);

        if ('in_progress' === ($result['.tag'] ?? null)) {
            return false;
        }

        if ('failed' === ($result['.tag'] ?? null)) {
            throw new DropboxException(DropboxException::TEMPORARY, 'Dropbox job failed: '.json_encode($result), 60);
        }

        $this->assertEntries($result['entries'] ?? []);

        return true;
    }

    /**
     * Uploads small files in parallel. They become visible with finishUploads().
     *
     * @param array<string> $contents
     *
     * @return array<string|DropboxException> Session ID or error per key
     */
    public function startUploads(array $contents): array
    {
        $token = $this->getAccessToken();
        $responses = [];
        $results = [];

        foreach ($contents as $key => $content) {
            $responses[$key] = $this->sendContent($token, 'files/upload_session/start', [
                'close' => true,
                'content_hash' => ContentHash::ofString($content),
            ], $content);
        }

        foreach ($responses as $key => $response) {
            try {
                $results[$key] = $this->parse($response)['session_id'];
            } catch (DropboxException $exception) {
                $results[$key] = $exception;
            }
        }

        return $results;
    }

    public function startUpload(string $chunk): string
    {
        return $this->content('files/upload_session/start', ['content_hash' => ContentHash::ofString($chunk)], $chunk)['session_id'];
    }

    public function appendUpload(string $sessionId, int $offset, string $chunk, bool $close): void
    {
        $this->content('files/upload_session/append_v2', [
            'cursor' => ['session_id' => $sessionId, 'offset' => $offset],
            'close' => $close,
            'content_hash' => ContentHash::ofString($chunk),
        ], $chunk);
    }

    /**
     * @param array<array{session: string, size: int, path: string, mtime: int}> $uploads
     *
     * @return array<true|DropboxException> Result per key
     */
    public function finishUploads(array $uploads): array
    {
        if (!$uploads) {
            return [];
        }

        $entries = [];

        foreach ($uploads as $upload) {
            $entries[] = [
                'cursor' => ['session_id' => $upload['session'], 'offset' => $upload['size']],
                'commit' => [
                    'path' => $upload['path'],
                    'mode' => 'overwrite',
                    'mute' => true,
                    'client_modified' => gmdate('Y-m-d\TH:i:s\Z', max(0, $upload['mtime'])),
                ],
            ];
        }

        $response = $this->rpc('files/upload_session/finish_batch_v2', ['entries' => $entries]);
        $results = [];

        foreach (array_keys($uploads) as $i => $key) {
            $entry = $response['entries'][$i] ?? [];
            $results[$key] = 'success' === ($entry['.tag'] ?? null) ? true : $this->createError($entry['failure'] ?? [], 'Upload failed');
        }

        return $results;
    }

    private function startJob(string $route, array $arguments): ?string
    {
        $result = $this->rpc($route, $arguments);

        if ('async_job_id' === ($result['.tag'] ?? null)) {
            return $result['async_job_id'];
        }

        $this->assertEntries($result['entries'] ?? []);

        return null;
    }

    /**
     * Files that are already gone do not matter, all other errors do.
     */
    private function assertEntries(array $entries): void
    {
        foreach ($entries as $entry) {
            if ('failure' === ($entry['.tag'] ?? null) && false === strpos((string) json_encode($entry), 'not_found')) {
                throw $this->createError($entry['failure'] ?? [], 'Moving or deleting failed');
            }
        }
    }

    private function rpc(string $route, ?array $arguments): array
    {
        return $this->withToken(fn (string $token): ResponseInterface => $this->http->request('POST', $this->apiUrl.'/2/'.$route, [
            'headers' => ['Authorization' => 'Bearer '.$token, 'Content-Type' => 'application/json'],
            'body' => json_encode($arguments, JSON_THROW_ON_ERROR),
        ]));
    }

    private function content(string $route, array $arguments, string $body): array
    {
        return $this->withToken(fn (string $token): ResponseInterface => $this->sendContent($token, $route, $arguments, $body));
    }

    private function sendContent(string $token, string $route, array $arguments, string $body): ResponseInterface
    {
        return $this->http->request('POST', $this->contentUrl.'/2/'.$route, [
            'headers' => [
                'Authorization' => 'Bearer '.$token,
                'Content-Type' => 'application/octet-stream',
                'Dropbox-API-Arg' => json_encode($arguments, JSON_THROW_ON_ERROR),
            ],
            'body' => $body,
        ]);
    }

    /**
     * @param \Closure(string): ResponseInterface $send
     */
    private function withToken(\Closure $send): array
    {
        try {
            return $this->parse($send($this->getAccessToken()));
        } catch (DropboxException $exception) {
            if (DropboxException::AUTH !== $exception->getType() || '' === $this->accessToken) {
                throw $exception;
            }
        }

        // The token may have expired in the meantime
        $this->accessToken = '';

        return $this->parse($send($this->getAccessToken()));
    }

    private function getAccessToken(): string
    {
        if ('' === $this->accessToken || $this->expires < time() + 300) {
            $this->requestToken(['grant_type' => 'refresh_token', 'refresh_token' => $this->refreshToken]);
        }

        return $this->accessToken;
    }

    private function requestToken(array $parameters): array
    {
        $this->accessToken = '';

        $data = $this->parse($this->http->request('POST', $this->apiUrl.'/oauth2/token', [
            'body' => $parameters + ['client_id' => $this->appKey],
        ]), true);

        $this->accessToken = (string) ($data['access_token'] ?? '');
        $this->expires = time() + (int) ($data['expires_in'] ?? 0);

        return $data;
    }

    private function parse(ResponseInterface $response, bool $tokenRequest = false): array
    {
        try {
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
            $headers = $response->getHeaders(false);
        } catch (ExceptionInterface $exception) {
            throw new DropboxException(DropboxException::TEMPORARY, 'Dropbox is not reachable: '.$exception->getMessage(), 0, [], $exception);
        }

        $data = json_decode($body, true);
        $data = \is_array($data) ? $data : [];

        if (200 === $status) {
            return $data;
        }

        $message = (string) ($data['error_summary'] ?? $data['error_description'] ?? substr($body, 0, 200));

        if (429 === $status || $status >= 500) {
            throw new DropboxException(DropboxException::TEMPORARY, sprintf('Dropbox replied with %d: %s', $status, $message), (int) ($headers['retry-after'][0] ?? 0));
        }

        if (401 === $status || $tokenRequest) {
            throw new DropboxException(DropboxException::AUTH, 'Dropbox denied access: '.$message, 0, \is_array($data['error'] ?? null) ? $data['error'] : []);
        }

        throw $this->createError(\is_array($data['error'] ?? null) ? $data['error'] : [], $message ?: 'Dropbox replied with '.$status);
    }

    private function createError(array $error, string $message): DropboxException
    {
        $json = (string) json_encode($error);

        if (false !== strpos($json, 'insufficient_space') || false !== strpos($json, 'insufficient_quota')) {
            return new DropboxException(DropboxException::SPACE, 'The Dropbox account is full', 0, $error);
        }

        if (preg_match('/too_many_write_operations|internal_error|content_hash_mismatch/', $json)) {
            return new DropboxException(DropboxException::TEMPORARY, $message.': '.$json, 5, $error);
        }

        return new DropboxException(DropboxException::REJECTED, $error ? $message.': '.$json : $message, 0, $error);
    }
}

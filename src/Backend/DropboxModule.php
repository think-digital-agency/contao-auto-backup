<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Backend;

use Contao\BackendUser;
use Contao\Config;
use Contao\CoreBundle\Exception\AccessDeniedException;
use Contao\CoreBundle\Exception\ResponseException;
use Contao\Date;
use Contao\Message;
use Contao\System;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use ThinkDigital\ContaoAutoBackup\Dropbox\DropboxClient;
use ThinkDigital\ContaoAutoBackup\Dropbox\DropboxException;
use ThinkDigital\ContaoAutoBackup\Storage\Connection;
use ThinkDigital\ContaoAutoBackup\Storage\ConnectionStore;
use ThinkDigital\ContaoAutoBackup\Sync\Synchronizer;

/**
 * Back end page "Dropbox backup".
 */
class DropboxModule
{
    private const VERIFIER = 'auto_backup_verifier';

    private ConnectionStore $connections;

    private DropboxClient $dropbox;

    private Synchronizer $synchronizer;

    private array $lang;

    public function __construct()
    {
        $container = System::getContainer();

        $this->connections = $container->get(ConnectionStore::class);
        $this->dropbox = $container->get(DropboxClient::class);
        $this->synchronizer = $container->get(Synchronizer::class);

        System::loadLanguageFile('auto_backup');
        $this->lang = $GLOBALS['TL_LANG']['auto_backup'];
    }

    public function generate(): string
    {
        // Whoever connects a Dropbox gets a copy of the whole website
        if (!BackendUser::getInstance()->isAdmin) {
            throw new AccessDeniedException('Only administrators can access the Dropbox backup.');
        }

        $container = System::getContainer();
        $request = $container->get('request_stack')->getCurrentRequest();

        if ($request->isMethod('POST')) {
            $this->handle($request);
        }

        $GLOBALS['TL_CSS'][] = 'bundles/contaoautobackup/backup.css';
        $GLOBALS['TL_JAVASCRIPT'][] = 'bundles/contaoautobackup/backup.js|static';

        $session = $request->getSession();

        if (!$session->has(self::VERIFIER)) {
            $session->set(self::VERIFIER, DropboxClient::createVerifier());
        }

        $connection = $this->connections->get();
        $status = $this->synchronizer->getStatus();

        return $container->get('twig')->render('@ContaoAutoBackup/dropbox.html.twig', [
            'lang' => $this->lang,
            'messages' => Message::generate(),
            'token' => $container->get('contao.csrf.token_manager')->getDefaultTokenValue(),
            'installed' => $this->connections->isInstalled(),
            'connection' => $connection,
            'foreign' => $this->connections->isForeign(),
            'hasAppKey' => $this->dropbox->hasDefaultAppKey(),
            'running' => $this->synchronizer->isRunning(),
            'progress' => $this->getProgress($status),
            'last' => empty($status['last']) ? null : Date::parse(Config::get('datimFormat'), $status['last']),
            'error' => 'failed' === ($status['phase'] ?? null) ? $this->getErrorText($status) : null,
            'skipped' => $status['skipped'] ?? [],
        ]);
    }

    private function handle(Request $request): void
    {
        $action = $request->request->get('action');

        if ('run' === $action) {
            // Do not block other back end tabs
            $request->getSession()->save();
            $this->synchronizer->run(6);

            throw new ResponseException(new JsonResponse(['running' => $this->synchronizer->isRunning(), 'progress' => $this->getProgress($this->synchronizer->getStatus())]));
        }

        $session = $request->getSession();
        $appKey = trim((string) $request->request->get('app_key'));

        try {
            if ('authorize' === $action) {
                throw new ResponseException(new RedirectResponse($this->dropbox->getAuthorizeUrl($appKey, $session->get(self::VERIFIER))));
            }

            if ('connect' === $action) {
                $this->connect($request, $appKey, trim((string) $request->request->get('code')), (string) $session->get(self::VERIFIER));
                $session->remove(self::VERIFIER);
                Message::addConfirmation($this->lang['connected_now']);
            } elseif ('start' === $action) {
                $this->synchronizer->start();
            } elseif ('disconnect' === $action) {
                $this->disconnect();
                Message::addConfirmation($this->lang['disconnected']);
            }
        } catch (DropboxException $exception) {
            Message::addError(DropboxException::AUTH === $exception->getType() ? $this->lang['code_invalid'] : htmlspecialchars($exception->getMessage()));
        } catch (\RuntimeException $exception) {
            if ($exception instanceof ResponseException) {
                throw $exception;
            }

            Message::addError(htmlspecialchars($exception->getMessage()));
        }

        throw new ResponseException(new RedirectResponse($request->getUri(), 303));
    }

    private function connect(Request $request, string $appKey, string $code, string $verifier): void
    {
        $token = $this->dropbox->redeemCode($appKey, $code, $verifier);
        $host = (string) preg_replace('/[^a-z0-9.-]+/', '-', preg_replace('/^www\./', '', strtolower($request->getHost())));
        $folder = $host;

        // Never write into the folder of another installation
        for ($i = 2; $this->dropbox->exists('/'.$folder); ++$i) {
            $folder = $host.'-'.$i;
        }

        $this->connections->save(new Connection($appKey, $token, $this->dropbox->getAccountLabel(), $folder));
        $this->synchronizer->reset();
        $this->synchronizer->start();
    }

    private function disconnect(): void
    {
        if ($connection = $this->connections->get()) {
            try {
                $this->dropbox->authenticate($connection->appKey, $connection->token);
                $this->dropbox->revoke();
            } catch (DropboxException $exception) {
                // Already revoked or not reachable, remove the connection anyway
            }
        }

        $this->connections->remove();
        $this->synchronizer->reset();
    }

    private function getProgress(array $status): array
    {
        $phase = $status['phase'] ?? 'idle';
        $files = (int) ($status['files'] ?? 0);
        $done = min($files, (int) ($status['filesDone'] ?? 0));
        $bytes = (int) ($status['bytes'] ?? 0);

        if ('upload' === $phase) {
            $percent = $bytes ? (int) floor(100 * min($bytes, (int) $status['bytesDone']) / $bytes) : 100;
            $text = sprintf($this->lang['uploading'], $done, $files, System::getReadableSize(min($bytes, (int) $status['bytesDone'])), System::getReadableSize($bytes));
        } else {
            $percent = \in_array($phase, ['delete', 'finish'], true) ? 100 : 0;
            $text = $this->lang[$percent ? 'finishing' : 'preparing'];
        }

        if (($status['wait'] ?? 0) > time()) {
            $text = $this->lang['waiting'];
        }

        return ['percent' => $percent, 'text' => $text];
    }

    private function getErrorText(array $status): string
    {
        return $this->lang['error_'.($status['errorType'] ?? '')] ?? sprintf($this->lang['error_other'], $status['error'] ?? '');
    }
}

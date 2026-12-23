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
use Contao\Validator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use ThinkDigital\ContaoAutoBackup\Cron\BackupCron;
use ThinkDigital\ContaoAutoBackup\Dropbox\DropboxClient;
use ThinkDigital\ContaoAutoBackup\Dropbox\DropboxException;
use ThinkDigital\ContaoAutoBackup\Notification\AlertMailer;
use ThinkDigital\ContaoAutoBackup\Storage\Connection;
use ThinkDigital\ContaoAutoBackup\Storage\ConnectionStore;
use ThinkDigital\ContaoAutoBackup\Storage\StateStore;
use ThinkDigital\ContaoAutoBackup\Sync\Synchronizer;

/**
 * Back end page "Auto Backup".
 */
class DropboxModule
{
    private const VERIFIER = 'auto_backup_verifier';

    private ConnectionStore $connections;

    private DropboxClient $dropbox;

    private Synchronizer $synchronizer;

    private StateStore $states;

    private AlertMailer $alerts;

    private array $lang;

    public function __construct()
    {
        $container = System::getContainer();

        $this->connections = $container->get(ConnectionStore::class);
        $this->dropbox = $container->get(DropboxClient::class);
        $this->synchronizer = $container->get(Synchronizer::class);
        $this->states = $container->get(StateStore::class);
        $this->alerts = $container->get(AlertMailer::class);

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

        try {
            $this->connections->upgrade();
        } catch (\RuntimeException $exception) {
            // The folder is not writable, the connection still works
        }

        $connection = $this->connections->get();
        $status = $this->synchronizer->getStatus();

        return $container->get('twig')->render('@ContaoAutoBackup/dropbox.html.twig', [
            'lang' => $this->lang,
            'messages' => Message::generate(),
            'token' => $container->get('contao.csrf.token_manager')->getDefaultTokenValue(),
            'installed' => $this->connections->isInstalled(),
            'connection' => $connection,
            'email' => $connection ? $this->alerts->getRecipient() : '',
            'notice' => $this->getNotice($connection, $status),
            'hasAppKey' => $this->dropbox->hasDefaultAppKey(),
            'running' => $this->synchronizer->isRunning(),
            'progress' => $this->getProgress($status),
            'last' => empty($status['last']) ? null : Date::parse(Config::get('datimFormat'), $status['last']),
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

        if (!$session->has(self::VERIFIER)) {
            $session->set(self::VERIFIER, DropboxClient::createVerifier());
        }

        try {
            if (!preg_match('/^[a-z0-9]{0,64}$/iD', $appKey)) {
                throw new \RuntimeException($this->lang['app_key_invalid']);
            }

            if ('authorize' === $action) {
                throw new ResponseException(new RedirectResponse($this->dropbox->getAuthorizeUrl($appKey, $session->get(self::VERIFIER))));
            }

            if ('connect' === $action) {
                $this->connect($request, $appKey, trim((string) $request->request->get('code')), (string) $session->get(self::VERIFIER));
                $session->remove(self::VERIFIER);
                Message::addConfirmation($this->lang['connected_now']);
            } elseif ('start' === $action) {
                $this->backup();
            } elseif ('email' === $action) {
                $this->saveEmail(trim((string) $request->request->get('email')));
            } elseif ('disconnect' === $action) {
                if ($this->disconnect()) {
                    Message::addConfirmation($this->lang['disconnected']);
                } else {
                    Message::addError($this->lang['disconnected_only_here']);
                }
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
        $account = $this->dropbox->getAccountLabel();
        $folder = $domain = (string) preg_replace('/[^a-z0-9.-]+/', '-', preg_replace('/^www\./', '', strtolower($request->getHost())));

        // Continue the previous backup if the same installation is connected again
        $installation = [$this->connections->getInstallationId(), $domain, $account, $appKey];
        $previous = $this->states->read('folder');

        if ($installation === ($previous['installation'] ?? null)) {
            $folder = $previous['folder'];
        } elseif ($this->dropbox->exists('/'.$folder)) {
            // Never write into the folder of another installation
            $folder .= '_'.date('Y-m-d_H-i-s');
        }

        $user = BackendUser::getInstance();

        $this->connections->save(new Connection($appKey, $token, $account, $folder), $this->connections->getAlertEmail() ?? ($user->email ?: null), (string) $user->language);
        $this->states->write('folder', ['installation' => $installation, 'folder' => $folder]);
        $this->synchronizer->reset();
        $this->alerts->reset();
        $this->backup();
    }

    /**
     * Includes the changes in the database since the last daily dump.
     */
    private function backup(): void
    {
        if (!System::getContainer()->get(BackupCron::class)->backup()) {
            Message::addError($this->lang['dump_failed']);
        }
    }

    private function saveEmail(string $email): void
    {
        if ('' !== $email && !Validator::isEmail($email)) {
            Message::addError($this->lang['email_invalid']);

            return;
        }

        $this->connections->setAlertEmail($email);

        if ('' === $email) {
            Message::addInfo($this->lang['email_off']);
        } elseif ($this->alerts->sendTest()) {
            Message::addConfirmation(sprintf($this->lang['email_saved'], htmlspecialchars($email)));
        } else {
            Message::addError($this->lang['email_failed']);
        }
    }

    /**
     * @return bool False if Dropbox could not be told to withdraw the access
     */
    private function disconnect(): bool
    {
        $revoked = true;

        if ($connection = $this->connections->get()) {
            try {
                $this->dropbox->authenticate($connection->appKey, $connection->token);
                $this->dropbox->revoke();
            } catch (DropboxException $exception) {
                // Remove the connection anyway
                $revoked = DropboxException::AUTH === $exception->getType();
            }
        }

        $this->connections->remove();
        $this->synchronizer->reset();
        $this->alerts->reset();

        return $revoked;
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

    /**
     * Always tells at the top of the page whether the backup works.
     *
     * @return array{type: string, text: string}
     */
    private function getNotice(?Connection $connection, array $status): array
    {
        if (!$this->connections->isInstalled()) {
            return ['type' => 'error', 'text' => $this->lang['update_database']];
        }

        if (null === $connection) {
            return $this->connections->isForeign() ? ['type' => 'error', 'text' => $this->lang['foreign']] : ['type' => 'info', 'text' => $this->lang['status_disconnected']];
        }

        if ('failed' === ($status['phase'] ?? null)) {
            return ['type' => 'error', 'text' => $this->getErrorText($status)];
        }

        if ($this->synchronizer->isOverdue()) {
            return ['type' => 'error', 'text' => $this->lang['status_overdue']];
        }

        if ($this->synchronizer->isRunning()) {
            return ['type' => 'info', 'text' => $this->lang['status_running']];
        }

        if (!empty($status['skipped'])) {
            return ['type' => 'info', 'text' => $this->lang['status_skipped']];
        }

        return ['type' => 'confirm', 'text' => $this->lang['status_connected']];
    }

    private function getErrorText(array $status): string
    {
        return $this->lang['error_'.($status['errorType'] ?? '')] ?? sprintf($this->lang['error_other'], $status['error'] ?? '');
    }
}

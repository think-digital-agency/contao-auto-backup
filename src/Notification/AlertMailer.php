<?php

declare(strict_types=1);

namespace ThinkDigital\ContaoAutoBackup\Notification;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Monolog\ContaoContext;
use Contao\StringUtil;
use Contao\System;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\RequestContext;
use ThinkDigital\ContaoAutoBackup\Storage\ConnectionStore;
use ThinkDigital\ContaoAutoBackup\Storage\StateStore;

/**
 * Sends one e-mail when backups stop working and one when they work again.
 */
class AlertMailer
{
    public const DATABASE = 'database';

    public const DROPBOX = 'dropbox';

    /** The website was copied or moved */
    public const PAUSED = 'paused';

    private ConnectionStore $connections;

    private StateStore $states;

    private ContaoFramework $framework;

    private RequestContext $context;

    private string $defaultLanguage;

    private ?MailerInterface $mailer;

    private ?LoggerInterface $logger;

    public function __construct(ConnectionStore $connections, StateStore $states, ContaoFramework $framework, RequestContext $context, string $defaultLanguage, ?MailerInterface $mailer = null, ?LoggerInterface $logger = null)
    {
        $this->connections = $connections;
        $this->states = $states;
        $this->framework = $framework;
        $this->context = $context;
        $this->defaultLanguage = $defaultLanguage;
        $this->mailer = $mailer;
        $this->logger = $logger;
    }

    /**
     * The address entered on the back end page or else the one of the Contao system settings.
     */
    public function getRecipient(): string
    {
        return $this->connections->getAlertEmail() ?? $this->getAdminEmail();
    }

    /**
     * @param string $type The type of a DropboxException
     */
    public function report(string $problem, string $message, string $type = ''): void
    {
        $this->guard(function () use ($problem, $message, $type): void {
            $problems = $this->states->read('alert');

            if (isset($problems[$problem])) {
                return;
            }

            $lang = $this->getLabels();
            $reason = self::PAUSED === $problem ? $lang['foreign'] : ($lang['error_'.$type] ?? $message);

            if ($this->send($lang['mail_failed_subject'], $lang['mail_'.$problem]."\n\n".$reason."\n\n".$lang['mail_failed_hint'])) {
                $this->states->write('alert', [$problem => time()] + $problems);
            }
        });
    }

    public function resolve(string $problem): void
    {
        $this->guard(function () use ($problem): void {
            $problems = $this->states->read('alert');

            if (!isset($problems[$problem])) {
                return;
            }

            unset($problems[$problem]);

            if ($problems) {
                $this->states->write('alert', $problems);

                return;
            }

            $lang = $this->getLabels();

            if ($this->send($lang['mail_works_subject'], $lang['mail_works'])) {
                $this->states->delete('alert');
            }
        });
    }

    public function reset(): void
    {
        $this->states->delete('alert');
    }

    /**
     * Lets the administrator see right away whether e-mails arrive.
     */
    public function sendTest(): bool
    {
        $success = false;

        $this->guard(function () use (&$success): void {
            $lang = $this->getLabels();
            $success = $this->send($lang['mail_test_subject'], $lang['mail_test']);
        });

        return $success;
    }

    /**
     * An alert must never stop a backup.
     */
    private function guard(\Closure $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $exception) {
            if (null !== $this->logger) {
                $this->logger->error('Backup alert could not be sent: '.$exception->getMessage(), ['contao' => new ContaoContext(__CLASS__, 'ERROR')]);
            }
        }
    }

    private function send(string $subject, string $text): bool
    {
        $recipient = $this->getRecipient();

        if (null === $this->mailer || '' === $recipient) {
            return false;
        }

        $folder = $this->connections->getFolder();
        $website = $folder ? (string) preg_replace('/_\d{4}-\d{2}-\d{2}_[\d-]+$/', '', $folder) : $this->context->getHost();

        $this->mailer->send(
            (new Email())
                ->from(new Address($this->getAdminEmail() ?: $recipient, 'Contao Auto Backup'))
                ->to($recipient)
                ->subject($website.': '.$subject)
                ->text($text."\n\nContao Auto Backup, ".$website."\n")
        );

        return true;
    }

    private function getAdminEmail(): string
    {
        $this->framework->initialize();
        $email = (string) $this->framework->getAdapter(Config::class)->get('adminEmail');

        return (string) $this->framework->getAdapter(StringUtil::class)->splitFriendlyEmail($email)[1];
    }

    /**
     * Uses the language of the person who connected the Dropbox.
     */
    private function getLabels(): array
    {
        $this->framework->initialize();
        $current = $GLOBALS['TL_LANG']['auto_backup'] ?? null;
        $this->framework->getAdapter(System::class)->loadLanguageFile('auto_backup', $this->connections->getLanguage() ?: $this->defaultLanguage, true);
        $labels = $GLOBALS['TL_LANG']['auto_backup'];

        if (null !== $current) {
            $GLOBALS['TL_LANG']['auto_backup'] = $current;
        }

        return $labels;
    }
}

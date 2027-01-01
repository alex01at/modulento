<?php

declare(strict_types=1);

namespace Modulento\Core\Support;

use Closure;
use Modulento\Core\App;
use Modulento\Core\Site\OperatorMail;
use RuntimeException;
use Throwable;

/**
 * Sends plain-text e-mails whose wording lives in the theme: a mail is the
 * template "emails/<name>.txt.twig" (or "@<ext id>/emails/<name>.txt.twig")
 * with the blocks "subject" and "body". Code only supplies the recipient
 * and the data.
 *
 * Transport "mail" hands the message to PHP's mail(); "log" appends it to
 * a file instead (the default while APP_ENV is "dev", so local work never
 * sends anything). An administrator may switch to "smtp" in the settings
 * (core.mail_transport) - many hosts, in particular small vServers without
 * a configured local mail transfer agent, silently drop everything mail()
 * hands them, while an authenticated SMTP account elsewhere still works.
 *
 * A further site of this installation without a mailbox of its own sends
 * through the one of the main site, if that has one (see OperatorMail).
 */
final class Mailer
{
    /** @var array{from: string, smtp: array<string, mixed>}|null|false false: not looked up yet */
    private array|null|false $operator = false;

    /** @param (Closure(): ?array)|null $loadOperator for tests, see OperatorMail::load() */
    public function __construct(private App $app, private ?Closure $loadOperator = null)
    {
    }

    /**
     * @param array<string, mixed> $data
     * @param string|null $locale the recipient's language where the mail is
     *        not caused by the recipient's own request (links in $data are
     *        then built with App::url(..., $locale, true) by the caller)
     */
    public function send(string $to, string $template, array $data = [], ?string $locale = null, ?string $replyTo = null): bool
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        try {
            $view = $this->app->view();
            $translator = $this->app->translator;
            [$subject, $body] = $translator->inLocale($locale ?? $translator->locale(), fn () => [
                trim($view->renderBlock($template, 'subject', $data)),
                trim($view->renderBlock($template, 'body', $data)) . "\n",
            ]);
        } catch (Throwable $e) {
            error_log('Mail template ' . $template . ' failed: ' . $e);

            return false;
        }

        return $this->dispatch($to, $subject, $body, $replyTo)['ok'];
    }

    /**
     * Sends a short, fixed message with no template involved, for an
     * administrator to check their mail setup from the settings page.
     * Returns the SMTP server's own words on failure, since that is
     * exactly what is needed to diagnose a wrong host/port/password -
     * mail() gives no such detail, so that case only says so.
     *
     * @return array{ok: bool, detail: string}
     */
    public function test(string $to): array
    {
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'detail' => ''];
        }

        $subject = 'Modulento: Testmail';
        $body = "Diese Mail bestaetigt, dass der Mailversand von " . $this->app->siteName() . " funktioniert.\n";

        return $this->dispatch($to, $subject, $body);
    }

    /** Whether this site sends through the main site's mailbox as long as it enters none of its own. */
    public function sharesOperator(): bool
    {
        try {
            return $this->operator() !== null;
        } catch (RuntimeException $e) {
            error_log($e->getMessage());

            return false;
        }
    }

    /**
     * How a mail leaves. The access to a mailbox is always taken as a whole
     * from one side: a host entered here must never meet the password of
     * the main site.
     *
     * @return array{transport: string, shared: bool, from: string, replyTo: ?string, smtp: array{host: string, port: int, encryption: string, username: string, password: string}|null}
     * @throws RuntimeException if the main site's mailbox cannot be read - not sent is better than sent in a way that gets lost
     */
    public function route(?string $replyTo = null): array
    {
        $settings = $this->app->settings;
        $default = $this->app->config['mail']['from'];
        $from = $settings->get('core.mail_from', $default);
        $own = $settings->get('core.mail_transport') === 'smtp';
        $operator = $own ? null : $this->operator();
        if ($operator === null) {
            return ['transport' => $own ? 'smtp' : 'mail', 'shared' => false, 'from' => $from, 'replyTo' => $replyTo, 'smtp' => $own ? $this->smtpSettings() : null];
        }

        // A mailbox only sends under its own address, so this site's address
        // is where answers go - unless nobody ever chose one.
        if ($replyTo === null && !in_array($from, [$operator['from'], $default], true)) {
            $replyTo = $from;
        }

        return ['transport' => 'smtp', 'shared' => true, 'from' => $operator['from'], 'replyTo' => $replyTo, 'smtp' => $operator['smtp']];
    }

    /** @return array{from: string, smtp: array<string, mixed>}|null */
    private function operator(): ?array
    {
        if ($this->operator === false) {
            $site = $this->app->config['site'] ?? null;
            $this->operator = $site === null || $site->isMain()
                ? null
                : ($this->loadOperator !== null ? ($this->loadOperator)() : OperatorMail::load($site->root));
        }

        return $this->operator;
    }

    private function dispatch(string $to, string $subject, string $body, ?string $replyTo = null): array
    {
        // A line break in a header would let its content add headers.
        $subject = (string) preg_replace('/[\r\n]+/', ' ', $subject);
        $config = $this->app->config['mail'];

        if ($config['transport'] === 'log') {
            $entry = "To: {$to}\n" . ($replyTo !== null ? "Reply-To: {$replyTo}\n" : '') . "Subject: {$subject}\n\n{$body}\n--\n";

            return ['ok' => file_put_contents($config['log_path'], $entry, FILE_APPEND | LOCK_EX) !== false, 'detail' => ''];
        }

        try {
            $route = $this->route($replyTo);
        } catch (RuntimeException $e) {
            error_log($e->getMessage());

            return ['ok' => false, 'detail' => ''];
        }
        $headers = $this->headers($route['from'], $route['replyTo']);
        $encodedSubject = self::encodeHeader($subject);
        $crlfBody = str_replace("\n", "\r\n", $body);

        if ($route['transport'] === 'smtp') {
            $smtp = $route['smtp'];
            if ($smtp === null) {
                $detail = 'core.smtp_host ist nicht gesetzt';
                error_log('Mail transport is "smtp" but ' . $detail);

                return ['ok' => false, 'detail' => $detail];
            }
            try {
                $this->sendSmtp($smtp, $route['from'], $to, $encodedSubject, $crlfBody, $headers);

                return ['ok' => true, 'detail' => ''];
            } catch (RuntimeException $e) {
                error_log('SMTP: ' . $e->getMessage());

                // Whose mailbox it is, and where, is none of this site's business.
                return ['ok' => false, 'detail' => $route['shared'] ? '' : $e->getMessage()];
            }
        }

        $sent = mail($to, $encodedSubject, $crlfBody, $headers);
        if (!$sent) {
            error_log('mail() refused a message');
        }

        return ['ok' => $sent, 'detail' => ''];
    }

    /** @return array<string, string> */
    private function headers(string $from, ?string $replyTo): array
    {
        $headers = [
            'From' => self::encodeHeader($this->app->siteName()) . ' <' . $from . '>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => '8bit',
        ];
        // Lets the recipient answer the person who wrote, without that
        // person's address ever being used as the sender.
        if ($replyTo !== null && filter_var($replyTo, FILTER_VALIDATE_EMAIL) !== false) {
            $headers['Reply-To'] = $replyTo;
        }

        return $headers;
    }

    /** @return array{host: string, port: int, encryption: string, username: string, password: string}|null null if not (fully) configured */
    private function smtpSettings(): ?array
    {
        $settings = $this->app->settings;
        $host = trim($settings->get('core.smtp_host'));
        if ($host === '') {
            return null;
        }
        $encrypted = $settings->get('core.smtp_password');
        $password = $encrypted !== '' ? ($this->app->secrets->decrypt($encrypted) ?? '') : '';

        return [
            'host' => $host,
            'port' => (int) $settings->get('core.smtp_port', '587'),
            'encryption' => $settings->get('core.smtp_encryption', 'tls'),
            'username' => $settings->get('core.smtp_username'),
            'password' => $password,
        ];
    }

    /**
     * A minimal SMTP client: connect, greet, optionally STARTTLS, optionally
     * authenticate, hand over envelope and message, quit. No queueing, no
     * retry - one administrator-triggered mail at a time, same as mail().
     *
     * @param array{host: string, port: int, encryption: string, username: string, password: string} $smtp
     * @param array<string, string> $headers
     * @throws RuntimeException with the server's own reply on anything unexpected
     */
    private function sendSmtp(array $smtp, string $from, string $to, string $encodedSubject, string $crlfBody, array $headers): void
    {
        $scheme = $smtp['encryption'] === 'ssl' ? 'ssl' : 'tcp';
        $socket = @stream_socket_client(
            "{$scheme}://{$smtp['host']}:{$smtp['port']}",
            $errno,
            $errstr,
            15,
            STREAM_CLIENT_CONNECT
        );
        if ($socket === false) {
            throw new RuntimeException("Connection to {$smtp['host']}:{$smtp['port']} failed: {$errstr}");
        }
        stream_set_timeout($socket, 15);

        try {
            $this->smtpExpect($socket, 220);
            $localName = parse_url($this->app->config['app']['url'] ?? '', PHP_URL_HOST) ?: 'localhost';
            $this->smtpCommand($socket, "EHLO {$localName}", 250);

            if ($smtp['encryption'] === 'tls') {
                $this->smtpCommand($socket, 'STARTTLS', 220);
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('STARTTLS failed - the server did not switch to an encrypted connection');
                }
                $this->smtpCommand($socket, "EHLO {$localName}", 250);
            }

            if ($smtp['username'] !== '') {
                $this->smtpCommand($socket, 'AUTH LOGIN', 334);
                $this->smtpCommand($socket, base64_encode($smtp['username']), 334);
                $this->smtpCommand($socket, base64_encode($smtp['password']), 235);
            }

            $this->smtpCommand($socket, "MAIL FROM:<{$from}>", 250);
            $this->smtpCommand($socket, "RCPT TO:<{$to}>", 250);
            $this->smtpCommand($socket, 'DATA', 354);

            $lines = ["To: {$to}"];
            foreach (['From', 'Reply-To', 'MIME-Version', 'Content-Type', 'Content-Transfer-Encoding'] as $name) {
                if (isset($headers[$name])) {
                    $lines[] = "{$name}: {$headers[$name]}";
                }
            }
            $lines[] = "Subject: {$encodedSubject}";
            $lines[] = 'Date: ' . date(DATE_RFC2822);
            $lines[] = 'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $localName . '>';
            $message = implode("\r\n", $lines) . "\r\n\r\n" . $crlfBody;
            // A line that is only a dot ends the data section, so a message
            // containing one must double it - the one true exception in SMTP.
            $message = preg_replace('/^\./m', '..', $message) . "\r\n.";

            fwrite($socket, $message . "\r\n");
            $this->smtpExpect($socket, 250);
            $this->smtpCommand($socket, 'QUIT', 221);
        } finally {
            fclose($socket);
        }
    }

    /** @param resource $socket */
    private function smtpCommand($socket, string $line, int $expectedCode): void
    {
        fwrite($socket, $line . "\r\n");
        $this->smtpExpect($socket, $expectedCode);
    }

    /** @param resource $socket */
    private function smtpExpect($socket, int $expectedCode): void
    {
        $text = '';
        do {
            $line = fgets($socket, 1024);
            if ($line === false) {
                throw new RuntimeException('The server closed the connection unexpectedly');
            }
            $text .= $line;
            // A continued reply has a dash after the code ("250-..."); the
            // last line has a space ("250 ...").
        } while (isset($line[3]) && $line[3] === '-');

        if ((int) substr($text, 0, 3) !== $expectedCode) {
            throw new RuntimeException(trim($text));
        }
    }

    private static function encodeHeader(string $value): string
    {
        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }
}

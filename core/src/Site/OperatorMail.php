<?php

declare(strict_types=1);

namespace Modulento\Core\Site;

use Modulento\Core\Kernel;
use Modulento\Core\Support\Database;
use Modulento\Core\Support\Secrets;
use Modulento\Core\Support\Settings;
use RuntimeException;
use Throwable;

/**
 * The mailbox of the main site, which every other site sends through unless
 * it has one of its own. Read from the main site at the moment of sending
 * and never stored with, or shown to, the other site: its administrator
 * could otherwise have the password sent to a server of their choice.
 */
final class OperatorMail
{
    /**
     * @return array{from: string, smtp: array{host: string, port: int, encryption: string, username: string, password: string}}|null
     *         null if the main site does not send through a mailbox either
     * @throws RuntimeException if that cannot be found out
     */
    public static function load(string $root): ?array
    {
        try {
            $config = Kernel::config($root);

            return self::read(new Settings(Database::connect($config['db'])), new Secrets($config['app']['secret_key']), $config['mail']['from']);
        } catch (Throwable $e) {
            throw new RuntimeException('The mailbox of the main site cannot be read: ' . $e->getMessage(), 0, $e);
        }
    }

    /** @return array{from: string, smtp: array{host: string, port: int, encryption: string, username: string, password: string}}|null */
    public static function read(Settings $settings, Secrets $secrets, string $defaultFrom): ?array
    {
        $host = trim($settings->get('core.smtp_host'));
        if ($settings->get('core.mail_transport') !== 'smtp' || $host === '') {
            return null;
        }
        $encrypted = $settings->get('core.smtp_password');
        $password = $encrypted !== '' ? $secrets->decrypt($encrypted) : '';
        if ($password === null) {
            throw new RuntimeException('its password cannot be decrypted');
        }

        return [
            'from' => $settings->get('core.mail_from', $defaultFrom),
            'smtp' => [
                'host' => $host,
                'port' => (int) $settings->get('core.smtp_port', '587'),
                'encryption' => $settings->get('core.smtp_encryption', 'tls'),
                'username' => $settings->get('core.smtp_username'),
                'password' => $password,
            ],
        ];
    }
}

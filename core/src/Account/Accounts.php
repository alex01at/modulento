<?php

declare(strict_types=1);

namespace Modulento\Core\Account;

use Modulento\Core\Support\Clock;
use PDO;

/**
 * The only place that reads and writes the account table. Extensions use
 * this class instead of SQL on core tables.
 */
final class Accounts
{
    public function __construct(private PDO $db)
    {
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    public function findById(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM account WHERE id = :id');
        $stmt->execute(['id' => $id]);

        return $stmt->fetch() ?: null;
    }

    public function findByEmail(string $email): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM account WHERE email = :email');
        $stmt->execute(['email' => self::normalizeEmail($email)]);

        return $stmt->fetch() ?: null;
    }

    /** @param bool $termsAccepted whether the terms were accepted, which is recorded with its time */
    public function create(string $email, string $password, string $locale, bool $verified, bool $termsAccepted = false): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO account (email, password_hash, status, email_verified_at, terms_accepted_at, locale, created_at)
             VALUES (:email, :hash, 'active', :verified_at, :terms_at, :locale, :created_at)"
        );
        $stmt->execute([
            'terms_at' => $termsAccepted ? Clock::now() : null,
            'email' => self::normalizeEmail($email),
            'hash' => password_hash($password, PASSWORD_DEFAULT),
            'verified_at' => $verified ? Clock::now() : null,
            'locale' => $locale,
            'created_at' => Clock::now(),
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function markVerified(int $id): void
    {
        $stmt = $this->db->prepare('UPDATE account SET email_verified_at = :now WHERE id = :id AND email_verified_at IS NULL');
        $stmt->execute(['now' => Clock::now(), 'id' => $id]);
    }

    public function setPassword(int $id, string $password): void
    {
        $stmt = $this->db->prepare('UPDATE account SET password_hash = :hash WHERE id = :id');
        $stmt->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => $id]);
    }

    /** The address was confirmed through the link sent to it, so it counts as verified. */
    public function setEmail(int $id, string $email): void
    {
        $stmt = $this->db->prepare('UPDATE account SET email = :email, email_verified_at = :now WHERE id = :id');
        $stmt->execute(['email' => self::normalizeEmail($email), 'now' => Clock::now(), 'id' => $id]);
    }

    public function updateProfile(int $id, ?string $displayName, string $locale): void
    {
        $stmt = $this->db->prepare('UPDATE account SET display_name = :name, locale = :locale WHERE id = :id');
        $stmt->execute(['name' => $displayName, 'locale' => $locale, 'id' => $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->db->prepare('DELETE FROM account WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    /**
     * @param string $search part of an e-mail address or display name, empty for all
     * @return array{rows: array<int, array>, total: int}
     */
    public function list(string $search, int $page, int $perPage): array
    {
        $where = '';
        $params = [];
        if ($search !== '') {
            // The wildcard characters of LIKE are taken literally.
            $where = "WHERE email LIKE :search ESCAPE '!' OR display_name LIKE :search2 ESCAPE '!'";
            $pattern = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $params = ['search' => $pattern, 'search2' => $pattern];
        }

        $count = $this->db->prepare("SELECT COUNT(*) FROM account {$where}");
        $count->execute($params);

        $stmt = $this->db->prepare(
            "SELECT id, email, display_name, status, email_verified_at, created_at, last_login_at, is_demo, demo_mode FROM account {$where}
             ORDER BY id DESC LIMIT " . max(1, $perPage) . ' OFFSET ' . max(0, (min($page, 100000) - 1) * $perPage)
        );
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(), 'total' => (int) $count->fetchColumn()];
    }

    /** A blocked account is logged out on its next request and cannot log in. */
    public function setStatus(int $id, string $status, ?string $note): void
    {
        $stmt = $this->db->prepare('UPDATE account SET status = :status, status_note = :note WHERE id = :id');
        $stmt->execute([
            'status' => $status === 'blocked' ? 'blocked' : 'active',
            'note' => $status === 'blocked' && $note !== null && trim($note) !== '' ? trim($note) : null,
            'id' => $id,
        ]);
    }

    /**
     * Demo mode: the account can still log in and look around, but every
     * write (Support\Router::dispatch() refuses any POST request for it)
     * is blocked - for a public demo installation where visitors should
     * not be able to change or delete anything.
     */
    public function setDemoMode(int $id, bool $enabled): void
    {
        $stmt = $this->db->prepare('UPDATE account SET demo_mode = :demo WHERE id = :id');
        $stmt->execute(['demo' => $enabled ? 1 : 0, 'id' => $id]);
    }

    /** Whether deleting this account would leave nobody who may do everything. */
    public function isLastAdmin(int $id): bool
    {
        $admins = $this->db->query(
            "SELECT DISTINCT a.id FROM account a
             JOIN account_role ar ON ar.account_id = a.id
             JOIN role_permission rp ON rp.role_id = ar.role_id
             WHERE rp.permission = '*' AND a.status = 'active' AND a.demo_mode = 0"
        )->fetchAll(PDO::FETCH_COLUMN);

        return array_map('intval', $admins) === [$id];
    }

    /**
     * Who runs the platform: every active account that may do everything.
     * For what has to reach a person rather than a party of an order.
     *
     * @return array<int, array{id: int|string, email: string, locale: string}>
     */
    public function administrators(): array
    {
        return $this->db->query(
            "SELECT DISTINCT a.id, a.email, a.locale FROM account a
             JOIN account_role ar ON ar.account_id = a.id
             JOIN role_permission rp ON rp.role_id = ar.role_id
             WHERE rp.permission = '*' AND a.status = 'active' ORDER BY a.id"
        )->fetchAll();
    }

    /** Whether the account may do everything (holds the wildcard permission). */
    public function isAdmin(int $id): bool
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM account_role ar JOIN role_permission rp ON rp.role_id = ar.role_id
             WHERE ar.account_id = :id AND rp.permission = '*'"
        );
        $stmt->execute(['id' => $id]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** Registrations whose address was never confirmed. Returns how many were removed. */
    public function deleteUnverifiedOlderThan(int $seconds): int
    {
        $stmt = $this->db->prepare('DELETE FROM account WHERE email_verified_at IS NULL AND created_at < :before');
        $stmt->execute(['before' => Clock::now(-$seconds)]);

        return $stmt->rowCount();
    }
}

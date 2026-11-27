<?php
declare(strict_types=1);

namespace LabLink\Identity;

use LabLink\Http\RuleViolation;
use LabLink\Infrastructure\Database;
use PDOException;

final class Identity
{
    public function __construct(private readonly Database $db)
    {
    }

    public static function accountName(string $account): bool
    {
        return preg_match('/\A[A-Za-z0-9_.-]{3,40}\z/', $account) === 1;
    }

    public static function acceptablePassword(string $password): bool
    {
        return strlen($password) >= 8 && strlen($password) <= 72 && !str_contains($password, "\0");
    }

    public function register(string $account, string $password, string $confirmation): void
    {
        if (!self::accountName($account)) {
            throw new RuleViolation('Use 3–40 letters, digits, dots, underscores or hyphens.',
                '账号使用 3–40 个英文字母、数字、点、下划线或连字符。');
        }
        if (!self::acceptablePassword($password) || $password !== $confirmation) {
            throw new RuleViolation('Use an 8–72 byte password and enter it twice.',
                '请输入两次相同的密码，长度为 8–72 字节。');
        }
        try {
            $this->db->run("INSERT INTO users (account, password_hash) VALUES (?, ?)",
                [$account, password_hash($password, PASSWORD_DEFAULT)]);
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw new RuleViolation('That account name is already in use.', '该账号名已被使用。', 409);
            }
            throw $e;
        }
    }

    public function login(string $account, string $password): array
    {
        $user = $this->db->row('SELECT user_id, account, role, account_status, password_hash FROM users WHERE account = ?',
            [$account]);
        // Keep the password check for missing accounts to avoid a fast "user not found" path.
        $fallback = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $hash = $user['password_hash'] ?? $fallback;
        $verified = self::acceptablePassword($password) && password_verify($password, $hash);
        if (!$verified || !$user || $user['account_status'] !== 'ACTIVE') {
            throw new RuleViolation('Check your account name and password.', '请核对账号和密码。');
        }
        unset($user['password_hash']);
        return $user;
    }

    public function current(int $userId): ?array
    {
        return $this->db->row("SELECT user_id, account, role FROM users
            WHERE user_id = ? AND account_status = 'ACTIVE'", [$userId]);
    }
}

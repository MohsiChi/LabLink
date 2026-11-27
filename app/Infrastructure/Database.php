<?php
declare(strict_types=1);

namespace LabLink\Infrastructure;

use PDO;
use PDOStatement;

final class Database extends PDO
{
    public int $queries = 0;
    public float $milliseconds = 0.0;

    public static function connect(): self
    {
        $file = dirname(__DIR__, 2) . '/config/local.php';
        $config = is_file($file) ? require $file : [];
        $dsn = getenv('LABLINK_DSN') ?: ($config['dsn'] ?? 'mysql:host=127.0.0.1;dbname=lablink;charset=utf8mb4');
        $user = getenv('LABLINK_USER') ?: ($config['user'] ?? 'lablink_app');
        $password = getenv('LABLINK_PASSWORD');
        $db = new self($dsn, $user, $password === false ? ($config['password'] ?? '') : $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+08:00'",
        ]);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MeasuredStatement::class, [$db]]);
        return $db;
    }

    public function record(int $started): void
    {
        $this->queries++;
        $this->milliseconds += (hrtime(true) - $started) / 1e6;
    }

    public function exec(string $statement): int|false
    {
        $started = hrtime(true);
        try {
            return parent::exec($statement);
        } finally {
            $this->record($started);
        }
    }

    public function run(string $sql, array $parameters = []): PDOStatement
    {
        $statement = $this->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }

    public function rows(string $sql, array $parameters = []): array
    {
        return $this->run($sql, $parameters)->fetchAll();
    }

    public function row(string $sql, array $parameters = []): ?array
    {
        return $this->run($sql, $parameters)->fetch() ?: null;
    }
}

final class MeasuredStatement extends PDOStatement
{
    protected function __construct(private readonly Database $database)
    {
    }

    public function execute(?array $params = null): bool
    {
        $started = hrtime(true);
        try {
            return parent::execute($params);
        } finally {
            $this->database->record($started);
        }
    }
}

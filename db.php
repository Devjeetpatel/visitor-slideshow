<?php
declare(strict_types=1);

/**
 * Loads KEY=VALUE pairs from a .env file into $_ENV / getenv().
 * Skips blank lines and # comments; strips optional surrounding quotes.
 */
function loadEnv(string $path): void
{
    if (!is_readable($path)) {
        throw new RuntimeException(".env file not found or unreadable at: $path");
    }

    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $key   = trim($key);
        $value = trim($value);

        if (strlen($value) >= 2 && $value[0] === $value[-1] && ($value[0] === '"' || $value[0] === "'")) {
            $value = substr($value, 1, -1);
        }

        $_ENV[$key] = $value;
        putenv("$key=$value");
    }
}

/**
 * Returns a shared PDO connection (created once per request).
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        loadEnv(__DIR__ . '/.env');

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $_ENV['DB_HOST'] ?? '127.0.0.1',
            $_ENV['DB_PORT'] ?? '3306',
            $_ENV['DB_NAME'] ?? ''
        );

        try {
            $pdo = new PDO($dsn, $_ENV['DB_USER'] ?? '', $_ENV['DB_PASS'] ?? '', [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            // Log the real error, show nothing sensitive to the visitor.
            error_log('DB connection failed: ' . $e->getMessage());
            http_response_code(500);
            exit('Database connection error.');
        }
    }

    return $pdo;
}

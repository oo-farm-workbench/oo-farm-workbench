<?php
declare(strict_types=1);

function connectFarmDatabase(): PDO {
    $dsn = getenv('OO_FARM_DB_DSN');
    if ($dsn) {
        $config = ['dsn' => $dsn, 'user' => getenv('OO_FARM_DB_USER'), 'password' => getenv('OO_FARM_DB_PASSWORD')];
    } else {
        $file = getenv('OO_FARM_DB_CONFIG') ?: '/Applications/XAMPP/xamppfiles/etc/oo-farm-db.php';
        if (!is_file($file)) throw new RuntimeException('Farm database configuration is missing.');
        $config = require $file;
    }
    return new PDO($config['dsn'], $config['user'], $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
         PDO::ATTR_EMULATE_PREPARES => false]);
}

function lockWorkbenchInventory(PDO $db): void {
    // All workbench changes affecting availability take this lock before other inventory reads or writes.
    if (!$db->inTransaction()
        || $db->query("SELECT sku_id FROM products WHERE sku_id = 'SKU-A' FOR UPDATE")->fetchColumn() !== 'SKU-A') {
        throw new RuntimeException('Workbench inventory lock unavailable.');
    }
}

function isLocalWorkbenchRequest(): bool {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $configuredHost = getenv('OO_FARM_LOCAL_HOST');
    if ($configuredHost) {
        // Docker publishes the workbench port on the host loopback interface.
        // Accept a comma-separated list, e.g. "127.0.0.1:8787,localhost:8787".
        $allowed = array_filter(array_map('trim', explode(',', $configuredHost)));
        if (!in_array(strtolower($host), array_map('strtolower', $allowed), true)) return false;
    } elseif (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        || !preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?$/Di', $host)) {
        return false;
    }
    $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
    return ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || ($_SERVER['HTTP_ORIGIN'] ?? '') === $scheme . '://' . $host;
}

/** Deployment opt-in for restricted, synthetic-only workbenches. */
function isDemoWorkbenchRequest(): bool {
    if (getenv('OO_FARM_DEMO_MODE') !== '1' || !isLocalWorkbenchRequest()) return false;
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    return isLoopbackWorkbench();
}

function isLoopbackWorkbench(): bool {
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?$/Di', $_SERVER['HTTP_HOST'] ?? '') === 1;
}

<?php
declare(strict_types=1);

function roomtrack_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;

    // Keep hosting credentials outside Git in config.local.php, or provide them
    // through environment variables. These defaults are for local XAMPP only.
    $settings = [
        'host' => '127.0.0.1',
        'name' => 'roomtrack',
        'user' => 'root',
        'password' => '',
        'port' => '',
    ];
    $localFile = __DIR__ . '/config.local.php';
    if (is_file($localFile)) {
        $localSettings = require $localFile;
        if (is_array($localSettings)) $settings = array_replace($settings, $localSettings);
    }

    foreach ([
        'ROOMTRACK_DB_HOST' => 'host',
        'ROOMTRACK_DB_NAME' => 'name',
        'ROOMTRACK_DB_USER' => 'user',
        'ROOMTRACK_DB_PASSWORD' => 'password',
        'ROOMTRACK_DB_PORT' => 'port',
    ] as $environmentName => $settingName) {
        $value = getenv($environmentName);
        if ($value !== false && $value !== '') $settings[$settingName] = $value;
    }

    $dsn = 'mysql:host=' . $settings['host'] . ';dbname=' . $settings['name'] . ';charset=utf8mb4';
    if ($settings['port'] !== '') $dsn .= ';port=' . $settings['port'];
    $pdo = new PDO($dsn, $settings['user'], $settings['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

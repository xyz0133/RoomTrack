<?php
declare(strict_types=1);

// Update these values to match the MySQL account in XAMPP.
const ROOMTRACK_DB_HOST = '127.0.0.1';
const ROOMTRACK_DB_NAME = 'roomtrack';
const ROOMTRACK_DB_USER = 'root';
const ROOMTRACK_DB_PASSWORD = '';

function roomtrack_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dsn = 'mysql:host=' . ROOMTRACK_DB_HOST . ';dbname=' . ROOMTRACK_DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, ROOMTRACK_DB_USER, ROOMTRACK_DB_PASSWORD, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

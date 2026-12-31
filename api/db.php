<?php
// ==============================================================================
// DB.PHP - Koneksi Database PostgreSQL (Supabase)
// ==============================================================================

function db(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $host = getenv('DB_HOST');
        $port = getenv('DB_PORT') ?: '6543';
        $name = getenv('DB_NAME') ?: 'postgres';
        $user = getenv('DB_USER');
        $pass = getenv('DB_PASS');

        if (!$host || !$user) {
            throw new RuntimeException('Environment variable database belum diset.');
        }

        $dsn = "pgsql:host={$host};port={$port};dbname={$name};sslmode=require";

        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    return $pdo;
}
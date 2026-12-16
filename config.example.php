<?php
declare(strict_types=1);
// Copy this file to config.php and update the database credentials.
define('DB_HOST', 'localhost');
define('DB_NAME', 'carpass_db');
define('DB_USER', 'root');
define('DB_PASS', '');
define('APP_NAME', 'Yumex Vehicle Management System');
define('APP_TIMEZONE', 'Asia/Manila');
// Enable only after verified account links have been imported into YPC identity.
define('YPC_SSO_ENABLED', false);
define('YPC_PORTAL_URL', 'https://portal.example.com');
define('YPC_ID_DB_HOST', 'localhost');
define('YPC_ID_DB_NAME', 'ypc_identity');
define('YPC_ID_DB_USER', 'ypc_identity_app');
define('YPC_ID_DB_PASS', 'CHANGE_THIS_IDENTITY_DB_PASSWORD');
date_default_timezone_set(APP_TIMEZONE);

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

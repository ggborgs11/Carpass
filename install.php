<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
$pdo = db();
$tables = ['users','departments','vehicles','drivers','driver_attendance','applications','notifications'];
$missing = [];
foreach ($tables as $t) {
    $q = $pdo->prepare("SHOW TABLES LIKE ?");
    $q->execute([$t]);
    if (!$q->fetchColumn()) $missing[] = $t;
}
$error = '';
$done = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    if ($missing) $error = 'Import database.sql first. Missing tables: ' . implode(', ', $missing);
    elseif (strlen($name) < 2 || strlen($username) < 3 || strlen($password) < 10) $error = 'Enter a name, username (at least 3 characters), and password (at least 10 characters).';
    else {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='superadmin'")->fetchColumn();
        if ($count > 0) $error = 'A Super Admin already exists. Delete or restrict install.php.';
        else {
            $s = $pdo->prepare("INSERT INTO users(full_name,username,password_hash,role) VALUES(?,?,?,'superadmin')");
            $s->execute([$name,$username,password_hash($password,PASSWORD_DEFAULT)]);
            $done = true;
        }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Carpass Setup</title><style>body{font:16px Arial;background:#f3f5f8;margin:0;display:grid;min-height:100vh;place-items:center}.card{background:white;padding:30px;border-radius:14px;width:min(430px,90%);box-shadow:0 8px 30px #0001}input,button{box-sizing:border-box;width:100%;padding:12px;margin:7px 0;border:1px solid #ccd2dc;border-radius:7px}button{background:#173b67;color:white;border:0;font-weight:bold}.err{color:#b42318}.ok{color:#067647}</style></head><body><main class="card"><h2>Carpass – Initial Setup</h2><?php if($done): ?><p class="ok">Super Admin created. Delete or restrict install.php, then sign in at index.php.</p><?php else: ?><?php if($error): ?><p class="err"><?=htmlspecialchars($error)?></p><?php endif; ?><?php if($missing): ?><p>Import database.sql before continuing.</p><?php endif; ?><form method="post"><label>Super Admin Full Name</label><input name="full_name" required><label>Username</label><input name="username" required><label>Password (minimum 10 characters)</label><input type="password" name="password" minlength="10" required><button>Create Super Admin</button></form><?php endif; ?></main></body></html>

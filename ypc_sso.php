<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
if (!defined('YPC_SSO_ENABLED') || !YPC_SSO_ENABLED) { http_response_code(404); exit('YPC sign-in is not enabled.'); }
if (!defined('YPC_ID_DB_HOST') || !defined('YPC_ID_DB_NAME') || !defined('YPC_ID_DB_USER') || !defined('YPC_ID_DB_PASS')) { http_response_code(500); exit('YPC identity database is not configured.'); }
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    session_name('CARPASSSESSID');
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params(['httponly'=>true,'secure'=>$secure,'samesite'=>'Lax']);
    session_start();
}
$code=(string)($_GET['code']??'');
if (!preg_match('/^[a-f0-9]{64}$/D',$code)) { http_response_code(400); exit('Invalid sign-in code.'); }
$dsn='mysql:host='.YPC_ID_DB_HOST.';dbname='.YPC_ID_DB_NAME.';charset=utf8mb4';
$identity=new PDO($dsn,YPC_ID_DB_USER,YPC_ID_DB_PASS,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
$identity->beginTransaction();
try {
    $q=$identity->prepare("SELECT c.id,c.ypc_user_id FROM ypc_sso_codes c JOIN ypc_users u ON u.id=c.ypc_user_id AND u.is_active=1 WHERE c.code_hash=? AND c.audience='carpass' AND c.consumed_at IS NULL AND c.expires_at>NOW() FOR UPDATE");
    $q->execute([hash('sha256',$code)]); $ticket=$q->fetch();
    if (!$ticket) throw new RuntimeException('This sign-in link has expired or was already used.');
    $m=$identity->prepare("SELECT application_user_id FROM ypc_account_links WHERE ypc_user_id=? AND application_key='carpass'");
    $m->execute([(int)$ticket['ypc_user_id']]); $localId=$m->fetchColumn();
    if (!$localId) throw new RuntimeException('Your YPC account is not linked to Carpass.');
    $s=db(); $u=$s->prepare('SELECT * FROM users WHERE id=? AND is_active=1 LIMIT 1'); $u->execute([(int)$localId]); $user=$u->fetch();
    if (!$user) throw new RuntimeException('Your linked Carpass account is inactive or missing.');
    $identity->prepare('UPDATE ypc_sso_codes SET consumed_at=NOW() WHERE id=?')->execute([(int)$ticket['id']]);
    $identity->prepare("INSERT INTO ypc_login_audit(ypc_user_id,username_attempted,event_type,ip_address,user_agent) VALUES(?,?,'sso_consumed',?,?)")
        ->execute([(int)$ticket['ypc_user_id'],(string)$user['username'],$_SERVER['REMOTE_ADDR']??null,substr($_SERVER['HTTP_USER_AGENT']??'',0,255)]);
    $identity->commit();
    session_regenerate_id(true);
    $_SESSION=[];
    $_SESSION['auth_source']='ypc_sso';
    $_SESSION['user']=['id'=>(int)$user['id'],'name'=>$user['full_name'],'role'=>$user['role'],'department'=>$user['department'],'manager_id'=>(int)($user['manager_id']??0)];
    header('Referrer-Policy: no-referrer');
    header('Location: index.php'); exit;
} catch (Throwable $e) {
    if ($identity->inTransaction()) $identity->rollBack();
    http_response_code(403); exit($e instanceof RuntimeException ? htmlspecialchars($e->getMessage(),ENT_QUOTES,'UTF-8') : 'YPC sign-in could not be completed.');
}

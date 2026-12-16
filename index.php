<?php
declare(strict_types=1);
ini_set('session.use_strict_mode', '1');
session_name('CARPASSSESSID');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off','httponly'=>true,'samesite'=>'Lax']);
session_start();
require __DIR__ . '/config.php';
$pdo = db();

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function user(): ?array { return $_SESSION['user'] ?? null; }
function require_role(array $roles): void {
    if (!user() || !in_array(user()['role'], $roles, true)) { http_response_code(403); exit('Access denied.'); }
}
function csrf(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(419); exit('Invalid security token. Refresh and try again.'); }
}
function flash(string $m): void { $_SESSION['flash'] = $m; }
function departmentManagerId(PDO $pdo, string $department): ?int {
    if ($department === '') return null;
    $s=$pdo->prepare('SELECT manager_id FROM departments WHERE department_name=? AND is_active=1 LIMIT 1');
    $s->execute([$department]); $id=$s->fetchColumn();
    return $id ? (int)$id : null;
}
function notify(PDO $pdo, int $uid, string $message, int $appId): void {
    $s=$pdo->prepare('INSERT INTO notifications(user_id,message,application_id) VALUES(?,?,?)');
    $s->execute([$uid,$message,$appId]);
}
function availableDrivers(PDO $pdo): array {
    return $pdo->query("SELECT d.* FROM drivers d LEFT JOIN driver_attendance a ON a.driver_id=d.id AND a.attendance_date=CURDATE() WHERE d.active=1 AND COALESCE(a.status,'present')='present' AND NOT EXISTS (SELECT 1 FROM applications x WHERE x.assigned_driver_id=d.id AND x.status IN ('assigned','outside')) ORDER BY d.driver_name")->fetchAll();
}
function availableVehicles(PDO $pdo): array {
    return $pdo->query("SELECT v.* FROM vehicles v WHERE v.status='available' AND NOT EXISTS (SELECT 1 FROM applications x WHERE x.assigned_vehicle_id=v.id AND x.status IN ('assigned','outside')) ORDER BY v.car_name")->fetchAll();
}

if (isset($_GET['logout'])) { session_destroy(); header('Location: index.php'); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'login') {
            if (defined('YPC_SSO_ENABLED') && YPC_SSO_ENABLED) { header('Location: '.rtrim(YPC_PORTAL_URL,'/').'/auth.php?action=login&next=carpass'); exit; }
            $s=$pdo->prepare('SELECT * FROM users WHERE username=? AND is_active=1 LIMIT 1');
            $s->execute([trim($_POST['username'] ?? '')]); $u=$s->fetch();
            if ($u && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
                session_regenerate_id(true); $_SESSION['user']=['id'=>(int)$u['id'],'name'=>$u['full_name'],'role'=>$u['role'],'department'=>$u['department'],'manager_id'=>(int)($u['manager_id']??0)];
                header('Location: index.php'); exit;
            }
            flash('Invalid username or password.');
        } elseif ($action === 'register') {
            if (defined('YPC_SSO_ENABLED') && YPC_SSO_ENABLED) throw new RuntimeException('Registration is managed centrally by YPC IT. Please contact IT for account activation.');
            $name=trim($_POST['full_name']??'');
            $username=trim($_POST['username']??'');
            $password=$_POST['password']??'';
            $department=trim($_POST['department']??'');
            if (strlen($name)<2 || strlen($username)<3 || strlen($password)<10) throw new RuntimeException('Enter your full name, a username with at least 3 characters, and a password with at least 10 characters.');
            $managerId=departmentManagerId($pdo,$department);
            $s=$pdo->prepare("INSERT INTO users(full_name,username,password_hash,role,department,manager_id) VALUES(?,?,?,'user',?,?)");
            $s->execute([$name,$username,password_hash($password,PASSWORD_DEFAULT),$department,$managerId]);
            flash('Registration successful. You can now sign in. Your account role is End User.');
        } elseif (!user()) {
            flash('Please sign in first.');
        } elseif ($action === 'application') {
            require_role(['user','superadmin','admin','manager']);
            $dept=trim($_POST['department'] ?? '');
            $from=trim($_POST['from_location'] ?? '');
            $to=trim($_POST['destination'] ?? '');
            $purpose=trim($_POST['purpose'] ?? '');
            $date=$_POST['application_date'] ?? date('Y-m-d');
            $time=$_POST['departure_time'] ?? '';
            if (!$dept || !$from || !$to || !$purpose || !$time) throw new RuntimeException('Complete all required application fields.');
            $managerId=departmentManagerId($pdo,$dept) ?: ((int)(user()['manager_id'] ?? 0) ?: null);
            if (!$managerId) { $mgr=$pdo->prepare("SELECT id FROM users WHERE role='manager' AND is_active=1 ORDER BY id LIMIT 1"); $mgr->execute(); $managerId=$mgr->fetchColumn() ?: null; }
            $ref='CAR-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $s=$pdo->prepare("INSERT INTO applications(reference_no,requester_id,department,application_date,from_location,destination,purpose,departure_time,gasoline,oil,others,others_detail,manager_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $s->execute([$ref,user()['id'],$dept,$date,$from,$to,$purpose,$time,isset($_POST['gasoline'])?1:0,isset($_POST['oil'])?1:0,isset($_POST['others'])?1:0,trim($_POST['others_detail']??''),$managerId]);
            $id=(int)$pdo->lastInsertId();
            if ($managerId) notify($pdo,(int)$managerId,"New vehicle application {$ref} requires your review.",$id);
            $admins=$pdo->query("SELECT id FROM users WHERE role IN ('admin','superadmin') AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
            foreach($admins as $aid) notify($pdo,(int)$aid,"New vehicle application {$ref} is awaiting Manager approval. Admin may approve as a fallback if the Department Manager is unavailable.",$id);
            flash("Application {$ref} submitted for Department Manager approval. Admin can also approve if the Manager is unavailable.");
        } elseif ($action === 'decision') {
            require_role(['manager','admin','superadmin']);
            $id=(int)$_POST['application_id']; $decision=$_POST['decision']??'';
            $s=$pdo->prepare("SELECT * FROM applications WHERE id=? AND status='pending_manager'"); $s->execute([$id]); $a=$s->fetch();
            if (!$a) throw new RuntimeException('Application is no longer pending.');
            if (user()['role']==='manager' && $a['manager_id'] && (int)$a['manager_id'] !== user()['id']) throw new RuntimeException('This application is assigned to another Manager. Admin can approve it if the Manager is unavailable.');
            if (!in_array($decision,['approve','reject'],true)) throw new RuntimeException('Invalid decision.');
            $status=$decision==='approve'?'pending_admin':'rejected';
            $remarks=trim($_POST['manager_remarks']??'');
            $q=$pdo->prepare('UPDATE applications SET status=?,manager_remarks=?,manager_decision_at=NOW() WHERE id=?');
            $q->execute([$status,$remarks,$id]);
            $decisionBy=user()['role']==='manager'?'Department Manager':'Admin';
            if ($decision==='approve') {
                $admins=$pdo->query("SELECT id FROM users WHERE role IN ('admin','superadmin') AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
                foreach($admins as $aid) if ((int)$aid !== user()['id']) notify($pdo,(int)$aid,"Application {$a['reference_no']} approved by {$decisionBy}; vehicle assignment required.",$id);
                notify($pdo,(int)$a['requester_id'],"Your Car Pass {$a['reference_no']} was approved by {$decisionBy} and is now awaiting vehicle assignment.",$id);
            } else notify($pdo,(int)$a['requester_id'],"Application {$a['reference_no']} was rejected by {$decisionBy}. ".$remarks,$id);
            flash($decisionBy.' decision saved.');
        } elseif ($action === 'assign') {
            require_role(['admin','superadmin']);
            $id=(int)$_POST['application_id']; $driver=(int)$_POST['driver_id']; $vehicle=(int)$_POST['vehicle_id'];
            $s=$pdo->prepare("SELECT * FROM applications WHERE id=? AND status='pending_admin'"); $s->execute([$id]); $a=$s->fetch();
            if (!$a) throw new RuntimeException('Application is not awaiting assignment.');
            $ds=$pdo->prepare("SELECT d.id FROM drivers d LEFT JOIN driver_attendance atd ON atd.driver_id=d.id AND atd.attendance_date=CURDATE() WHERE d.id=? AND d.active=1 AND COALESCE(atd.status,'present')='present' AND NOT EXISTS(SELECT 1 FROM applications x WHERE x.assigned_driver_id=d.id AND x.status IN ('assigned','outside'))");
            $ds->execute([$driver]); if (!$ds->fetchColumn()) throw new RuntimeException('Selected driver is not available or present.');
            $vs=$pdo->prepare("SELECT id FROM vehicles v WHERE id=? AND status='available' AND NOT EXISTS(SELECT 1 FROM applications x WHERE x.assigned_vehicle_id=v.id AND x.status IN ('assigned','outside'))");
            $vs->execute([$vehicle]); if (!$vs->fetchColumn()) throw new RuntimeException('Selected vehicle is not available.');
            $q=$pdo->prepare("UPDATE applications SET assigned_driver_id=?,assigned_vehicle_id=?,assigned_by=?,assigned_at=NOW(),status='assigned' WHERE id=?");
            $q->execute([$driver,$vehicle,user()['id'],$id]);
            notify($pdo,(int)$a['requester_id'],"Your application {$a['reference_no']} has been assigned a vehicle and driver.",$id);
            $guards=$pdo->query("SELECT id FROM users WHERE role IN ('guard','superadmin') AND is_active=1")->fetchAll(PDO::FETCH_COLUMN);
            foreach($guards as $gid) notify($pdo,(int)$gid,"Vehicle assignment {$a['reference_no']} is ready for Gate Out.",$id);
            flash('Vehicle and driver assigned. Request is now visible to Guard.');
        } elseif ($action === 'gate_out') {
            require_role(['guard','admin','superadmin']);
            $id=(int)$_POST['application_id']; $km=(float)$_POST['gate_out_km'];
            if ($km<0) throw new RuntimeException('Enter a valid odometer reading.');
            $s=$pdo->prepare("UPDATE applications SET status='outside',gate_out_time=NOW(),gate_out_km=?,gate_out_by=? WHERE id=? AND status='assigned'");
            $s->execute([$km,user()['id'],$id]); if (!$s->rowCount()) throw new RuntimeException('Request is not awaiting Gate Out.');
            $q=$pdo->prepare('SELECT assigned_driver_id FROM applications WHERE id=?');$q->execute([$id]);$did=(int)$q->fetchColumn();
            $att=$pdo->prepare("INSERT INTO driver_attendance(driver_id,attendance_date,status,updated_by) VALUES(?,CURDATE(),'on_trip',?) ON DUPLICATE KEY UPDATE status='on_trip',updated_by=VALUES(updated_by)");
            $att->execute([$did,user()['id']]);
            flash('Gate Out recorded. Vehicle is now marked outside.');
        } elseif ($action === 'gate_in') {
            require_role(['guard','admin','superadmin']);
            $id=(int)$_POST['application_id']; $km=(float)$_POST['gate_in_km'];
            $s=$pdo->prepare("SELECT * FROM applications WHERE id=? AND status='outside'");$s->execute([$id]);$a=$s->fetch();
            if (!$a) throw new RuntimeException('Vehicle is not currently outside for this request.');
            if ($km<(float)$a['gate_out_km']) throw new RuntimeException('Arrival odometer cannot be lower than departure odometer.');
            $q=$pdo->prepare("UPDATE applications SET status='completed',gate_in_time=NOW(),gate_in_km=?,gate_in_by=? WHERE id=?");
            $q->execute([$km,user()['id'],$id]);
            $att=$pdo->prepare("INSERT INTO driver_attendance(driver_id,attendance_date,status,updated_by) VALUES(?,CURDATE(),'present',?) ON DUPLICATE KEY UPDATE status='present',updated_by=VALUES(updated_by)");
            $att->execute([(int)$a['assigned_driver_id'],user()['id']]);
            notify($pdo,(int)$a['requester_id'],"Vehicle trip {$a['reference_no']} has been completed.",$id);
            flash('Gate In recorded. Trip completed and vehicle/driver released.');
        } elseif ($action === 'add_vehicle') {
            require_role(['admin','superadmin']);
            $s=$pdo->prepare('INSERT INTO vehicles(car_name,brand,model_year,plate_no,vehicle_type,fuel_type) VALUES(?,?,?,?,?,?)');
            $s->execute([trim($_POST['car_name']),trim($_POST['brand']??''),trim($_POST['model_year']??''),strtoupper(trim($_POST['plate_no'])),trim($_POST['vehicle_type']??''),trim($_POST['fuel_type']??'')]);
            flash('Vehicle registered.');
        } elseif ($action === 'vehicle_status') {
            require_role(['admin','superadmin']);
            $status=$_POST['vehicle_status']??'';
            if (!in_array($status,['available','maintenance','inactive'],true)) throw new RuntimeException('Invalid vehicle status.');
            $s=$pdo->prepare("UPDATE vehicles SET status=? WHERE id=?");$s->execute([$status,(int)$_POST['vehicle_id']]);flash('Vehicle status updated.');
        } elseif ($action === 'edit_vehicle') {
            require_role(['admin','superadmin']);
            $s=$pdo->prepare('UPDATE vehicles SET car_name=?,brand=?,model_year=?,plate_no=?,vehicle_type=?,fuel_type=? WHERE id=?');
            $s->execute([trim($_POST['car_name']),trim($_POST['brand']??''),trim($_POST['model_year']??''),strtoupper(trim($_POST['plate_no'])),trim($_POST['vehicle_type']??''),trim($_POST['fuel_type']??''),(int)$_POST['vehicle_id']]);
            flash('Vehicle details updated.');
        } elseif ($action === 'delete_vehicle') {
            require_role(['admin','superadmin']);
            $id=(int)$_POST['vehicle_id'];
            $q=$pdo->prepare("SELECT COUNT(*) FROM applications WHERE assigned_vehicle_id=? AND status IN ('assigned','outside')");$q->execute([$id]);
            if ((int)$q->fetchColumn()>0) throw new RuntimeException('Vehicle is currently assigned or outside.');
            $pdo->prepare("UPDATE vehicles SET status='inactive' WHERE id=?")->execute([$id]);flash('Vehicle deactivated; trip history preserved.');
        } elseif ($action === 'add_driver') {
            require_role(['admin','superadmin']);
            $s=$pdo->prepare('INSERT INTO drivers(driver_name,employee_id,contact_no,license_no,license_expiry) VALUES(?,?,?,?,?)');
            $s->execute([trim($_POST['driver_name']),trim($_POST['employee_id']??''),trim($_POST['contact_no']??''),trim($_POST['license_no']??''),$_POST['license_expiry']?:null]);
            flash('Driver registered.');
        } elseif ($action === 'edit_driver') {
            require_role(['admin','superadmin']);
            $s=$pdo->prepare('UPDATE drivers SET driver_name=?,employee_id=?,contact_no=?,license_no=?,license_expiry=? WHERE id=?');
            $s->execute([trim($_POST['driver_name']),trim($_POST['employee_id']??''),trim($_POST['contact_no']??''),trim($_POST['license_no']??''),($_POST['license_expiry']??'')?:null,(int)$_POST['driver_id']]);
            flash('Driver details updated.');
        } elseif ($action === 'delete_driver') {
            require_role(['admin','superadmin']);
            $id=(int)$_POST['driver_id'];
            $q=$pdo->prepare("SELECT COUNT(*) FROM applications WHERE assigned_driver_id=? AND status IN ('assigned','outside')");$q->execute([$id]);
            if ((int)$q->fetchColumn()>0) throw new RuntimeException('Driver is assigned to an active trip.');
            $pdo->prepare('UPDATE drivers SET active=0 WHERE id=?')->execute([$id]);flash('Driver deactivated; attendance and trip history preserved.');
        } elseif ($action === 'attendance') {
            require_role(['admin','superadmin']);
            $s=$pdo->prepare("INSERT INTO driver_attendance(driver_id,attendance_date,status,remarks,updated_by) VALUES(?,CURDATE(),?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),remarks=VALUES(remarks),updated_by=VALUES(updated_by)");
            $s->execute([(int)$_POST['driver_id'],$_POST['attendance_status'],trim($_POST['remarks']??''),user()['id']]);flash('Driver attendance updated.');
        } elseif ($action === 'add_department') {
            require_role(['admin','superadmin']);
            $name=trim($_POST['department_name']??''); $managerId=(int)($_POST['department_manager_id']??0);
            if (strlen($name)<2) throw new RuntimeException('Department name must contain at least 2 characters.');
            if ($managerId) { $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1"); $q->execute([$managerId]); if (!$q->fetchColumn()) throw new RuntimeException('Select an active Manager account.'); }
            $s=$pdo->prepare('INSERT INTO departments(department_name,manager_id) VALUES(?,?)'); $s->execute([$name,$managerId?:null]);
            if ($managerId) { $q=$pdo->prepare('UPDATE users SET manager_id=? WHERE department=? AND is_active=1 AND id<>?'); $q->execute([$managerId,$name,$managerId]); }
            flash('Department created and Manager assigned.');
        } elseif ($action === 'edit_department') {
            require_role(['admin','superadmin']);
            $id=(int)($_POST['department_id']??0); $name=trim($_POST['department_name']??''); $managerId=(int)($_POST['department_manager_id']??0);
            if ($id<1 || strlen($name)<2) throw new RuntimeException('Enter a valid department name.');
            if ($managerId) { $q=$pdo->prepare("SELECT id FROM users WHERE id=? AND role='manager' AND is_active=1"); $q->execute([$managerId]); if (!$q->fetchColumn()) throw new RuntimeException('Select an active Manager account.'); }
            $q=$pdo->prepare('SELECT department_name FROM departments WHERE id=?'); $q->execute([$id]); $oldName=$q->fetchColumn();
            if (!$oldName) throw new RuntimeException('Department not found.');
            $pdo->prepare('UPDATE departments SET department_name=?,manager_id=? WHERE id=?')->execute([$name,$managerId?:null,$id]);
            $pdo->prepare('UPDATE users SET department=?,manager_id=? WHERE department=? AND (? IS NULL OR id<>?)')->execute([$name,$managerId?:null,$oldName,$managerId?:null,$managerId]);
            $pdo->prepare("UPDATE applications SET department=?,manager_id=? WHERE department=? AND status='pending_manager'")->execute([$name,$managerId?:null,$oldName]);
            flash('Department and assigned Manager updated.');
        } elseif ($action === 'add_user') {
            require_role(['admin','superadmin']);
            $role=$_POST['role']??'user';
            $allowed=user()['role']==='superadmin'?['user','manager','admin','guard','superadmin']:['user','manager','admin','guard'];
            if (!in_array($role,$allowed,true)) throw new RuntimeException('You cannot create that role.');
            $password=$_POST['password']??'';
            if (strlen(trim($_POST['full_name']??''))<2 || strlen(trim($_POST['username']??''))<3 || strlen($password)<10) throw new RuntimeException('Name, username (3+ characters), and password (10+ characters) are required.');
            $department=trim($_POST['department']??''); $managerId=departmentManagerId($pdo,$department) ?: ((int)($_POST['manager_id']??0) ?: null);
            $s=$pdo->prepare('INSERT INTO users(full_name,username,password_hash,role,department,manager_id) VALUES(?,?,?,?,?,?)');
            $s->execute([trim($_POST['full_name']),trim($_POST['username']),password_hash($password,PASSWORD_DEFAULT),$role,$department,$managerId]);flash('User account created.');
        } elseif ($action === 'edit_user') {
            require_role(['admin','superadmin']);
            $id=(int)($_POST['user_id']??0);$q=$pdo->prepare('SELECT role FROM users WHERE id=? AND is_active=1');$q->execute([$id]);$oldRole=$q->fetchColumn();
            if (!$oldRole || $id===user()['id']) throw new RuntimeException('Account not found, inactive, or protected as your own account.');
            if ($oldRole==='superadmin') throw new RuntimeException('Admin cannot edit a Superuser account.');
            $role=$_POST['role']??'user';$allowed=user()['role']==='superadmin'?['user','manager','admin','guard','superadmin']:['user','manager','admin','guard'];
            if (!in_array($role,$allowed,true)) throw new RuntimeException('You cannot assign that role.');
            $department=trim($_POST['department']??''); $managerId=departmentManagerId($pdo,$department) ?: ((int)($_POST['manager_id']??0) ?: null);
            $sql='UPDATE users SET full_name=?,username=?,department=?,role=?,manager_id=?';$p=[trim($_POST['full_name']),trim($_POST['username']),$department,$role,$managerId];
            if (($_POST['password']??'')!=='') {if(strlen($_POST['password'])<10) throw new RuntimeException('Password must be at least 10 characters.');$sql.=',password_hash=?';$p[]=password_hash($_POST['password'],PASSWORD_DEFAULT);}
            $sql.=' WHERE id=?';$p[]=$id;$pdo->prepare($sql)->execute($p);
            if ($oldRole==='manager' && $role!=='manager') { $pdo->prepare('UPDATE departments SET manager_id=NULL WHERE manager_id=?')->execute([$id]); $pdo->prepare('UPDATE users SET manager_id=NULL WHERE manager_id=?')->execute([$id]); $pdo->prepare("UPDATE applications SET manager_id=NULL WHERE manager_id=? AND status='pending_manager'")->execute([$id]); }
            flash('User account updated.');
        } elseif ($action === 'delete_user') {
            require_role(['admin','superadmin']);$id=(int)($_POST['user_id']??0);
            if($id===user()['id']) throw new RuntimeException('You cannot deactivate your own account.');
            $q=$pdo->prepare('SELECT role FROM users WHERE id=? AND is_active=1');$q->execute([$id]);$target=$q->fetchColumn();
            if(!$target || $target==='superadmin') throw new RuntimeException('You cannot deactivate this account.');
            $pdo->prepare('UPDATE users SET is_active=0 WHERE id=?')->execute([$id]);flash('User account deactivated.');
        } elseif ($action === 'promote_manager') {
            require_role(['admin','superadmin']);
            $id=(int)($_POST['user_id']??0);
            $s=$pdo->prepare("UPDATE users SET role='manager' WHERE id=? AND role='user' AND is_active=1");
            $s->execute([$id]);
            if (!$s->rowCount()) throw new RuntimeException('Only an active End User account can be promoted.');
            flash('User successfully promoted to Manager.');
        } elseif ($action === 'mark_read') {
            $s=$pdo->prepare('UPDATE notifications SET is_read=1 WHERE user_id=?');$s->execute([user()['id']]);flash('Notifications marked as read.');
        }
    } catch (Throwable $e) { flash($e instanceof PDOException ? 'Unable to save. Check required fields and ensure the selected record is unique.' : $e->getMessage()); }
    header('Location: index.php'); exit;
}

$me=user();
if (defined('YPC_SSO_ENABLED') && YPC_SSO_ENABLED && $me && ($_SESSION['auth_source']??'')!=='ypc_sso') {
    $_SESSION=[]; session_destroy();
    header('Location: '.rtrim(YPC_PORTAL_URL,'/').'/auth.php?action=login&next=carpass'); exit;
}
$flash=$_SESSION['flash']??'';unset($_SESSION['flash']);
if (!$me):
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Carpass Login / Registration</title><style>body{font:15px Arial;background:#f3f8fd;display:grid;place-items:center;min-height:100vh;margin:0;position:relative}body:before{content:'';position:fixed;inset:0;background:url('assets/yumex-logo.svg') center/ min(68vw,650px) auto no-repeat;opacity:.045;pointer-events:none}.panel{position:relative;background:white;padding:32px;border-radius:15px;width:min(420px,92%);box-shadow:0 10px 35px #152b4518}input,button{width:100%;box-sizing:border-box;padding:12px;margin:8px 0;border:1px solid #ccd4df;border-radius:8px}button,.btn{background:#62a9e4;color:white;border:0;font-weight:bold;text-align:center;text-decoration:none;display:block;padding:12px;border-radius:8px;margin-top:8px}.secondary{background:#667085}.msg{color:#b42318}</style></head><body><div class="panel"><img src="assets/yumex-logo.svg" alt="Yumex" style="display:block;width:100%;max-width:300px;height:auto;margin:0 auto 18px"><h2>Yumex Vehicle Management</h2><p>Authority to Use Vehicle</p><?php if($flash):?><p class="msg"><?=h($flash)?></p><?php endif;?>
<?php if(defined('YPC_SSO_ENABLED') && YPC_SSO_ENABLED):?><p>Use your YPC account to access Carpass.</p><a class="btn" href="<?=h(rtrim(YPC_PORTAL_URL,'/').'/auth.php?action=login&next=carpass')?>">Sign in with YPC</a><p class="msg">Need an account? Contact IT.</p>
<?php elseif(($_GET['page']??'')==='register'):?><h3>Create End User Account</h3><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="register"><input name="full_name" placeholder="Full Name" required minlength="2"><input name="username" placeholder="Username (minimum 3 characters)" required minlength="3"><input name="department" placeholder="Department"><input type="password" name="password" placeholder="Password (minimum 10 characters)" required minlength="10"><button>Register</button></form><a class="btn secondary" href="index.php">Back to Sign In</a>
<?php else:?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="login"><input name="username" placeholder="Username" required><input type="password" name="password" placeholder="Password" required><button>Sign In</button></form><a class="btn secondary" href="index.php?page=register">Register New Account</a><?php endif;?></div></body></html><?php exit; endif;

$role=$me['role']; $today=date('Y-m-d');
$page=$_GET['page']??'dashboard';
$allowedPages=['dashboard','application','fleet','drivers','history','users'];
if (!in_array($page,$allowedPages,true)) $page='dashboard';
if ($role==='guard' && !in_array($page,['dashboard','history'],true)) $page='dashboard';
$historySort=$_GET['sort_by']??'application_date';
if (!in_array($historySort,['application_date','gate_out_time','gate_in_time'],true)) $historySort='application_date';
$historyDirection=strtolower($_GET['direction']??'desc')==='asc'?'ASC':'DESC';
$historyFrom=$_GET['from_date']??'';
$historyTo=$_GET['to_date']??'';
if (!in_array($role,['admin','superadmin']) && in_array($page,['fleet','drivers','users'],true)) $page='dashboard';
$notifications=$pdo->prepare('SELECT * FROM notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 8');$notifications->execute([$me['id']]);$notifs=$notifications->fetchAll();
$appsSql="SELECT a.*,u.full_name requester,d.driver_name,v.car_name,v.plate_no,go.full_name gate_out_guard,gi.full_name gate_in_guard FROM applications a JOIN users u ON u.id=a.requester_id LEFT JOIN drivers d ON d.id=a.assigned_driver_id LEFT JOIN vehicles v ON v.id=a.assigned_vehicle_id LEFT JOIN users go ON go.id=a.gate_out_by LEFT JOIN users gi ON gi.id=a.gate_in_by";
if ($role==='user') {$s=$pdo->prepare($appsSql." WHERE a.requester_id=? AND a.status IN ('pending_manager','pending_admin','assigned','outside') ORDER BY a.created_at DESC");$s->execute([$me['id']]);$apps=$s->fetchAll();}
elseif($role==='manager') {$s=$pdo->prepare($appsSql." WHERE a.status='pending_manager' AND (a.manager_id=? OR a.manager_id IS NULL) ORDER BY a.created_at");$s->execute([$me['id']]);$apps=$s->fetchAll();}
elseif($role==='guard') {$apps=$pdo->query($appsSql." WHERE a.status IN ('assigned','outside') ORDER BY a.created_at")->fetchAll();}
else {$apps=$pdo->query($appsSql." WHERE a.status IN ('pending_manager','pending_admin','assigned','outside') ORDER BY a.created_at DESC LIMIT 250")->fetchAll();}
$vehicles=$pdo->query('SELECT * FROM vehicles ORDER BY car_name')->fetchAll();
$drivers=$pdo->query('SELECT d.*,COALESCE(a.status,"present") attendance FROM drivers d LEFT JOIN driver_attendance a ON a.driver_id=d.id AND a.attendance_date=CURDATE() WHERE d.active=1 ORDER BY d.driver_name')->fetchAll();
$outside=(int)$pdo->query("SELECT COUNT(*) FROM applications WHERE status='outside'")->fetchColumn();
$availV=count(availableVehicles($pdo));$present=(int)$pdo->query("SELECT COUNT(*) FROM drivers d LEFT JOIN driver_attendance a ON a.driver_id=d.id AND a.attendance_date=CURDATE() WHERE d.active=1 AND COALESCE(a.status,'present')='present'")->fetchColumn();
$absent=(int)$pdo->query("SELECT COUNT(*) FROM driver_attendance WHERE attendance_date=CURDATE() AND status='absent'")->fetchColumn();
$pendingMgr=(int)$pdo->query("SELECT COUNT(*) FROM applications WHERE status='pending_manager'")->fetchColumn();
$pendingAdmin=(int)$pdo->query("SELECT COUNT(*) FROM applications WHERE status='pending_admin'")->fetchColumn();
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h(APP_NAME)?></title><style>
*{box-sizing:border-box}body{margin:0;background:#f3f8fd;color:#1d2939;font:14px Arial,sans-serif;position:relative}body:before{content:'';position:fixed;inset:0;background:url('assets/yumex-logo.svg') center 52%/min(68vw,650px) auto no-repeat;opacity:.045;pointer-events:none;z-index:0}.top,.wrap{position:relative;z-index:1}.top{background:#79b9e9;color:#12395c;padding:17px 24px;display:flex;justify-content:space-between;align-items:center}.wrap{max-width:1400px;margin:22px auto;padding:0 18px}.tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px}.tabs a{background:white;padding:10px 13px;border-radius:8px;color:#276b9f;text-decoration:none;border:1px solid #dce2ea}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:14px}.dashboard-columns{display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:16px;align-items:start}.dashboard-main,.dashboard-side{min-width:0}.dashboard-side .card{margin-bottom:16px}@media(max-width:900px){.dashboard-columns{grid-template-columns:1fr}}.card{background:white;border:1px solid #e2e7ee;border-radius:12px;padding:17px;margin-bottom:16px}.metric{font-size:28px;font-weight:bold;margin:8px 0}.muted{color:#667085}.row{display:flex;gap:12px;flex-wrap:wrap}.field{flex:1;min-width:180px}label{display:block;font-weight:bold;margin:9px 0 5px}input,select,textarea{width:100%;padding:10px;border:1px solid #cfd6e0;border-radius:7px;background:white}textarea{min-height:75px}button,.btn{display:inline-block;border:0;border-radius:7px;padding:10px 14px;background:#62a9e4;color:white;cursor:pointer;text-decoration:none;margin-top:8px}button.danger{background:#b42318}button.secondary{background:#667085}.msg{background:#fff4e5;padding:12px;border-radius:8px;margin-bottom:14px}.tablewrap{overflow:auto}table{width:100%;border-collapse:collapse;background:white}th,td{text-align:left;padding:10px;border-bottom:1px solid #eaecf0;vertical-align:top}th{background:#f8fafc;white-space:nowrap}.pill{display:inline-block;padding:4px 8px;border-radius:20px;background:#eef2f6;font-size:12px}.green{background:#dcfae6}.yellow{background:#fef0c7}.red{background:#fee4e2}.blue{background:#dbeafe}.check{display:inline-flex;align-items:center;gap:6px;margin-right:18px}.check input{width:auto}.small{font-size:12px}@media(max-width:650px){.top{padding:14px;display:block}.wrap{padding:0 10px}}
</style></head><body>
<header class="top"><div style="display:flex;align-items:center;gap:14px"><img src="assets/yumex-logo.svg" alt="Yumex" style="width:130px;height:auto"><div><strong>YUMEX PHILIPPINES CORPORATION</strong><div class="small">GENERAL AFFAIRS DEPARTMENT · AUTHORITY TO USE VEHICLE</div></div></div><div><?=h($me['name'])?> · <?=h(strtoupper($role))?> &nbsp; <a style="color:white" href="?logout=1">Logout</a></div></header>
<main class="wrap">
<?php if($flash):?><div class="msg"><?=h($flash)?></div><?php endif;?>
<nav class="tabs"><a href="index.php?page=dashboard">Dashboard</a><?php if(in_array($role,['user','manager','admin','superadmin'])):?><a href="index.php?page=application">New Car Pass Application</a><?php endif;?><?php if($role==='guard'):?><a href="index.php?page=history">Records / History</a><?php endif;?><?php if(in_array($role,['admin','superadmin'])):?><a href="index.php?page=fleet">Vehicle Management</a><a href="index.php?page=drivers">Driver Management</a><a href="index.php?page=history">Application / Trip History</a><a href="index.php?page=dashboard#outside">Vehicles Outside</a><a href="index.php?page=dashboard#available">Available Vehicles</a><a href="index.php?page=users">User Accounts</a><?php endif;?><a href="#notifications">Notifications (<?=count(array_filter($notifs,fn($n)=>!$n['is_read']))?>)</a></nav>
<?php if($page==='dashboard'):?>
<section id="dashboard">
<div class="grid">
<?php if(in_array($role,['admin','superadmin'])):?>
<div class="card"><div class="muted">Vehicles Outside</div><div class="metric"><?=$outside?></div></div>
<div class="card"><div class="muted">Available Vehicles</div><div class="metric"><?=$availV?></div></div>
<div class="card"><div class="muted">Drivers Present</div><div class="metric"><?=$present?></div></div>
<div class="card"><div class="muted">Drivers Absent</div><div class="metric"><?=$absent?></div></div>
<div class="card"><div class="muted">Pending Manager Approval</div><div class="metric"><?=$pendingMgr?></div></div>
<div class="card"><div class="muted">Pending Admin Assignment</div><div class="metric"><?=$pendingAdmin?></div></div>
<?php else:?><div class="card"><div class="muted">My / Assigned Active Applications</div><div class="metric"><?=count($apps)?></div></div><?php endif;?>
</div>
<?php if(in_array($role,['admin','superadmin'])):?>
<div class="dashboard-columns">
<div class="dashboard-main">
<div class="card"><h3>Vehicle Applications – Active & Scheduled</h3><div class="tablewrap"><table><thead><tr><th>Reference / Date</th><th>Requester / Department</th><th>Route / Purpose</th><th>Departure</th><th>Vehicle / Driver</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($apps as $a):?><tr><td><strong><?=h($a['reference_no'])?></strong><br><?=h($a['application_date'])?></td><td><?=h($a['requester'])?><br><span class="muted"><?=h($a['department'])?></span></td><td><?=h($a['from_location'])?> → <?=h($a['destination'])?><br><span class="muted"><?=h($a['purpose'])?></span></td><td><?=h(substr($a['departure_time'],0,5))?></td><td><?=h($a['car_name']??'Not assigned')?> <?=h($a['plate_no']??'')?><br><?=h($a['driver_name']??'')?></td><td><span class="pill <?=in_array($a['status'],['pending_admin','assigned'])?'green':'yellow'?>"><?=h(str_replace('_',' ',$a['status']))?></span><?php if($a['manager_remarks']):?><div class="small muted">Approval remarks: <?=h($a['manager_remarks'])?></div><?php endif;?></td><td>
<a class="btn" href="print.php?id=<?=$a['id']?>" target="_blank">View / Print Form</a>
<?php if($a['status']==='pending_manager'):?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="decision"><input type="hidden" name="application_id" value="<?=$a['id']?>"><input name="manager_remarks" placeholder="Optional approval / rejection remarks (Admin fallback)"><button name="decision" value="approve">Approve (Admin)</button><button class="danger" name="decision" value="reject">Reject (Admin)</button></form>
<?php elseif($a['status']==='pending_admin'):?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="assign"><input type="hidden" name="application_id" value="<?=$a['id']?>"><select name="driver_id" required><option value="">Select available driver</option><?php foreach(availableDrivers($pdo) as $d):?><option value="<?=$d['id']?>"><?=h($d['driver_name'])?></option><?php endforeach;?></select><select name="vehicle_id" required><option value="">Select available vehicle</option><?php foreach(availableVehicles($pdo) as $v):?><option value="<?=$v['id']?>"><?=h($v['car_name'].' / '.$v['plate_no'])?></option><?php endforeach;?></select><button>Assign & Send to Guard</button></form>
<?php elseif($a['status']==='assigned'):?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="gate_out"><input type="hidden" name="application_id" value="<?=$a['id']?>"><input type="number" step="0.1" min="0" name="gate_out_km" placeholder="Starting KM" required><div class="small muted">Recorded by: <strong><?=h($me['name'])?></strong></div><button>Confirm Gate Out</button></form>
<?php elseif($a['status']==='outside'):?><div class="small">Out: <?=h($a['gate_out_time'])?><br>Start KM: <?=h($a['gate_out_km'])?><br>Gate Out By: <strong><?=h($a['gate_out_guard']??'—')?></strong></div><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="gate_in"><input type="hidden" name="application_id" value="<?=$a['id']?>"><input type="number" step="0.1" min="0" name="gate_in_km" placeholder="Ending KM" required><div class="small muted">Recorded by: <strong><?=h($me['name'])?></strong></div><button>Confirm Gate In</button></form>
<?php endif;?></td></tr><?php endforeach;?><?php if(!$apps):?><tr><td colspan="7" class="muted">No active or scheduled vehicle applications.</td></tr><?php endif;?></tbody></table></div></div>
<section id="outside" class="card"><h3>Vehicles Outside</h3><div class="tablewrap"><table><tr><th>Reference</th><th>Vehicle / Plate</th><th>Authorized Driver</th><th>Destination</th><th>Gate Out</th><th>Starting KM</th></tr><?php $outsideRows=$pdo->query($appsSql." WHERE a.status='outside' ORDER BY a.gate_out_time DESC")->fetchAll();foreach($outsideRows as $x):?><tr><td><?=h($x['reference_no'])?></td><td><?=h($x['car_name'].' / '.$x['plate_no'])?></td><td><?=h($x['driver_name'])?></td><td><?=h($x['destination'])?></td><td><?=h($x['gate_out_time'])?></td><td><?=h($x['gate_out_km'])?></td></tr><?php endforeach;?><?php if(!$outsideRows):?><tr><td colspan="6">No vehicles are currently outside.</td></tr><?php endif;?></table></div></section>
</div>
<aside class="dashboard-side">
<section class="card"><h3>Available Drivers</h3><div class="tablewrap"><table><tr><th>Driver Name</th><th>Employee ID</th></tr><?php $adminAvailableDrivers=availableDrivers($pdo);foreach($adminAvailableDrivers as $gd):?><tr><td><?=h($gd['driver_name'])?></td><td><?=h($gd['employee_id'])?></td></tr><?php endforeach;?><?php if(!$adminAvailableDrivers):?><tr><td colspan="2">No drivers currently available.</td></tr><?php endif;?></table></div></section>
<section class="card"><h3>Available Vehicles</h3><div class="tablewrap"><table><tr><th>Vehicle</th><th>Plate No.</th><th>Type</th></tr><?php $adminAvailableVehicles=availableVehicles($pdo);foreach($adminAvailableVehicles as $gv):?><tr><td><?=h($gv['car_name'])?></td><td><?=h($gv['plate_no'])?></td><td><?=h($gv['vehicle_type'])?></td></tr><?php endforeach;?><?php if(!$adminAvailableVehicles):?><tr><td colspan="3">No vehicles currently available.</td></tr><?php endif;?></table></div></section>
</aside></div>
<?php else:?>
<?php if($role==='guard'):?><div class="grid"><div class="card"><h3>Available Drivers</h3><div class="tablewrap"><table><tr><th>Driver Name</th><th>Employee ID</th></tr><?php $guardDrivers=availableDrivers($pdo);foreach($guardDrivers as $gd):?><tr><td><?=h($gd['driver_name'])?></td><td><?=h($gd['employee_id'])?></td></tr><?php endforeach;?><?php if(!$guardDrivers):?><tr><td colspan="2">No drivers currently available.</td></tr><?php endif;?></table></div></div><div class="card"><h3>Available Vehicles</h3><div class="tablewrap"><table><tr><th>Vehicle</th><th>Plate No.</th><th>Type</th></tr><?php $guardVehicles=availableVehicles($pdo);foreach($guardVehicles as $gv):?><tr><td><?=h($gv['car_name'])?></td><td><?=h($gv['plate_no'])?></td><td><?=h($gv['vehicle_type'])?></td></tr><?php endforeach;?><?php if(!$guardVehicles):?><tr><td colspan="3">No vehicles currently available.</td></tr><?php endif;?></table></div></div></div><?php endif;?>
<div class="card"><h3><?= $role==='manager'?'Applications Awaiting Your Review':($role==='guard'?'Gate Out / Gate In Queue':'My Active Applications')?></h3><div class="tablewrap"><table><thead><tr><th>Reference / Date</th><th>Requester / Department</th><th>Route / Purpose</th><th>Departure</th><th>Vehicle / Driver</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($apps as $a):?><tr><td><strong><?=h($a['reference_no'])?></strong><br><?=h($a['application_date'])?></td><td><?=h($a['requester'])?><br><span class="muted"><?=h($a['department'])?></span></td><td><?=h($a['from_location'])?> → <?=h($a['destination'])?><br><span class="muted"><?=h($a['purpose'])?></span></td><td><?=h(substr($a['departure_time'],0,5))?></td><td><?=h($a['car_name']??'Not assigned')?> <?=h($a['plate_no']??'')?><br><?=h($a['driver_name']??'')?></td><td><span class="pill <?=in_array($a['status'],['pending_admin','assigned'])?'green':(in_array($a['status'],['rejected','cancelled'])?'red':'yellow')?>"><?=h(str_replace('_',' ',$a['status']))?></span><?php if($a['manager_remarks']):?><div class="small muted">Approval remarks: <?=h($a['manager_remarks'])?></div><?php endif;?></td><td><a class="btn" href="print.php?id=<?=$a['id']?>" target="_blank">View / Print Form</a>
<?php if(in_array($role,['manager','admin','superadmin']) && $a['status']==='pending_manager' && ($role!=='manager' || !$a['manager_id'] || (int)$a['manager_id']===(int)$me['id'])):?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="decision"><input type="hidden" name="application_id" value="<?=$a['id']?>"><input name="manager_remarks" placeholder="<?=in_array($role,['admin','superadmin'])?'Optional approval / rejection remarks (Admin fallback)':'Optional remarks'?>"><button name="decision" value="approve">Approve<?=in_array($role,['admin','superadmin'])?' (Admin)':''?></button><button class="danger" name="decision" value="reject">Reject<?=in_array($role,['admin','superadmin'])?' (Admin)':''?></button></form>
<?php elseif(in_array($role,['admin','superadmin']) && $a['status']==='pending_admin'):?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="assign"><input type="hidden" name="application_id" value="<?=$a['id']?>"><select name="driver_id" required><option value="">Select available driver</option><?php foreach(availableDrivers($pdo) as $d):?><option value="<?=$d['id']?>"><?=h($d['driver_name'])?></option><?php endforeach;?></select><select name="vehicle_id" required><option value="">Select available vehicle</option><?php foreach(availableVehicles($pdo) as $v):?><option value="<?=$v['id']?>"><?=h($v['car_name'].' / '.$v['plate_no'])?></option><?php endforeach;?></select><button>Assign & Send to Guard</button></form>
<?php elseif(in_array($role,['guard','admin','superadmin']) && $a['status']==='assigned'):?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="gate_out"><input type="hidden" name="application_id" value="<?=$a['id']?>"><input type="number" step="0.1" min="0" name="gate_out_km" placeholder="Starting KM" required><div class="small muted">Recorded by: <strong><?=h($me['name'])?></strong></div><button>Confirm Gate Out</button></form>
<?php elseif(in_array($role,['guard','admin','superadmin']) && $a['status']==='outside'):?><div class="small">Out: <?=h($a['gate_out_time'])?><br>Start KM: <?=h($a['gate_out_km'])?><br>Gate Out By: <strong><?=h($a['gate_out_guard']??'—')?></strong><br>Gate In By: <strong><?=h($me['name'])?></strong></div><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="gate_in"><input type="hidden" name="application_id" value="<?=$a['id']?>"><input type="number" step="0.1" min="0" name="gate_in_km" placeholder="Ending KM" required><div class="small muted">Recorded by: <strong><?=h($me['name'])?></strong></div><button>Confirm Gate In</button></form>
<?php else:?><span class="muted">—</span><?php endif;?></td></tr><?php endforeach;?><?php if(!$apps):?><tr><td colspan="7" class="muted">No active applications to display.</td></tr><?php endif;?></tbody></table></div></div>
<?php endif;?>
</section><?php endif;?>
<?php if($page==='application' && in_array($role,['user','manager','admin','superadmin'])):?>
<section id="application" class="card"><h3>Authority to Use Vehicle – New Application</h3><div class="muted small">Complete the application fields. Vehicle, Authorized Driver and Plate No. will be assigned by Admin after Department Manager or Admin approval.</div><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="application">
<div class="row"><div class="field"><label>Requesting Division / Department</label><select name="department" required><option value="">Select Department</option><?php foreach($pdo->query("SELECT department_name FROM departments WHERE is_active=1 ORDER BY department_name") as $dopt):?><option value="<?=h($dopt['department_name'])?>" <?=($me['department']??'')===$dopt['department_name']?'selected':''?>><?=h($dopt['department_name'])?></option><?php endforeach;?></select></div><div class="field"><label>Date of Application</label><input type="date" name="application_date" value="<?=$today?>" required></div><div class="field"><label>Prepared By</label><input value="<?=h($me['name'])?>" disabled></div></div>
<div class="row"><div class="field"><label>FROM</label><input name="from_location" value="F1" placeholder="Starting location" required></div><div class="field"><label>TO / Destination</label><input name="destination" placeholder="Destination" required></div></div>
<label>Purpose / Remarks</label><textarea name="purpose" required placeholder="Reason for the trip / transportation request"></textarea>
<div class="row"><div class="field"><label>Departure Time</label><input type="time" name="departure_time" required></div></div>
<label>Requirements</label><label class="check"><input type="checkbox" name="gasoline" value="1"> Gasoline</label><label class="check"><input type="checkbox" name="oil" value="1"> Oil</label><label class="check"><input type="checkbox" name="others" value="1" id="othercheck"> Others</label><input name="others_detail" id="otherdetail" placeholder="Specify other requirements"><button>Submit Application</button></form></section><?php endif;?>

<?php if($page==='fleet' && in_array($role,['admin','superadmin'])):?>
<section id="fleet" class="card"><h3>Vehicle Registration</h3><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="add_vehicle"><div class="row"><div class="field"><label>Car Name / Model</label><input name="car_name" required></div><div class="field"><label>Brand</label><input name="brand"></div><div class="field"><label>Year Model</label><input name="model_year"></div><div class="field"><label>Plate No.</label><input name="plate_no" required></div></div><div class="row"><div class="field"><label>Vehicle Type</label><input name="vehicle_type" placeholder="SUV, Sedan, Van, Pickup"></div><div class="field"><label>Fuel Type</label><select name="fuel_type"><option>Gasoline</option><option>Diesel</option><option>Hybrid</option><option>Electric</option></select></div></div><button>Register Vehicle</button></form><div class="tablewrap"><table><tr><th>Vehicle Details</th><th>Management</th></tr><?php foreach($vehicles as $v):?><tr><td><form method="post" class="row"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="edit_vehicle"><input type="hidden" name="vehicle_id" value="<?=$v['id']?>"><div class="field"><label>Car / Model</label><input name="car_name" value="<?=h($v['car_name'])?>" required></div><div class="field"><label>Brand</label><input name="brand" value="<?=h($v['brand'])?>"></div><div class="field"><label>Year</label><input name="model_year" value="<?=h($v['model_year'])?>"></div><div class="field"><label>Plate</label><input name="plate_no" value="<?=h($v['plate_no'])?>" required></div><div class="field"><label>Type</label><input name="vehicle_type" value="<?=h($v['vehicle_type'])?>"></div><div class="field"><label>Fuel</label><input name="fuel_type" value="<?=h($v['fuel_type'])?>"></div><button class="secondary">Save Changes</button></form><p>Status: <?=h($v['status'])?></p><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="vehicle_status"><input type="hidden" name="vehicle_id" value="<?=$v['id']?>"><select name="vehicle_status"><option value="available">Available</option><option value="maintenance">Maintenance</option><option value="inactive">Inactive</option></select><button class="secondary">Update Status</button></form></td><td><form method="post" onsubmit="return confirm('Deactivate this vehicle?');"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="delete_vehicle"><input type="hidden" name="vehicle_id" value="<?=$v['id']?>"><button class="secondary" <?=$v['status']==='inactive'?'disabled':''?>>Delete / Deactivate</button></form></td></tr><?php endforeach;?></table></div></section><?php endif;?>
<?php if($page==='drivers' && in_array($role,['admin','superadmin'])):?>
<section id="drivers" class="card"><h3>Driver Registration & Attendance</h3><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="add_driver"><div class="row"><div class="field"><label>Driver Name</label><input name="driver_name" required></div><div class="field"><label>Employee ID</label><input name="employee_id"></div><div class="field"><label>Contact Number</label><input name="contact_no"></div><div class="field"><label>License Number</label><input name="license_no"></div><div class="field"><label>License Expiration</label><input type="date" name="license_expiry"></div></div><button>Register Driver</button></form><div class="tablewrap"><table><tr><th>Driver Details</th><th>Attendance</th><th>Management</th></tr><?php foreach($drivers as $d):?><tr><td><form method="post" class="row"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="edit_driver"><input type="hidden" name="driver_id" value="<?=$d['id']?>"><div class="field"><label>Driver Name</label><input name="driver_name" value="<?=h($d['driver_name'])?>" required></div><div class="field"><label>Employee ID</label><input name="employee_id" value="<?=h($d['employee_id'])?>"></div><div class="field"><label>Contact</label><input name="contact_no" value="<?=h($d['contact_no'])?>"></div><div class="field"><label>License Number</label><input name="license_no" value="<?=h($d['license_no'])?>"></div><div class="field"><label>License Expiry</label><input type="date" name="license_expiry" value="<?=h($d['license_expiry'])?>"></div><button class="secondary">Save Driver</button></form></td><td><?=h($d['attendance'])?><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="attendance"><input type="hidden" name="driver_id" value="<?=$d['id']?>"><select name="attendance_status"><?php foreach(['present','absent','on_trip','off_duty','leave'] as $st):?><option value="<?=$st?>" <?=$d['attendance']===$st?'selected':''?>><?=ucwords(str_replace('_',' ',$st))?></option><?php endforeach;?></select><input name="remarks" placeholder="Optional remarks"><button class="secondary">Save Attendance</button></form></td><td><form method="post" onsubmit="return confirm('Deactivate this driver?');"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="delete_driver"><input type="hidden" name="driver_id" value="<?=$d['id']?>"><button class="secondary">Delete / Deactivate</button></form></td></tr><?php endforeach;?></table></div></section>
<section id="attendance" class="card"><h3>Driver Attendance & Availability</h3><div class="tablewrap"><table><tr><th>Driver</th><th>Employee ID</th><th>Today's Status</th><th>Assignment Availability</th></tr><?php foreach($drivers as $x):?><tr><td><?=h($x['driver_name'])?></td><td><?=h($x['employee_id'])?></td><td><?=h(ucwords(str_replace('_',' ',$x['attendance'])))?></td><td><?=($x['attendance']==='present'?'Present – check trip assignment':'Not available for assignment')?></td></tr><?php endforeach;?></table></div></section><?php endif;?>
<?php if($page==='history' && in_array($role,['admin','superadmin'])):?>
<section id="reports" class="card"><h3>Trip History / Reports</h3><form method="post" action="print.php" target="_blank" class="row"><div class="muted">Select up to four different forms to print together.</div><div class="tablewrap"><table><tr><th>Select</th><th>Reference</th><th>Requester</th><th>Vehicle / Driver</th><th>Gate Out</th><th>Gate In</th><th>KM Out</th><th>KM In</th><th>Distance</th></tr><?php $hist=$pdo->query($appsSql." WHERE a.status='completed' ORDER BY a.gate_in_time DESC LIMIT 500")->fetchAll();foreach($hist as $x):?><tr><td><input type="checkbox" class="admin-print-choice" name="ids[]" value="<?=$x['id']?>"></td><td><a href="print.php?id=<?=$x['id']?>" target="_blank"><?=h($x['reference_no'])?></a></td><td><?=h($x['requester'])?></td><td><?=h($x['car_name'].' / '.$x['driver_name'])?></td><td><?=h($x['gate_out_time'])?></td><td><?=h($x['gate_in_time'])?></td><td><?=h($x['gate_out_km'])?></td><td><?=h($x['gate_in_km'])?></td><td><?=h(number_format((float)$x['gate_in_km']-(float)$x['gate_out_km'],1))?> KM</td></tr><?php endforeach;?></table></div><button type="submit" class="btn">Print Selected Forms</button></form><script>(function(){const f=document.querySelector("#reports form"),b=[...f.querySelectorAll(".admin-print-choice")];b.forEach(x=>x.addEventListener("change",()=>{const n=b.filter(y=>y.checked).length;b.forEach(y=>y.disabled=!y.checked&&n>=4);}));f.addEventListener("submit",e=>{const n=b.filter(y=>y.checked).length;if(!n||n>4){e.preventDefault();alert("Select one to four different forms.");}});})();</script></section>
<?php endif;?>

<?php if($page==='history' && $role==='guard'):
$guardHistorySql=$appsSql." WHERE a.status IN ('assigned','outside','completed')";
$historyParams=[];
if ($historyFrom!=='') {$guardHistorySql.=" AND a.application_date>=?";$historyParams[]=$historyFrom;}
if ($historyTo!=='') {$guardHistorySql.=" AND a.application_date<=?";$historyParams[]=$historyTo;}
$guardHistorySql.=" ORDER BY a.".$historySort." ".$historyDirection." LIMIT 1000";
$guardHistoryStmt=$pdo->prepare($guardHistorySql);$guardHistoryStmt->execute($historyParams);$guardHistoryRows=$guardHistoryStmt->fetchAll();
?><section class="card"><h3>Guard – Gate Transaction Records / History</h3><form method="get" class="row"><input type="hidden" name="page" value="history"><div class="field"><label>From Application Date</label><input type="date" name="from_date" value="<?=h($historyFrom)?>"></div><div class="field"><label>To Application Date</label><input type="date" name="to_date" value="<?=h($historyTo)?>"></div><div class="field"><label>Sort Date By</label><select name="sort_by"><option value="application_date" <?=$historySort==='application_date'?'selected':''?>>Application Date</option><option value="gate_out_time" <?=$historySort==='gate_out_time'?'selected':''?>>Gate Out Date</option><option value="gate_in_time" <?=$historySort==='gate_in_time'?'selected':''?>>Gate In Date</option></select></div><div class="field"><label>Order</label><select name="direction"><option value="desc" <?=$historyDirection==='DESC'?'selected':''?>>Newest First</option><option value="asc" <?=$historyDirection==='ASC'?'selected':''?>>Oldest First</option></select></div><div class="field"><label>&nbsp;</label><button>Apply Filter</button> <a class="btn" href="index.php?page=history">Reset</a></div></form><form method="post" action="print.php" target="_blank" id="multiPrintForm"><div class="row" style="align-items:center;margin:10px 0"><strong id="selectedFormCount">0 of 4 forms selected</strong><span class="muted">Select up to four different applications.</span><button type="submit" class="btn">Print Selected Forms</button></div><div class="tablewrap"><table><tr><th>Select</th><th>Reference / Application Date</th><th>Requester / Department</th><th>Vehicle / Driver</th><th>Route</th><th>Gate Out</th><th>Gate Out By</th><th>Gate In</th><th>Gate In By</th><th>KM Out</th><th>KM In</th><th>Trip KM</th><th>Status</th></tr><?php foreach($guardHistoryRows as $x):?><tr><td><input type="checkbox" class="print-form-choice" name="ids[]" value="<?=$x['id']?>"></td><td><a href="print.php?id=<?=$x['id']?>" target="_blank"><strong><?=h($x['reference_no'])?></strong></a><br><?=h($x['application_date'])?><br><a href="print.php?id=<?=$x['id']?>" target="_blank">View / Print Form</a></td><td><?=h($x['requester'])?><br><?=h($x['department'])?></td><td><?=h($x['car_name']??'Not assigned')?> / <?=h($x['driver_name']??'Not assigned')?></td><td><?=h($x['from_location'])?> → <?=h($x['destination'])?></td><td><?=h($x['gate_out_time']??'—')?></td><td><?=h($x['gate_out_guard']??'—')?></td><td><?=h($x['gate_in_time']??'—')?></td><td><?=h($x['gate_in_guard']??'—')?></td><td><?=h($x['gate_out_km']??'—')?></td><td><?=h($x['gate_in_km']??'—')?></td><td><?php if($x['gate_in_km']!==null && $x['gate_out_km']!==null):?><?=h(number_format((float)$x['gate_in_km']-(float)$x['gate_out_km'],1))?><?php else:?>—<?php endif;?></td><td><?=h(ucwords(str_replace('_',' ',$x['status'])))?></td></tr><?php endforeach;?><?php if(!$guardHistoryRows):?><tr><td colspan="12" class="muted">No records found for the selected dates.</td></tr><?php endif;?></table></div></form><script>(function(){const boxes=[...document.querySelectorAll(".print-form-choice")];const count=document.getElementById("selectedFormCount");const form=document.getElementById("multiPrintForm");function update(){const n=boxes.filter(b=>b.checked).length;count.textContent=n+" of 4 forms selected";boxes.forEach(b=>{b.disabled=!b.checked&&n>=4;});}boxes.forEach(b=>b.addEventListener("change",update));form.addEventListener("submit",function(e){const n=boxes.filter(b=>b.checked).length;if(!n||n>4){e.preventDefault();alert("Select at least one and no more than four different forms.");}});update();})();</script><button onclick="window.print()">Print History</button></section><?php endif;?>
<?php if($page==='users' && in_array($role,['admin','superadmin'])):?><section id="users" class="card"><h3>Department Management</h3>
<form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="add_department"><div class="row"><div class="field"><label>Department Name</label><input name="department_name" required minlength="2" placeholder="Enter department name"></div><div class="field"><label>Department Manager</label><select name="department_manager_id"><option value="">No Manager Assigned</option><?php foreach($pdo->query("SELECT id,full_name FROM users WHERE role='manager' AND is_active=1 ORDER BY full_name") as $dm):?><option value="<?=$dm['id']?>"><?=h($dm['full_name'])?></option><?php endforeach;?></select></div></div><button>Create Department</button></form>
<div class="tablewrap"><table><tr><th>Department</th><th>Assigned Manager</th><th>Action</th></tr><?php foreach($pdo->query("SELECT d.id,d.department_name,d.manager_id,u.full_name manager_name FROM departments d LEFT JOIN users u ON u.id=d.manager_id WHERE d.is_active=1 ORDER BY d.department_name") as $deptRow):?><tr><td colspan="3"><form method="post" class="row"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="edit_department"><input type="hidden" name="department_id" value="<?=$deptRow['id']?>"><div class="field"><label>Department</label><input name="department_name" value="<?=h($deptRow['department_name'])?>" required></div><div class="field"><label>Manager</label><select name="department_manager_id"><option value="">No Manager Assigned</option><?php foreach($pdo->query("SELECT id,full_name FROM users WHERE role='manager' AND is_active=1 ORDER BY full_name") as $dm):?><option value="<?=$dm['id']?>" <?=$deptRow['manager_id']==$dm['id']?'selected':''?>><?=h($dm['full_name'])?></option><?php endforeach;?></select></div><div class="field"><label>&nbsp;</label><button class="secondary">Save Department</button></div></form></td></tr><?php endforeach;?></table></div>
<p class="muted small">Each department can have one assigned Manager. New applications from that department will be routed to its assigned Manager.</p></section>
<section id="users" class="card"><h3>User Account Management</h3>
<form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="add_user"><div class="row"><div class="field"><label>Full Name</label><input name="full_name" required></div><div class="field"><label>Username</label><input name="username" required></div><div class="field"><label>Temporary Password</label><input type="password" name="password" minlength="10" required></div><div class="field"><label>Role</label><select name="role"><?php foreach(($role==='superadmin'?['user','manager','admin','guard','superadmin']:['user','manager','admin','guard']) as $r):?><option value="<?=$r?>"><?=$r?></option><?php endforeach;?></select></div><div class="field"><label>Department</label><select name="department"><option value="">Select Department</option><?php foreach($pdo->query("SELECT department_name FROM departments WHERE is_active=1 ORDER BY department_name") as $dopt):?><option value="<?=h($dopt['department_name'])?>"><?=h($dopt['department_name'])?></option><?php endforeach;?></select></div><div class="field"><label>Assigned Manager (optional)</label><select name="manager_id"><option value="">Use default active Manager</option><?php foreach($pdo->query("SELECT id,full_name FROM users WHERE role='manager' AND is_active=1 ORDER BY full_name") as $m):?><option value="<?=$m['id']?>"><?=h($m['full_name'])?></option><?php endforeach;?></select></div></div><button>Create Account</button></form>
<h4>Registered Accounts</h4><div class="tablewrap"><table><tr><th>User Information</th><th>Role</th><th>Actions</th></tr><?php foreach($pdo->query("SELECT id,full_name,username,department,role,manager_id FROM users WHERE is_active=1 ORDER BY full_name") as $account):?><tr><td><form method="post" class="row"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="edit_user"><input type="hidden" name="user_id" value="<?=$account['id']?>"><div class="field"><label>Full Name</label><input name="full_name" value="<?=h($account['full_name'])?>" required></div><div class="field"><label>Username</label><input name="username" value="<?=h($account['username'])?>" required></div><div class="field"><label>Department</label><select name="department"><option value="">No Department</option><?php foreach($pdo->query("SELECT department_name FROM departments WHERE is_active=1 ORDER BY department_name") as $dopt):?><option value="<?=h($dopt['department_name'])?>" <?=$account['department']===$dopt['department_name']?'selected':''?>><?=h($dopt['department_name'])?></option><?php endforeach;?></select></div><div class="field"><label>New Password (optional)</label><input type="password" name="password" minlength="10" placeholder="Leave blank to keep current"></div><div class="field"><label>Role / Promote / Demote</label><?php if($account['role']==='superadmin' && $role!=='superadmin'):?><strong><?=h(strtoupper($account['role']))?> (protected)</strong><?php else:?><select name="role" <?=$account['id']===$me['id']?'disabled':''?>><?php foreach(($role==='superadmin'?['user','manager','admin','guard','superadmin']:['user','manager','admin','guard']) as $r):?><option value="<?=$r?>" <?=$account['role']===$r?'selected':''?>><?=strtoupper($r)?></option><?php endforeach;?></select><?php if($account['id']===$me['id']):?><input type="hidden" name="role" value="<?=h($account['role'])?>"><?php endif;?><?php endif;?></div><div class="field"><label>Assigned Manager</label><select name="manager_id"><option value="">Default / None</option><?php foreach($pdo->query("SELECT id,full_name FROM users WHERE role='manager' AND is_active=1 ORDER BY full_name") as $m):?><option value="<?=$m['id']?>" <?=$account['manager_id']==$m['id']?'selected':''?>><?=h($m['full_name'])?></option><?php endforeach;?></select></div><button class="secondary" <?=$account['id']===$me['id']||$account['role']==='superadmin'?'disabled':''?>>Save Changes</button></form></td><td><?=h(strtoupper($account['role']))?></td><td><form method="post" onsubmit="return confirm('Deactivate this account?');"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="delete_user"><input type="hidden" name="user_id" value="<?=$account['id']?>"><button class="secondary" <?=$account['id']===$me['id']||$account['role']==='superadmin'?'disabled':''?>>Delete / Deactivate</button></form></td></tr><?php endforeach;?></table></div><p class="muted small">Changing a role promotes or demotes the account. Admin can manage End User, Manager, Admin, and Guard accounts; Superuser can manage all roles. Your own account and Superuser accounts cannot be deleted. Accounts are deactivated rather than permanently erased to preserve records.</p></section><?php endif;?>

<?php if($page==='dashboard'):?><section id="notifications" class="card"><h3>Notifications</h3><form method="post"><input type="hidden" name="csrf" value="<?=h(csrf())?>"><input type="hidden" name="action" value="mark_read"><button class="secondary">Mark All as Read</button></form><?php foreach($notifs as $n):?><p><span class="pill <?=$n['is_read']?'':'blue'?>"><?=$n['is_read']?'Read':'New'?></span> <?=h($n['message'])?> <span class="muted small"><?=h($n['created_at'])?></span></p><?php endforeach;?></section><?php endif;?>
</main><script>const oc=document.getElementById('othercheck'),od=document.getElementById('otherdetail');if(oc&&od){const sync=()=>od.disabled=!oc.checked;oc.addEventListener('change',sync);sync();}</script></body></html>

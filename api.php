<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    echo json_encode(['error' => 'ملف config.php غير موجود. انسخي config.example.php إلى config.php وضعي بيانات قاعدة البيانات.']);
    exit;
}
$config = require $configFile;

function db() {
    static $pdo = null;
    global $config;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . $config['db_host'] . ';dbname=' . $config['db_name'] . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $config['db_user'], $config['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        seed_admin($pdo);
    }
    return $pdo;
}
function seed_admin($pdo) {
    global $config;
    $email = strtolower($config['admin_email']);
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email=?');
    $stmt->execute([$email]);
    if (!$stmt->fetch()) {
        $pdo->prepare('INSERT INTO users(full_name,email,password_hash,role) VALUES(?,?,?,"admin")')
            ->execute(['مسؤول النظام', $email, password_hash($config['admin_initial_password'], PASSWORD_DEFAULT)]);
    }
}
function input() { return json_decode(file_get_contents('php://input'), true) ?: []; }
function out($data) { echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function me() { if (empty($_SESSION['user_id'])) { http_response_code(401); out(['error'=>'يلزم تسجيل الدخول']); } return $_SESSION['user_id']; }
function require_admin() { if (($_SESSION['role'] ?? '') !== 'admin') { http_response_code(403); out(['error'=>'صلاحية المسؤول مطلوبة']); } }
function calc_entry($tool,$queries,$mult) { $rates=['text'=>.30,'reasoning'=>2.9,'image'=>2.9,'video'=>100]; $wh=$queries*$mult*($rates[$tool]??.30); $co2=$wh/1000*600; $points=max(5, round(35-($co2/10))); return [$wh,$co2,$points]; }

$action = $_GET['action'] ?? '';
try {
switch ($action) {
case 'signup':
    $d=input(); $role=$d['role']==='employee'?'employee':'student';
    if (strlen(trim($d['full_name'] ?? '')) < 6 || !filter_var($d['email'] ?? '', FILTER_VALIDATE_EMAIL) || strlen($d['password'] ?? '') < 8) { http_response_code(422); out(['error'=>'تحققي من الاسم والإيميل وكلمة المرور (٨ أحرف على الأقل).']); }
    $stmt=db()->prepare('INSERT INTO users(full_name,email,password_hash,role,stage,classroom) VALUES(?,?,?,?,?,?)');
    $stmt->execute([trim($d['full_name']), strtolower($d['email']), password_hash($d['password'], PASSWORD_DEFAULT), $role, $role==='student'?$d['stage']:null, $role==='student'?$d['classroom']:null]);
    $_SESSION['user_id']=db()->lastInsertId(); $_SESSION['role']=$role; out(['ok'=>true]);
case 'login':
    $d=input(); $stmt=db()->prepare('SELECT * FROM users WHERE email=?'); $stmt->execute([strtolower($d['email'] ?? '')]); $u=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$u || !password_verify($d['password'] ?? '', $u['password_hash'])) { http_response_code(401); out(['error'=>'بيانات الدخول غير صحيحة']); }
    $_SESSION['user_id']=$u['id']; $_SESSION['role']=$u['role']; out(['ok'=>true,'mustChange'=>(bool)$u['must_change_password'],'role'=>$u['role']]);
case 'logout': session_destroy(); out(['ok'=>true]);
case 'me':
    $id=me(); $stmt=db()->prepare('SELECT id,full_name,email,role,stage,classroom,must_change_password FROM users WHERE id=?'); $stmt->execute([$id]); out(['user'=>$stmt->fetch(PDO::FETCH_ASSOC)]);
case 'change_password':
    $id=me(); $d=input(); if (strlen($d['password'] ?? '') < 8) { http_response_code(422); out(['error'=>'كلمة المرور يجب أن تكون ٨ أحرف على الأقل']); }
    db()->prepare('UPDATE users SET password_hash=?, must_change_password=0 WHERE id=?')->execute([password_hash($d['password'], PASSWORD_DEFAULT), $id]); out(['ok'=>true]);
case 'save_entry':
    $id=me(); $d=input(); [$wh,$co2,$points]=calc_entry($d['tool'], (int)$d['queries'], (float)$d['lengthMult']);
    db()->prepare('INSERT INTO daily_entries(user_id,entry_date,tool,queries,length_mult,energy_wh,co2_g,points) VALUES(?,?,?,?,?,?,?,?)')->execute([$id, date('Y-m-d'), $d['tool'], (int)$d['queries'], (float)$d['lengthMult'], $wh, $co2, $points]); out(['ok'=>true]);
case 'toggle_challenge':
    $id=me(); $d=input(); if (!empty($d['done'])) db()->prepare('INSERT IGNORE INTO user_challenges(user_id,challenge_key) VALUES(?,?)')->execute([$id,$d['key']]); else db()->prepare('DELETE FROM user_challenges WHERE user_id=? AND challenge_key=?')->execute([$id,$d['key']]); out(['ok'=>true]);
case 'dashboard':
    $id=me();
    $entries=db()->prepare('SELECT * FROM daily_entries WHERE user_id=? ORDER BY created_at DESC LIMIT 30'); $entries->execute([$id]);
    $ch=db()->prepare('SELECT challenge_key FROM user_challenges WHERE user_id=?'); $ch->execute([$id]);
    out(['entries'=>$entries->fetchAll(PDO::FETCH_ASSOC),'challenges'=>array_column($ch->fetchAll(PDO::FETCH_ASSOC),'challenge_key')]);
case 'admin_stats':
    me(); require_admin();
    $rows=db()->query('SELECT u.id,u.full_name,u.email,u.role,u.stage,u.classroom,COALESCE(SUM(e.co2_g),0) co2,COALESCE(SUM(e.energy_wh),0) wh,COALESCE(SUM(e.points),0)+(SELECT COUNT(*)*35 FROM user_challenges c WHERE c.user_id=u.id) points,(SELECT COUNT(*) FROM user_challenges c WHERE c.user_id=u.id) challenges FROM users u LEFT JOIN daily_entries e ON e.user_id=u.id WHERE u.role<>"admin" GROUP BY u.id ORDER BY co2 ASC, points DESC')->fetchAll(PDO::FETCH_ASSOC);
    out(['rows'=>$rows]);
case 'set_temp_password':
    me(); require_admin(); $d=input(); if (strlen($d['tempPassword'] ?? '') < 8) { http_response_code(422); out(['error'=>'كلمة المرور المؤقتة ٨ أحرف على الأقل']); }
    db()->prepare('UPDATE users SET password_hash=?, must_change_password=1 WHERE id=? AND role<>"admin"')->execute([password_hash($d['tempPassword'], PASSWORD_DEFAULT), (int)$d['userId']]); out(['ok'=>true]);
default: http_response_code(404); out(['error'=>'إجراء غير معروف']);
}
} catch (Throwable $e) { http_response_code(500); out(['error'=>$e->getMessage()]); }

<?php
require __DIR__ . '/config.php';
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])]);
session_name('fa_sid');
session_start();

function out($data) { echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function fail($msg, $code = 400) { http_response_code($code); out(['error' => $msg]); }
function db() {
    static $pdo;
    return $pdo ??= new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
}
function q($sql, $p = []) { $s = db()->prepare($sql); $s->execute($p); return $s; }
function settings() { return q('SELECT name, value FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR); }
function setSetting($k, $v) { q('REPLACE INTO settings (name, value) VALUES (?, ?)', [$k, (string)$v]); }
// อ่านตำแหน่งล่าสุดจากฐานข้อมูลทุกครั้ง: ถ้าผู้ดูแลถอดสิทธิ์/ลบบัญชี สิทธิ์ในเซสชันเดิมจะหมดทันที
function refreshUser() {
    static $done; $u = $_SESSION['user'] ?? null;
    if (!$u || $u['role'] === 'admin' || $done) return $u;
    $e = q('SELECT approver_role FROM employees WHERE id = ?', [$u['id']])->fetch();
    if (!$e) { $_SESSION = []; return null; }
    $u['title'] = $e['approver_role']; $u['role'] = $e['approver_role'] !== '' ? 'manager' : 'employee';
    $done = true; return $_SESSION['user'] = $u;
}
function user() {
    $u = refreshUser() ?? fail('กรุณาเข้าสู่ระบบ', 401);
    global $action; // รหัสผ่านชั่วคราว: ต้องตั้งรหัสใหม่ก่อนจึงจะใช้งานส่วนอื่นได้
    if (!empty($u['mustChange']) && $action !== 'changeMyPassword') fail('กรุณาตั้งรหัสผ่านใหม่ก่อนใช้งาน', 403);
    return $u;
}
function admin() { if (user()['role'] !== 'admin') fail('เฉพาะผู้ดูแลระบบเท่านั้น', 403); }
function adminHash() {
    $h = settings()['adminHash'] ?? null;
    if (!$h) { $h = password_hash('admin123', PASSWORD_DEFAULT); setSetting('adminHash', $h); }
    return $h;
}
function str($v, $max) { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function photo($v) {
    return is_string($v) && strlen($v) < 2000000 && preg_match('#^data:image/jpeg;base64,[A-Za-z0-9+/=]+$#', $v) ? $v : null;
}
function descriptor($d) {
    if (!is_array($d) || count($d) !== 128) fail('ข้อมูลใบหน้าไม่ถูกต้อง');
    return array_map('floatval', array_values($d));
}
function matchFace($desc) {
    $th = (float)(settings()['threshold'] ?? 0.5); $best = null;
    foreach (q('SELECT f.emp_id, f.descriptor, e.name FROM faces f JOIN employees e ON e.id = f.emp_id') as $f) {
        $sum = 0; foreach (json_decode($f['descriptor']) as $i => $x) $sum += ($x - $desc[$i]) ** 2;
        $dist = sqrt($sum);
        if ($dist <= $th && (!$best || $dist < $best['dist'])) $best = ['id' => $f['emp_id'], 'name' => $f['name'], 'dist' => $dist];
    }
    return $best;
}
// หนึ่งวันลงเวลาได้หลายรอบ (เข้า-ออก, เข้า-ออก, ...) แต่ละแถวคือหนึ่งรอบ
const ROUND_SQL = '(SELECT COUNT(*) FROM attendance b WHERE b.emp_id = a.emp_id AND b.work_date = a.work_date AND b.id <= a.id) AS round';
function rounds($empId, $date) { return q('SELECT a.*, ' . ROUND_SQL . ' FROM attendance a WHERE a.emp_id = ? AND a.work_date = ? ORDER BY a.id', [$empId, $date])->fetchAll(); }
function migrate() { // เวอร์ชันเก่าห้ามลงเวลาซ้ำในวันเดียวกัน (UNIQUE) ปรับให้อัตโนมัติ
    static $done; if ($done) return; $done = true;
    if (q("SHOW INDEX FROM attendance WHERE Key_name = 'uq_emp_date'")->fetch())
        db()->exec('ALTER TABLE attendance DROP INDEX uq_emp_date, ADD INDEX idx_emp_date (emp_id, work_date)');
}
function entry($r, $p) {
    if (empty($r["{$p}_time"])) return null;
    return ['time' => $r["{$p}_time"], 'status' => $r["{$p}_status"], 'lat' => $r["{$p}_lat"], 'lng' => $r["{$p}_lng"],
        'address' => $r["{$p}_address"] ?? '', 'distance' => $r["{$p}_distance"], 'inArea' => (bool)$r["{$p}_area"],
        'photo' => !empty($r["{$p}_photo"]) ? "api.php?action=photo&id={$r['id']}&type=$p" : null];
}
function row($r) {
    return ['id' => $r['id'], 'empId' => $r['emp_id'], 'name' => $r['name'] ?? '(ลบแล้ว)', 'date' => $r['work_date'], 'round' => isset($r['round']) ? (int)$r['round'] : null,
        'checkIn' => entry($r, 'in'), 'note' => $r['note'] ?? null, 'checkOut' => entry($r, 'out'), 'hours' => $r['hours'] === null ? null : (float)$r['hours']];
}
function distanceM($a, $b, $c, $d) {
    $x = sin(deg2rad($c - $a) / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin(deg2rad($d - $b) / 2) ** 2;
    return (int)round(2 * 6371000 * asin(sqrt($x)));
}
function saveEmployee($in, $isNew) {
    $id = str($in['id'] ?? '', 30); $name = str($in['name'] ?? '', 150); $pass = (string)($in['password'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $id) || $id === 'admin') fail('รหัสพนักงานใช้ได้เฉพาะ A-Z, 0-9');
    if ($name === '') fail('กรุณากรอกชื่อ');
    $exists = (bool)q('SELECT 1 FROM employees WHERE id = ?', [$id])->fetch();
    if ($isNew && $exists) fail('รหัสพนักงานนี้มีอยู่แล้ว');
    if (!$exists && $pass === '') fail('กรุณากำหนดรหัสผ่าน');
    $f = [$name, str($in['position'] ?? '', 100), str($in['dept'] ?? '', 100), str($in['phone'] ?? '', 30)];
    if (!$exists) q('INSERT INTO employees (name, position, dept, phone, id, password_hash) VALUES (?,?,?,?,?,?)', [...$f, $id, password_hash($pass, PASSWORD_DEFAULT)]);
    else {
        q('UPDATE employees SET name=?, position=?, dept=?, phone=? WHERE id=?', [...$f, $id]);
        if ($pass !== '') q('UPDATE employees SET password_hash=? WHERE id=?', [password_hash($pass, PASSWORD_DEFAULT), $id]);
    }
    q('DELETE FROM faces WHERE emp_id = ?', [$id]);
    $photos = $in['photos'] ?? [];
    foreach (array_slice($in['descriptors'] ?? [], 0, 10) as $i => $d)
        q('INSERT INTO faces (emp_id, descriptor, photo) VALUES (?,?,?)', [$id, json_encode(descriptor($d)), photo($photos[$i] ?? null)]);
}

require __DIR__ . '/lib_hr.php';

$action = $_GET['action'] ?? '';
try {
    if ($action === 'photo') {
        $u = user(); $p = ($_GET['type'] ?? '') === 'out' ? 'out' : 'in';
        $r = q("SELECT emp_id, {$p}_photo AS photo FROM attendance WHERE id = ?", [(int)($_GET['id'] ?? 0)])->fetch();
        if (!$r || !$r['photo'] || (!in_array($u['role'], ['admin', 'manager'], true) && $u['id'] !== $r['emp_id'])) fail('ไม่พบภาพ', 404);
        header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=3600');
        echo base64_decode(substr($r['photo'], strpos($r['photo'], ',') + 1)); exit;
    }
    // คำสั่งอื่นรับเฉพาะ POST จากหน้าเว็บของระบบ (กัน CSRF)
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fa') fail('คำขอไม่ถูกต้อง', 403);
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    ensureSchema();

    switch ($action) {
    case 'login':
        $u = str($in['username'] ?? '', 30); $p = (string)($in['password'] ?? '');
        if ($u === 'admin' && password_verify($p, adminHash())) $user = ['role' => 'admin', 'id' => 'admin', 'name' => 'ผู้ดูแลระบบ'];
        else {
            $e = q('SELECT * FROM employees WHERE id = ?', [$u])->fetch();
            if (!$e || !password_verify($p, $e['password_hash'])) { sleep(1); fail('ชื่อผู้ใช้หรือรหัสผ่านไม่ถูกต้อง', 401); }
            $user = ['role' => $e['approver_role'] !== '' ? 'manager' : 'employee', 'title' => $e['approver_role'], 'id' => $e['id'], 'name' => $e['name'], 'mustChange' => !empty($e['must_change'])];
        }
        session_regenerate_id(true); $_SESSION['user'] = $user;
        out(['user' => $user, 'defaultPassword' => $u === 'admin' && $p === 'admin123']);
    case 'me': out(['user' => refreshUser()]);
    case 'forgotRequest': forgotRequest($in['id'] ?? '', $in['note'] ?? ''); out(['ok' => true]);
    case 'changeMyPassword':
        $u = $_SESSION['user'] ?? fail('กรุณาเข้าสู่ระบบ', 401);
        changeOwnPassword($u, (string)($in['old'] ?? ''), (string)($in['new'] ?? ''));
        $_SESSION['user']['mustChange'] = false; out(['ok' => true, 'user' => $_SESSION['user']]);
    case 'resetPassword': // ผู้ดูแลออกรหัสผ่านชั่วคราวให้พนักงาน
        admin(); $id = str($in['id'] ?? '', 30);
        if (!q('SELECT 1 FROM employees WHERE id = ?', [$id])->fetch()) fail('ไม่พบพนักงาน', 404);
        db()->beginTransaction(); $t = issueTempPassword($id);
        q("UPDATE requests SET status = 'approved', decided_by = ?, decided_at = ?, decision_note = 'ผู้ดูแลระบบรีเซ็ตรหัสผ่านให้' WHERE type = 'pwreset' AND emp_id = ? AND status = 'pending'", [user()['name'], date('Y-m-d H:i:s'), $id]);
        db()->commit(); out(['ok' => true, 'temp' => $t, 'empId' => $id]);
    case 'logout': $_SESSION = []; session_destroy(); out(['ok' => true]);

    case 'identify':
        $m = matchFace(descriptor($in['descriptor'] ?? null)); // เปิดสาธารณะ (โหมดตู้สแกน): ใช้ใบหน้ายืนยันตัวตนแทนการล็อกอิน
        out(['match' => $m, 'hasFaces' => (bool)q('SELECT 1 FROM faces LIMIT 1')->fetch()]);
    case 'today':
        $u = user(); $id = $u['role'] === 'admin' ? str($in['empId'] ?? '', 30) : $u['id'];
        $e = q('SELECT id, name, position FROM employees WHERE id = ?', [$id])->fetch();
        out(['emp' => $e ?: null, 'records' => array_map('row', rounds($id, date('Y-m-d'))),
            'hasFace' => (bool)q('SELECT 1 FROM faces WHERE emp_id = ? LIMIT 1', [$id])->fetch()]);
    case 'settings':
        $s = settings(); unset($s['adminHash']);
        if (($_SESSION['user']['role'] ?? '') !== 'admin') $s = array_intersect_key($s, array_flip(['officeLat', 'officeLng', 'radius', 'strict', 'appName', 'appLogo', 'theme', 'approvalFlow']));
        out($s);

    case 'attend':
        $type = ($in['type'] ?? '') === 'out' ? 'out' : 'in';
        $m = matchFace(descriptor($in['descriptor'] ?? null));
        if (!$m) fail('ไม่สามารถยืนยันตัวตนได้ (ไม่พบใบหน้าในระบบ)');
        if (!is_numeric($in['lat'] ?? null) || !is_numeric($in['lng'] ?? null)) fail('ไม่พบพิกัด GPS');
        $lat = (float)$in['lat']; $lng = (float)$in['lng']; $pic = photo($in['photo'] ?? null);
        if (!$pic) fail('ไม่พบภาพถ่าย');
        $s = settings(); $dist = null; $area = 1;
        if ($s['radius'] > 0) { $dist = distanceM($lat, $lng, (float)$s['officeLat'], (float)$s['officeLng']); $area = (int)($dist <= $s['radius']); }
        if ($s['strict'] && !$area) fail("อยู่นอกพื้นที่ปฏิบัติงาน (ห่าง $dist ม.)");
        // ใช้เวลาของเซิร์ฟเวอร์ ผู้ใช้แก้เวลาในมือถือไม่ได้
        migrate();
        $date = date('Y-m-d'); $time = date('H:i:s'); $rs = rounds($m['id'], $date);
        $open = null; foreach ($rs as $x) if (!$x['out_time']) $open = $x;
        $lastAt = $rs ? end($rs) : null; $lastAt = $lastAt ? ($lastAt['out_time'] ?: $lastAt['in_time']) : null;
        $recent = $lastAt && strtotime("$date $time") - strtotime("$date $lastAt") < 10; // กันกดซ้ำโดยไม่ตั้งใจ (ไม่จำกัดจำนวนรอบต่อวัน)
        $vals = [$time, null, $lat, $lng, str($in['address'] ?? '', 500), $dist, $area, $pic, round(1 - $m['dist'], 2)];
        if ($type === 'in') {
            if ($recent) fail('เพิ่งลงเวลาไปเมื่อสักครู่ กรุณารอ 10 วินาทีแล้วลองใหม่');
            $vals[1] = $rs ? 'รอบเพิ่ม' : (substr($time, 0, 5) > $s['workStart'] ? 'สาย' : 'ตรงเวลา');
            q('INSERT INTO attendance (in_time,in_status,in_lat,in_lng,in_address,in_distance,in_area,in_photo,in_confidence,emp_id,work_date) VALUES (?,?,?,?,?,?,?,?,?,?,?)', [...$vals, $m['id'], $date]);
            $rid = (int)db()->lastInsertId();
        } else {
            if (!$open) {
                if ($rs) { $l = end($rs); fail("{$m['name']} บันทึกออกงานแล้วเมื่อเวลา {$l['out_time']}"); }
                fail("{$m['name']} ยังไม่ได้บันทึกเข้างานวันนี้");
            }
            if ($recent) fail('เพิ่งลงเวลาไปเมื่อสักครู่ กรุณารอ 10 วินาทีแล้วลองใหม่');
            $vals[1] = substr($time, 0, 5) < $s['workEnd'] ? 'ออกก่อนเวลา' : 'ปกติ';
            $hours = round((strtotime("$date $time") - strtotime("$date {$open['in_time']}")) / 3600, 2);
            q('UPDATE attendance SET out_time=?,out_status=?,out_lat=?,out_lng=?,out_address=?,out_distance=?,out_area=?,out_photo=?,out_confidence=?,hours=? WHERE id=?', [...$vals, $hours, $open['id']]);
            $rid = (int)$open['id'];
        }
        $all = array_map('row', rounds($m['id'], $date));
        $new = $all[array_search($rid, array_column($all, 'id'))];
        out(['emp' => ['id' => $m['id'], 'name' => $m['name']], 'date' => $date,
             'entry' => $new[$type === 'in' ? 'checkIn' : 'checkOut'] + ['round' => $new['round']], 'records' => $all]);

    case 'history':
        $u = user(); $sql = 'SELECT a.*, e.name, ' . ROUND_SQL . ' FROM attendance a LEFT JOIN employees e ON e.id = a.emp_id WHERE 1'; $p = [];
        if (!empty($in['from'])) { $sql .= ' AND work_date >= ?'; $p[] = $in['from']; }
        if (!empty($in['to'])) { $sql .= ' AND work_date <= ?'; $p[] = $in['to']; }
        $emp = in_array($u['role'], ['admin', 'manager'], true) ? str($in['empId'] ?? '', 30) : $u['id'];
        if ($emp !== '') { $sql .= ' AND a.emp_id = ?'; $p[] = $emp; }
        out(array_map('row', q("$sql ORDER BY work_date DESC, a.emp_id, a.id LIMIT 2000", $p)->fetchAll()));
    case 'deleteRecord': admin(); q('DELETE FROM attendance WHERE id = ?', [(int)($in['id'] ?? 0)]); out(['ok' => true]);
    case 'resetAttendance': admin(); q('DELETE FROM attendance'); out(['ok' => true]);

    case 'employees':
        admin();
        out(q('SELECT id, name, position, dept, phone, is_manager, approver_role, (SELECT COUNT(*) FROM faces WHERE emp_id = e.id) AS faces FROM employees e ORDER BY id')->fetchAll());
    case 'employee':
        admin(); $e = q('SELECT id, name, position, dept, phone FROM employees WHERE id = ?', [str($in['id'] ?? '', 30)])->fetch();
        if (!$e) fail('ไม่พบพนักงาน', 404);
        $e['descriptors'] = []; $e['photos'] = [];
        foreach (q('SELECT descriptor, photo FROM faces WHERE emp_id = ? ORDER BY id', [$e['id']]) as $f) {
            $e['descriptors'][] = json_decode($f['descriptor']); $e['photos'][] = $f['photo'];
        }
        out($e);
    case 'saveEmployee':
        admin(); db()->beginTransaction(); saveEmployee($in, !empty($in['isNew']));
        if (array_key_exists('is_manager', $in) || array_key_exists('approver_role', $in)) saveProfileDirect(str($in['id'] ?? '', 30), array_intersect_key($in, array_flip(['is_manager', 'approver_role'])));
        db()->commit(); out(['ok' => true]);
    case 'deleteEmployee': admin(); $id = str($in['id'] ?? '', 30); q('DELETE FROM employees WHERE id = ?', [$id]); q("UPDATE requests SET status = 'cancelled', decision_note = 'พนักงานถูกลบ' WHERE emp_id = ? AND status = 'pending'", [$id]); out(['ok' => true]);

    // ---------- ประวัติส่วนตัว และคำขออนุมัติ ----------
    case 'employeeList': // รายชื่อสำหรับเลือก (ผู้จัดการ/ผู้ดูแล)
        if (!in_array(user()['role'], ['admin', 'manager'], true)) fail('ไม่มีสิทธิ์', 403);
        out(q('SELECT id, name, is_manager, approver_role FROM employees ORDER BY id')->fetchAll());
    case 'profile':
        $u = user(); if ($u['role'] === 'admin' && empty($in['id'])) fail('ผู้ดูแลระบบไม่มีประวัติส่วนตัว เลือกพนักงานจากหน้าจัดการพนักงาน');
        $id = str($in['id'] ?? $u['id'], 30);
        if ($id !== $u['id'] && !in_array($u['role'], ['admin', 'manager'], true)) fail('ไม่มีสิทธิ์ดูประวัติของผู้อื่น', 403);
        out(getProfile($id, $u));
    case 'approvalConfig': // ขั้นตอนตรวจ/อนุมัติ และรายชื่อผู้ถือตำแหน่ง (ให้ทุกคนที่ล็อกอินเห็นเพื่อรู้ว่าคำขอจะไปที่ใคร)
        user(); $h = [];
        foreach (q("SELECT name, approver_role FROM employees WHERE approver_role <> '' ORDER BY id") as $e) $h[$e['approver_role']][] = $e['name'];
        out(approvalConfig() + ['labels' => APPROVER_TH, 'holders' => (object)$h]);
    case 'saveApproval':
        admin(); $flow = ($in['flow'] ?? '') === 'two' ? 'two' : 'single';
        $chk = roleList(implode(',', (array)($in['check'] ?? []))); $apv = roleList(implode(',', (array)($in['approve'] ?? [])));
        if (!$apv) fail('ต้องเลือกตำแหน่งที่อนุมัติได้อย่างน้อย 1 ตำแหน่ง');
        if ($flow === 'two' && !$chk) fail('แบบ 2 ขั้นตอน ต้องเลือกตำแหน่งที่ตรวจได้อย่างน้อย 1 ตำแหน่ง');
        setSetting('approvalFlow', $flow); setSetting('checkRoles', implode(',', $chk)); setSetting('approveRoles', implode(',', $apv)); out(['ok' => true]);
    case 'setApprover': // เปลี่ยนตำแหน่งผู้อนุมัติของพนักงานคนเดียว
        admin(); saveProfileDirect(str($in['id'] ?? '', 30), ['approver_role' => (string)($in['role'] ?? '')]); out(['ok' => true]);
    case 'saveProfile': admin(); saveProfileDirect(str($in['id'] ?? '', 30), $in); out(['ok' => true]);
    case 'requestCreate': $u = user(); out(['ok' => true, 'id' => createRequest($u, $in)]);
    case 'requestList': $u = user(); out(['list' => listRequests($u, $in['scope'] ?? 'mine', str($in['status'] ?? '', 20)), 'pending' => pendingCount($u)]);
    case 'requestCount': out(['pending' => pendingCount(user())]);
    case 'requestDecide': out(['ok' => true] + decideRequest(user(), (int)($in['id'] ?? 0), $in['decision'] ?? '', $in['note'] ?? ''));
    case 'requestCancel':
        $u = user(); $n = q("UPDATE requests SET status = 'cancelled', decided_at = ?, decided_by = ? WHERE id = ? AND emp_id = ? AND status IN ('pending','checked')", [date('Y-m-d H:i:s'), $u['name'], (int)($in['id'] ?? 0), $u['id']])->rowCount();
        if (!$n) fail('ยกเลิกไม่ได้ คำขอนี้ถูกดำเนินการไปแล้ว'); out(['ok' => true]);

    case 'saveSettings':
        admin();
        foreach (['workStart', 'workEnd'] as $k) if (preg_match('/^\d\d:\d\d$/', $in[$k] ?? '')) setSetting($k, $in[$k]);
        foreach (['officeLat', 'officeLng', 'radius'] as $k) setSetting($k, (float)($in[$k] ?? 0));
        setSetting('threshold', min(0.7, max(0.3, (float)($in['threshold'] ?? 0.5))));
        setSetting('strict', empty($in['strict']) ? 0 : 1);
        out(['ok' => true]);
    case 'saveBrand': // ชื่อระบบ ธีมสี และโลโก้
        admin();
        $c = q("SHOW COLUMNS FROM settings LIKE 'value'")->fetch();
        if ($c && stripos($c['Type'], 'varchar') === 0) db()->exec('ALTER TABLE settings MODIFY value MEDIUMTEXT NOT NULL');
        setSetting('appName', str($in['appName'] ?? '', 60) ?: 'FaceTime Attendance');
        $theme = $in['theme'] ?? 'blue';
        setSetting('theme', in_array($theme, ['blue', 'emerald', 'violet', 'sunset', 'rose', 'teal'], true) ? $theme : 'blue');
        $logo = $in['appLogo'] ?? null;
        if ($logo === '') q("DELETE FROM settings WHERE name = 'appLogo'");
        elseif (is_string($logo)) {
            if (!preg_match('#^data:image/(png|jpeg|webp);base64,[A-Za-z0-9+/=]+$#', $logo) || strlen($logo) > 400000) fail('ไฟล์โลโก้ไม่ถูกต้องหรือใหญ่เกินไป');
            setSetting('appLogo', $logo);
        }
        out(['ok' => true]);
    case 'changePassword':
        admin();
        if (!password_verify((string)($in['old'] ?? ''), adminHash())) fail('รหัสผ่านเดิมไม่ถูกต้อง');
        if (strlen((string)($in['new'] ?? '')) < 8) fail('รหัสผ่านใหม่ต้องมีอย่างน้อย 8 ตัว');
        setSetting('adminHash', password_hash($in['new'], PASSWORD_DEFAULT)); out(['ok' => true]);

    case 'import': // ย้ายข้อมูลจาก localStorage ของเวอร์ชันเดิม (ไม่เขียนทับข้อมูลที่มีอยู่)
        admin(); $ne = 0; $na = 0;
        db()->beginTransaction();
        if (!empty($in['employee'])) {
            if (!q('SELECT 1 FROM employees WHERE id = ?', [str($in['employee']['id'] ?? '', 30)])->fetch()) { saveEmployee($in['employee'], true); $ne = 1; }
        }
        if (!empty($in['record'])) {
            $r = $in['record']; $vals = [str($r['empId'] ?? '', 30), $r['date'] ?? null];
            foreach (['checkIn', 'checkOut'] as $k) {
                $x = $r[$k] ?? null;
                array_push($vals, $x['time'] ?? null, $x['status'] ?? null, $x['lat'] ?? null, $x['lng'] ?? null,
                    $x ? str($x['address'] ?? '', 500) : null, $x['distance'] ?? null, $x ? (int)($x['inArea'] ?? 1) : null,
                    photo($x['photo'] ?? null), $x['confidence'] ?? null);
            }
            $vals[] = $r['hours'] ?? null;
            migrate();
            $dupe = q('SELECT 1 FROM attendance WHERE emp_id = ? AND work_date = ? AND in_time <=> ?', [$vals[0], $vals[1], $vals[2]])->fetch();
            $na = $dupe ? 0 : q('INSERT INTO attendance (emp_id,work_date,in_time,in_status,in_lat,in_lng,in_address,in_distance,in_area,in_photo,in_confidence,out_time,out_status,out_lat,out_lng,out_address,out_distance,out_area,out_photo,out_confidence,hours) VALUES (' . implode(',', array_fill(0, 21, '?')) . ')', $vals)->rowCount();
        }
        db()->commit(); out(['employees' => $ne, 'records' => $na]);
    default: fail('ไม่รู้จักคำสั่ง', 404);
    }
} catch (PDOException $e) {
    error_log($e->getMessage());
    fail('เชื่อมต่อฐานข้อมูลไม่ได้ ตรวจว่าเปิด MySQL ใน XAMPP และ Import database.sql แล้ว', 500);
}

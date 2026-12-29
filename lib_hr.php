<?php
// ประวัติส่วนตัวพนักงาน + คำขอที่ต้องให้ผู้จัดการอนุมัติ (แก้ไขเวลา / ลางาน / ประวัติส่วนตัว / สรุปเวลารายเดือน)

const SCHEMA_VERSION = 5;
const APPROVER_TH = ['manager' => 'ผู้จัดการ', 'vice' => 'รองประธาน', 'president' => 'ประธาน'];
const LEAVE_KINDS = ['ลาป่วย', 'ลากิจ', 'ลาพักร้อน', 'อื่น ๆ'];
const PROFILE_FIELDS = ['nickname' => 60, 'phone' => 30, 'email' => 120, 'address' => 500, 'emer_name' => 120, 'emer_phone' => 30];
const SENSITIVE_FIELDS = ['id_card', 'bank_name', 'bank_acc'];
const ADMIN_FIELDS = ['name' => 150, 'position' => 100, 'dept' => 100, 'emp_type' => 40];

/* ---------- โครงสร้างฐานข้อมูล (ปรับให้อัตโนมัติสำหรับฐานข้อมูลเวอร์ชันเก่า) ---------- */
function hasColumn($t, $c) { return (bool)db()->query("SHOW COLUMNS FROM $t LIKE " . db()->quote($c))->fetch(); }
function ensureSchema() {
    static $done; if ($done) return; $done = true;
    if ((int)(settings()['schemaVersion'] ?? 0) >= SCHEMA_VERSION) return;
    migrate();
    $c = db()->query("SHOW COLUMNS FROM settings LIKE 'value'")->fetch();
    if ($c && stripos($c['Type'], 'varchar') === 0) db()->exec('ALTER TABLE settings MODIFY value MEDIUMTEXT NOT NULL');
    foreach ([
        'is_manager' => 'TINYINT NOT NULL DEFAULT 0', 'nickname' => "VARCHAR(60) NOT NULL DEFAULT ''", 'email' => "VARCHAR(120) NOT NULL DEFAULT ''",
        'address' => "VARCHAR(500) NOT NULL DEFAULT ''", 'birth_date' => 'DATE NULL', 'start_date' => 'DATE NULL', 'emp_type' => "VARCHAR(40) NOT NULL DEFAULT ''",
        'emer_name' => "VARCHAR(120) NOT NULL DEFAULT ''", 'emer_phone' => "VARCHAR(30) NOT NULL DEFAULT ''", 'photo' => 'MEDIUMTEXT NULL',
        'must_change' => 'TINYINT NOT NULL DEFAULT 0', 'approver_role' => "VARCHAR(20) NOT NULL DEFAULT ''", 'id_card_enc' => 'TEXT NULL', 'bank_name' => "VARCHAR(60) NOT NULL DEFAULT ''", 'bank_acc_enc' => 'TEXT NULL',
    ] as $col => $def) if (!hasColumn('employees', $col)) db()->exec("ALTER TABLE employees ADD COLUMN $col $def");
    if (!hasColumn('attendance', 'note')) db()->exec('ALTER TABLE attendance ADD COLUMN note VARCHAR(255) NULL');
    db()->exec("CREATE TABLE IF NOT EXISTS requests (
        id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(20) NOT NULL, emp_id VARCHAR(30) NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending', admin_only TINYINT NOT NULL DEFAULT 0,
        payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '', created_at DATETIME NOT NULL,
        decided_by VARCHAR(80) NULL, decided_at DATETIME NULL, decision_note VARCHAR(500) NULL,
        KEY idx_status (status, type), KEY idx_emp (emp_id)) ENGINE=InnoDB");
    foreach (['checked_by' => 'VARCHAR(100) NULL', 'checked_id' => 'VARCHAR(30) NULL', 'checked_at' => 'DATETIME NULL', 'check_note' => 'VARCHAR(500) NULL'] as $col => $def)
        if (!hasColumn('requests', $col)) db()->exec("ALTER TABLE requests ADD COLUMN $col $def");
    db()->exec('ALTER TABLE requests MODIFY decided_by VARCHAR(160) NULL, MODIFY checked_by VARCHAR(160) NULL');
    db()->exec("UPDATE employees SET approver_role = 'manager' WHERE is_manager = 1 AND approver_role = ''");
    foreach (['approvalFlow' => 'single', 'checkRoles' => 'manager,vice', 'approveRoles' => 'manager,vice,president'] as $k => $v) q('INSERT IGNORE INTO settings (name, value) VALUES (?, ?)', [$k, $v]);
    setSetting('schemaVersion', SCHEMA_VERSION);
}

/* ---------- เข้ารหัสข้อมูลสำคัญ (เลขบัตรประชาชน / บัญชีธนาคาร) ---------- */
function dataKey() { // กุญแจอยู่ในไฟล์ .php ขึ้นต้นด้วยคำสั่ง exit จึงเปิดผ่านเว็บแล้วไม่เห็นเนื้อหา
    static $k; if ($k) return $k;
    $f = __DIR__ . '/data.key.php';
    if (!is_file($f) && @file_put_contents($f, "<?php http_response_code(403); exit; ?>\n" . bin2hex(random_bytes(32))) === false)
        fail('สร้างไฟล์กุญแจเข้ารหัส data.key.php ไม่ได้ ตรวจสิทธิ์เขียนในโฟลเดอร์ระบบ', 500);
    @chmod($f, 0600);
    return $k = hex2bin(trim(substr(file_get_contents($f), strpos(file_get_contents($f), "\n") + 1)));
}
function enc($plain) {
    if ($plain === '' || $plain === null) return null;
    if (!function_exists('openssl_encrypt')) fail('เซิร์ฟเวอร์ไม่มี OpenSSL จึงเก็บข้อมูลสำคัญแบบเข้ารหัสไม่ได้', 500);
    $iv = random_bytes(12); $c = openssl_encrypt($plain, 'aes-256-gcm', dataKey(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $c);
}
function dec($b) {
    if (!$b || !function_exists('openssl_decrypt')) return '';
    $r = base64_decode($b); $p = openssl_decrypt(substr($r, 28), 'aes-256-gcm', dataKey(), OPENSSL_RAW_DATA, substr($r, 0, 12), substr($r, 12, 16));
    return $p === false ? '' : $p;
}
function maskVal($v) { $v = (string)$v; return $v === '' ? '' : str_repeat('•', max(0, strlen($v) - 4)) . substr($v, -4); }
function validThaiId($s) {
    if (!preg_match('/^\d{13}$/', $s)) return false;
    $sum = 0; for ($i = 0; $i < 12; $i++) $sum += (int)$s[$i] * (13 - $i);
    return ((11 - $sum % 11) % 10) === (int)$s[12];
}
function validDate($s) { return is_string($s) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]); }
function validTime($s) { return is_string($s) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s); }
function profilePhoto($v) { return is_string($v) && strlen($v) < 270000 && preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $v) ? $v : null; }

/* ---------- ประวัติส่วนตัว ---------- */
// ตรวจและทำความสะอาดข้อมูลที่ส่งมา คืนค่าเฉพาะฟิลด์ที่ส่งมาจริง (ชื่อฟิลด์ตาม API)
function cleanProfileInput($in, $withAdmin) {
    $o = [];
    foreach (PROFILE_FIELDS + ($withAdmin ? ADMIN_FIELDS : []) as $f => $max) if (array_key_exists($f, $in)) $o[$f] = str($in[$f], $max);
    if (isset($o['phone']) && !preg_match('/^[0-9+\-\s()]*$/', $o['phone'])) fail('เบอร์โทรใช้ได้เฉพาะตัวเลขและเครื่องหมาย + - ( )');
    if (isset($o['emer_phone']) && !preg_match('/^[0-9+\-\s()]*$/', $o['emer_phone'])) fail('เบอร์ผู้ติดต่อฉุกเฉินใช้ได้เฉพาะตัวเลข');
    if (isset($o['email']) && $o['email'] !== '' && !filter_var($o['email'], FILTER_VALIDATE_EMAIL)) fail('รูปแบบอีเมลไม่ถูกต้อง');
    if (isset($o['name']) && $o['name'] === '') fail('กรุณากรอกชื่อ-นามสกุล');
    foreach (['birth_date', 'start_date'] as $d) if (array_key_exists($d, $in) && ($withAdmin || $d === 'birth_date')) {
        $v = str($in[$d], 10);
        if ($v !== '' && !validDate($v)) fail('รูปแบบวันที่ไม่ถูกต้อง');
        if ($v !== '' && $d === 'birth_date' && ($v > date('Y-m-d', strtotime('-14 years')) || $v < '1900-01-01')) fail('วันเกิดไม่ถูกต้อง');
        $o[$d] = $v;
    }
    if (array_key_exists('photo', $in)) {
        if ($in['photo'] === '' || $in['photo'] === null) $o['photo'] = '';
        elseif (!($p = profilePhoto($in['photo']))) fail('รูปโปรไฟล์ไม่ถูกต้องหรือใหญ่เกินไป');
        else $o['photo'] = $p;
    }
    if (array_key_exists('id_card', $in)) {
        $v = preg_replace('/[\s-]/', '', (string)$in['id_card']);
        if ($v !== '' && !validThaiId($v)) fail('เลขบัตรประชาชนไม่ถูกต้อง (ต้องมี 13 หลัก)');
        $o['id_card'] = $v;
    }
    if (array_key_exists('bank_name', $in)) $o['bank_name'] = str($in['bank_name'], 60);
    if (array_key_exists('bank_acc', $in)) {
        $v = preg_replace('/[\s-]/', '', (string)$in['bank_acc']);
        if ($v !== '' && !preg_match('/^\d{8,16}$/', $v)) fail('เลขบัญชีธนาคารต้องเป็นตัวเลข 8-16 หลัก');
        $o['bank_acc'] = $v;
    }
    return $o;
}
function profileRow($id) { return q('SELECT * FROM employees WHERE id = ?', [$id])->fetch() ?: null; }
// ค่าปัจจุบันของฟิลด์ตามชื่อ API (ข้อมูลสำคัญถอดรหัสแล้ว)
function currentValue($e, $f) {
    if ($f === 'id_card') return dec($e['id_card_enc']);
    if ($f === 'bank_acc') return dec($e['bank_acc_enc']);
    if ($f === 'photo') return $e['photo'] ?? '';
    if ($f === 'birth_date' || $f === 'start_date') return $e[$f] ?? '';
    return (string)($e[$f] ?? '');
}
function getProfile($id, $viewer) {
    $e = profileRow($id); if (!$e) fail('ไม่พบพนักงาน', 404);
    $full = $viewer['role'] === 'admin' || $viewer['id'] === $id;
    $o = ['id' => $e['id'], 'name' => $e['name'], 'position' => $e['position'], 'dept' => $e['dept'], 'emp_type' => $e['emp_type'], 'is_manager' => (int)$e['is_manager'], 'approver_role' => $e['approver_role'] ?? '',
          'start_date' => $e['start_date'] ?? '', 'birth_date' => $e['birth_date'] ?? '', 'photo' => $e['photo'] ?? '', 'full' => $full];
    foreach (array_keys(PROFILE_FIELDS) as $f) $o[$f] = (string)$e[$f];
    $card = dec($e['id_card_enc']); $acc = dec($e['bank_acc_enc']);
    $o['id_card'] = $full ? $card : maskVal($card); $o['bank_acc'] = $full ? $acc : maskVal($acc); $o['bank_name'] = $full ? $e['bank_name'] : '';
    $o['pending'] = (bool)q("SELECT 1 FROM requests WHERE emp_id = ? AND type = 'profile' AND status IN ('pending','checked') LIMIT 1", [$id])->fetch();
    return $o;
}
// แอดมินบันทึกตรง ๆ (ไม่ต้องอนุมัติ)
function saveProfileDirect($id, $in) {
    $e = profileRow($id); if (!$e) fail('ไม่พบพนักงาน', 404);
    $c = cleanProfileInput($in, true); $set = []; $p = [];
    foreach ($c as $f => $v) {
        if ($f === 'id_card') { $set[] = 'id_card_enc = ?'; $p[] = enc($v); }
        elseif ($f === 'bank_acc') { $set[] = 'bank_acc_enc = ?'; $p[] = enc($v); }
        elseif ($f === 'photo') { $set[] = 'photo = ?'; $p[] = $v === '' ? null : $v; }
        elseif ($f === 'birth_date' || $f === 'start_date') { $set[] = "$f = ?"; $p[] = $v === '' ? null : $v; }
        else { $set[] = "$f = ?"; $p[] = $v; }
    }
    if (array_key_exists('approver_role', $in) || array_key_exists('is_manager', $in)) {
        $r = array_key_exists('approver_role', $in) ? (string)$in['approver_role'] : (empty($in['is_manager']) ? '' : 'manager');
        if ($r !== '' && !isset(APPROVER_TH[$r])) fail('ตำแหน่งผู้อนุมัติไม่ถูกต้อง');
        $set[] = 'approver_role = ?'; $p[] = $r; $set[] = 'is_manager = ?'; $p[] = $r === '' ? 0 : 1;
    }
    if ($set) q('UPDATE employees SET ' . implode(', ', $set) . ' WHERE id = ?', [...$p, $id]);
}

/* ---------- แก้ไขเวลาตามคำขอที่อนุมัติ ---------- */
function renormalizeDay($emp, $date) {
    $s = settings(); $first = true;
    foreach (rounds($emp, $date) as $r) {
        q('UPDATE attendance SET in_status = ? WHERE id = ?', [$first ? (substr($r['in_time'], 0, 5) > $s['workStart'] ? 'สาย' : 'ตรงเวลา') : 'รอบเพิ่ม', $r['id']]);
        $first = false;
    }
}
function hoursBetween($date, $a, $b) { return round((strtotime("$date $b") - strtotime("$date $a")) / 3600, 2); }
function applyTimeCorrection($emp, $d, $rid) {
    $s = settings(); $date = $d['date']; $note = "แก้ไขตามคำขอ #$rid"; $addr = "($note)";
    $outStatus = fn($t) => substr($t, 0, 5) < $s['workEnd'] ? 'ออกก่อนเวลา' : 'ปกติ';
    if ($d['kind'] === 'out') {
        $open = null; foreach (rounds($emp, $date) as $r) if (!$r['out_time'] && $r['in_time'] < $d['out'] . ':00') $open = $r;
        if (!$open) fail('วันดังกล่าวไม่มีรอบที่เข้างานแล้วแต่ยังไม่ออกงาน (หรือเวลาออกเร็วกว่าเวลาเข้า) จึงอนุมัติไม่ได้ ให้ไม่อนุมัติและแจ้งพนักงาน');
        q('UPDATE attendance SET out_time=?, out_status=?, out_address=?, out_area=1, hours=?, note=? WHERE id=?',
          [$d['out'] . ':00', $outStatus($d['out']), $addr, hoursBetween($date, $open['in_time'], $d['out'] . ':00'), $note, $open['id']]);
    } else {
        $both = $d['kind'] === 'both';
        q('INSERT INTO attendance (emp_id, work_date, in_time, in_status, in_address, in_area, out_time, out_status, out_address, out_area, hours, note) VALUES (?,?,?,?,?,1,?,?,?,?,?,?)',
          [$emp, $date, $d['in'] . ':00', 'ตรงเวลา', $addr, $both ? $d['out'] . ':00' : null, $both ? $outStatus($d['out']) : null, $both ? $addr : null,
           $both ? 1 : null, $both ? hoursBetween($date, $d['in'] . ':00', $d['out'] . ':00') : null, $note]);
    }
    renormalizeDay($emp, $date);
}

/* ---------- สรุปเวลาทำงานรายเดือน ---------- */
function timesheetSummary($emp, $month) {
    $from = "$month-01"; $to = date('Y-m-t', strtotime($from)); $days = [];
    foreach (q('SELECT a.*, ' . ROUND_SQL . ' FROM attendance a WHERE a.emp_id = ? AND a.work_date BETWEEN ? AND ? ORDER BY a.work_date, a.in_time, a.id', [$emp, $from, $to]) as $r) $days[$r['work_date']][] = $r;
    $o = ['days' => count($days), 'onTime' => 0, 'late' => 0, 'rounds' => 0, 'open' => 0, 'hours' => 0.0];
    foreach ($days as $rs) {
        if ($rs[0]['in_status'] === 'ตรงเวลา') $o['onTime']++; elseif ($rs[0]['in_status'] === 'สาย') $o['late']++;
        foreach ($rs as $r) { $o['rounds']++; if (!$r['out_time']) $o['open']++; $o['hours'] += (float)$r['hours']; }
    }
    $o['hours'] = round($o['hours'], 2); return $o;
}

/* ---------- คำขอ ---------- */
function createRequest($u, $in) {
    if (!in_array($u['role'], ['employee', 'manager'], true)) fail('เฉพาะพนักงานที่มีบัญชีเท่านั้นที่ส่งคำขอได้', 403);
    $emp = $u['id']; $type = $in['type'] ?? ''; $reason = str($in['reason'] ?? '', 500); $adminOnly = 0;
    $today = date('Y-m-d');
    if ($type === 'time') {
        $date = $in['date'] ?? ''; $kind = $in['kind'] ?? '';
        if (!validDate($date) || $date > $today || $date < date('Y-m-d', strtotime('-60 days'))) fail('เลือกวันที่ย้อนหลังได้ไม่เกิน 60 วัน และต้องไม่ใช่วันในอนาคต');
        if (!in_array($kind, ['in', 'out', 'both'], true)) fail('เลือกประเภทการแก้ไข');
        $d = ['date' => $date, 'kind' => $kind];
        if ($kind !== 'out') { if (!validTime($in['in'] ?? '')) fail('กรอกเวลาเข้างาน'); $d['in'] = $in['in']; }
        if ($kind !== 'in') { if (!validTime($in['out'] ?? '')) fail('กรอกเวลาออกงาน'); $d['out'] = $in['out']; }
        if ($kind === 'both' && $d['out'] <= $d['in']) fail('เวลาออกงานต้องหลังเวลาเข้างาน');
        if ($date === $today && max($d['in'] ?? '', $d['out'] ?? '') > date('H:i')) fail('ระบุเวลาที่ยังมาไม่ถึงไม่ได้');
        if (mb_strlen($reason) < 5) fail('กรุณาระบุเหตุผลอย่างน้อย 5 ตัวอักษร');
        if (q("SELECT 1 FROM requests WHERE emp_id=? AND type='time' AND status IN ('pending','checked') AND payload LIKE ?", [$emp, '%"date":"' . $date . '"%'])->fetch()) fail('มีคำขอแก้ไขเวลาของวันนี้ที่รออนุมัติอยู่แล้ว');
    } elseif ($type === 'leave') {
        $d = ['kind' => $in['kind'] ?? '', 'from' => $in['from'] ?? '', 'to' => $in['to'] ?? ''];
        if (!in_array($d['kind'], LEAVE_KINDS, true)) fail('เลือกประเภทการลา');
        if (!validDate($d['from']) || !validDate($d['to'])) fail('เลือกวันที่ลา');
        if ($d['to'] < $d['from']) fail('วันสิ้นสุดต้องไม่ก่อนวันเริ่มลา');
        if ($d['from'] < date('Y-m-d', strtotime('-60 days')) || $d['to'] > date('Y-m-d', strtotime('+365 days'))) fail('ช่วงวันที่ลาอยู่นอกช่วงที่รับได้');
        $d['days'] = (int)((strtotime($d['to']) - strtotime($d['from'])) / 86400) + 1;
        if ($d['days'] > 60) fail('ลาติดต่อกันได้ไม่เกิน 60 วันต่อคำขอ');
        if (mb_strlen($reason) < 3) fail('กรุณาระบุเหตุผลการลา');
    } elseif ($type === 'timesheet') {
        $m = $in['month'] ?? '';
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) || $m > date('Y-m')) fail('เลือกเดือนที่ต้องการส่งสรุป (ไม่เกินเดือนปัจจุบัน)');
        if (q("SELECT 1 FROM requests WHERE emp_id=? AND type='timesheet' AND status IN ('pending','checked','approved') AND payload LIKE ?", [$emp, '%"month":"' . $m . '"%'])->fetch()) fail('เดือนนี้ส่งสรุปไปแล้ว (รออนุมัติหรืออนุมัติแล้ว)');
        $d = ['month' => $m, 'summary' => timesheetSummary($emp, $m)];
        if (!$d['summary']['days']) fail('เดือนนี้ไม่มีข้อมูลการลงเวลา');
    } elseif ($type === 'profile') {
        $e = profileRow($emp); $in = $in['fields'] ?? [];
        if (!is_array($in)) fail('ข้อมูลไม่ถูกต้อง');
        $c = cleanProfileInput($in, false); $changes = []; $before = [];
        foreach ($c as $f => $v) {
            if ($v === currentValue($e, $f)) continue;
            if ($f === 'photo') { $changes[$f] = $v; continue; }
            if (in_array($f, SENSITIVE_FIELDS, true)) { $adminOnly = 1; $changes[$f] = in_array($f, ['id_card', 'bank_acc'], true) ? enc($v) : $v; continue; }
            $changes[$f] = $v; $before[$f] = currentValue($e, $f);
        }
        if (!$changes) fail('ไม่มีข้อมูลที่เปลี่ยนแปลง');
        if (q("SELECT 1 FROM requests WHERE emp_id=? AND type='profile' AND status IN ('pending','checked')", [$emp])->fetch()) fail('มีคำขอแก้ไขประวัติส่วนตัวที่รออนุมัติอยู่แล้ว กรุณารอผลหรือยกเลิกคำขอเดิมก่อน');
        $d = ['changes' => $changes, 'before' => $before]; if (mb_strlen($reason) < 1) $reason = 'ขอแก้ไขประวัติส่วนตัว';
    } else fail('ประเภทคำขอไม่ถูกต้อง');
    q('INSERT INTO requests (type, emp_id, admin_only, payload, reason, created_at) VALUES (?,?,?,?,?,?)', [$type, $emp, $adminOnly, json_encode($d, JSON_UNESCAPED_UNICODE), $reason, date('Y-m-d H:i:s')]);
    return (int)db()->lastInsertId();
}
function roleList($v) { return array_values(array_intersect(array_keys(APPROVER_TH), array_map('trim', explode(',', (string)$v)))); }
function approvalConfig() {
    $s = settings();
    return ['flow' => ($s['approvalFlow'] ?? 'single') === 'two' ? 'two' : 'single',
            'check' => roleList($s['checkRoles'] ?? 'manager,vice'), 'approve' => roleList($s['approveRoles'] ?? 'manager,vice,president')];
}
// ชื่อผู้ดำเนินการที่บันทึกไว้ในคำขอ เช่น "สมชาย (ประธาน)"
function whoLabel($u) {
    if ($u['role'] === 'admin') return 'ผู้ดูแลระบบ';
    return $u['name'] . ' (' . (APPROVER_TH[$u['title'] ?? ''] ?? $u['id']) . ')';
}
// การกระทำที่ผู้ใช้คนนี้ทำกับคำขอนี้ได้ตอนนี้: check (ตรวจ) / approve (อนุมัติ) / reject (ไม่อนุมัติ)
function requestActions($u, $r, $cfg = null) {
    if (!in_array($r['status'], ['pending', 'checked'], true)) return [];
    $cfg = $cfg ?: approvalConfig(); $two = $cfg['flow'] === 'two' && !$r['admin_only'];
    if ($u['role'] === 'admin') return $r['status'] === 'checked' || !$two ? ['approve', 'reject'] : ['check', 'approve', 'reject'];
    if ($u['role'] !== 'manager' || $r['admin_only'] || $r['emp_id'] === $u['id']) return [];
    $t = $u['title'] ?? ''; $canC = in_array($t, $cfg['check'], true); $canA = in_array($t, $cfg['approve'], true);
    if (!$two) return $canA ? ['approve', 'reject'] : [];
    if ($r['status'] === 'pending') return array_merge($canC ? ['check'] : [], $canC || $canA ? ['reject'] : []);
    if (!$canA || ($r['checked_id'] ?? '') === $u['id']) return []; // ผู้ตรวจกับผู้อนุมัติต้องเป็นคนละคน
    return ['approve', 'reject'];
}
function presentRequest($r, $u, $cfg = null) {
    $p = json_decode($r['payload'], true) ?: []; $data = $r['type'] === 'pwreset' ? [] : $p;
    if ($r['type'] === 'profile') {
        $list = [];
        foreach ($p['changes'] ?? [] as $f => $v) {
            $it = ['field' => $f];
            if ($f === 'photo') $it['photo'] = $v === '' ? '' : $v;
            elseif (in_array($f, ['id_card', 'bank_acc'], true)) { $it['sensitive'] = true; $it['to'] = $u['role'] === 'admin' ? maskVal(dec($v)) : null; }
            elseif ($f === 'bank_name') { $it['sensitive'] = true; $it['to'] = $u['role'] === 'admin' ? $v : null; }
            else { $it['from'] = $p['before'][$f] ?? ''; $it['to'] = $v; }
            $list[] = $it;
        }
        $data = ['changes' => $list];
    }
    $acts = requestActions($u, $r, $cfg);
    return ['id' => (int)$r['id'], 'type' => $r['type'], 'empId' => $r['emp_id'], 'name' => $r['name'] ?? '(ลบแล้ว)', 'status' => $r['status'], 'adminOnly' => (bool)$r['admin_only'],
        'reason' => $r['reason'], 'createdAt' => $r['created_at'], 'decidedBy' => $r['decided_by'], 'decidedAt' => $r['decided_at'], 'note' => $r['decision_note'],
        'checkedBy' => $r['checked_by'] ?? null, 'checkedAt' => $r['checked_at'] ?? null, 'checkNote' => $r['check_note'] ?? null,
        'data' => $data, 'actions' => $acts, 'canDecide' => (bool)$acts,
        'canCancel' => in_array($r['status'], ['pending', 'checked'], true) && $r['emp_id'] === $u['id']];
}
function listRequests($u, $scope, $status) {
    $sql = 'SELECT r.*, e.name FROM requests r LEFT JOIN employees e ON e.id = r.emp_id WHERE 1'; $p = [];
    if ($scope === 'mine') { $sql .= ' AND r.emp_id = ?'; $p[] = $u['id']; }
    else {
        if (!in_array($u['role'], ['admin', 'manager'], true)) fail('ไม่มีสิทธิ์', 403);
        if ($scope === 'inbox') $sql .= " AND r.status IN ('pending','checked')";
    }
    if ($status && $scope !== 'inbox') { $sql .= ' AND r.status = ?'; $p[] = $status; }
    $rows = q("$sql ORDER BY (r.status IN ('pending','checked')) DESC, r.id DESC LIMIT 300", $p)->fetchAll(); $cfg = approvalConfig();
    if ($scope === 'inbox') $rows = array_values(array_filter($rows, fn($r) => requestActions($u, $r, $cfg)));
    return array_map(fn($r) => presentRequest($r, $u, $cfg), $rows);
}
function pendingCount($u) {
    if (!in_array($u['role'], ['admin', 'manager'], true)) return 0;
    $cfg = approvalConfig(); $n = 0;
    foreach (q("SELECT * FROM requests WHERE status IN ('pending','checked') LIMIT 500") as $r) if (requestActions($u, $r, $cfg)) $n++;
    return $n;
}
function tempPassword() { // รหัสชั่วคราว 8 ตัว ไม่มีตัวที่สับสนง่าย (0/O, 1/l/I)
    $a = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'; $o = '';
    for ($i = 0; $i < 8; $i++) $o .= $a[random_int(0, strlen($a) - 1)];
    return $o;
}
function issueTempPassword($empId) {
    $t = tempPassword();
    q('UPDATE employees SET password_hash = ?, must_change = 1 WHERE id = ?', [password_hash($t, PASSWORD_DEFAULT), $empId]);
    return $t;
}
function decideRequest($u, $id, $decision, $note) {
    if (!in_array($u['role'], ['admin', 'manager'], true)) fail('เฉพาะผู้ตรวจ/ผู้อนุมัติหรือผู้ดูแลระบบเท่านั้น', 403);
    if (!in_array($decision, ['check', 'approve', 'reject'], true)) fail('คำสั่งไม่ถูกต้อง');
    $note = str($note, 500); db()->beginTransaction();
    $r = q('SELECT * FROM requests WHERE id = ? FOR UPDATE', [$id])->fetch();
    if (!$r) fail('ไม่พบคำขอ', 404);
    if (!in_array($r['status'], ['pending', 'checked'], true)) fail('คำขอนี้ถูกดำเนินการไปแล้ว');
    $cfg = approvalConfig();
    if (!in_array($decision, requestActions($u, $r, $cfg), true)) {
        if ($r['emp_id'] === $u['id']) fail('ไม่สามารถตรวจหรืออนุมัติคำขอของตัวเองได้ ต้องให้ผู้อื่นหรือผู้ดูแลระบบดำเนินการ');
        if ($r['admin_only']) fail('คำขอนี้เกี่ยวกับข้อมูลสำคัญ ต้องให้ผู้ดูแลระบบอนุมัติ');
        if ($decision === 'approve' && $r['status'] === 'pending' && $cfg['flow'] === 'two') fail('คำขอนี้ต้องผ่านการตรวจก่อนจึงจะอนุมัติได้');
        if ($r['status'] === 'checked' && ($r['checked_id'] ?? '') === $u['id']) fail('ผู้ตรวจและผู้อนุมัติต้องเป็นคนละคน คำขอนี้ตรวจโดยคุณแล้ว ต้องให้ผู้อนุมัติท่านอื่นดำเนินการ');
        fail('ตำแหน่งของคุณไม่มีสิทธิ์ในขั้นตอนนี้ (ผู้ดูแลระบบกำหนดสิทธิ์ได้ที่หน้า ตั้งค่า > ผู้ตรวจ / ผู้อนุมัติ)');
    }
    $now = date('Y-m-d H:i:s'); $who = whoLabel($u);
    if ($decision === 'check') {
        q("UPDATE requests SET status = 'checked', checked_by = ?, checked_id = ?, checked_at = ?, check_note = ? WHERE id = ?", [$who, $u['id'], $now, $note, $id]);
        db()->commit(); return ['step' => 'checked'];
    }
    if ($decision === 'reject' && mb_strlen($note) < 3) fail('กรุณาระบุเหตุผลที่ไม่อนุมัติ');
    $p = json_decode($r['payload'], true) ?: []; $extra = [];
    if ($decision === 'approve') {
        if ($r['type'] === 'pwreset') {
            if (!q('SELECT 1 FROM employees WHERE id = ?', [$r['emp_id']])->fetch()) fail('ไม่พบพนักงานคนนี้แล้ว');
            $extra['temp'] = issueTempPassword($r['emp_id']); $extra['empId'] = $r['emp_id'];
            if ($note === '') $note = 'ออกรหัสผ่านชั่วคราวให้แล้ว';
        }
        if ($r['type'] === 'time') applyTimeCorrection($r['emp_id'], $p, $r['id']);
        elseif ($r['type'] === 'profile') {
            $set = []; $v = [];
            foreach ($p['changes'] as $f => $val) {
                $col = ['id_card' => 'id_card_enc', 'bank_acc' => 'bank_acc_enc'][$f] ?? $f;
                $set[] = "$col = ?"; $v[] = ($val === '' && in_array($f, ['photo', 'birth_date'], true)) ? null : $val;
            }
            if ($set) q('UPDATE employees SET ' . implode(', ', $set) . ' WHERE id = ?', [...$v, $r['emp_id']]);
        }
    }
    q('UPDATE requests SET status = ?, decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ?', [$decision === 'approve' ? 'approved' : 'rejected', $who, $now, $note, $id]);
    db()->commit();
    return $extra;
}

/* ---------- ลืมรหัสผ่าน ---------- */
// เปิดสาธารณะ: ตอบเหมือนกันเสมอ ไม่บอกว่ามีรหัสพนักงานนี้หรือไม่ (กันการสุ่มเดารหัส)
function forgotRequest($id, $note) {
    $id = str($id, 30);
    if ($id !== '' && $id !== 'admin' && q('SELECT 1 FROM employees WHERE id = ?', [$id])->fetch()
        && !q("SELECT 1 FROM requests WHERE type = 'pwreset' AND emp_id = ? AND status = 'pending'", [$id])->fetch()
        && (int)q("SELECT COUNT(*) FROM requests WHERE type = 'pwreset' AND status = 'pending'")->fetchColumn() < 100)
        q("INSERT INTO requests (type, emp_id, admin_only, payload, reason, created_at) VALUES ('pwreset', ?, 1, '{}', ?, ?)", [$id, str($note, 200), date('Y-m-d H:i:s')]);
}
function changeOwnPassword($u, $old, $new) {
    if (!in_array($u['role'], ['employee', 'manager'], true)) fail('ผู้ดูแลระบบเปลี่ยนรหัสผ่านที่หน้า "ตั้งค่า"', 403);
    $e = profileRow($u['id']);
    if (!$e || !password_verify($old, $e['password_hash'])) { sleep(1); fail('รหัสผ่านเดิมไม่ถูกต้อง'); }
    if (mb_strlen($new) < 6) fail('รหัสผ่านใหม่ต้องมีอย่างน้อย 6 ตัวอักษร');
    if ($new === $old) fail('รหัสผ่านใหม่ต้องไม่ซ้ำกับรหัสเดิม');
    q('UPDATE employees SET password_hash = ?, must_change = 0 WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
}

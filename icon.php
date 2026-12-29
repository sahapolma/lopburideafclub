<?php
// ไอคอนแอป: ใช้โลโก้ที่อัปโหลดไว้ (ถ้ามี และเซิร์ฟเวอร์มี GD) ไม่เช่นนั้นใช้ไอคอนมาตรฐาน
require __DIR__ . '/config.php';
$size = (int)($_GET['size'] ?? 192); if (!in_array($size, [180, 192, 512], true)) $size = 192;
header('Content-Type: image/png'); header('Cache-Control: public, max-age=3600');
$logo = null;
try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS);
    $logo = $pdo->query("SELECT value FROM settings WHERE name = 'appLogo'")->fetchColumn() ?: null;
} catch (Throwable $e) {}
if ($logo && function_exists('imagecreatefromstring') && ($src = @imagecreatefromstring(base64_decode(substr($logo, strpos($logo, ',') + 1))))) {
    $im = imagecreatetruecolor($size, $size);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    $w = imagesx($src); $h = imagesy($src); $box = (int)($size * 0.7); $k = min($box / $w, $box / $h);
    $nw = max(1, (int)($w * $k)); $nh = max(1, (int)($h * $k));
    imagealphablending($im, true);
    imagecopyresampled($im, $src, (int)(($size - $nw) / 2), (int)(($size - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
    imagepng($im); exit;
}
readfile(__DIR__ . "/icon-$size.png");

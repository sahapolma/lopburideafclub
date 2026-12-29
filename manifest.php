<?php
// Web App Manifest: ชื่อและสีตามธีมที่ตั้งไว้ในหน้า "ตั้งค่า"
require __DIR__ . '/config.php';
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache');
$name = 'FaceTime Attendance'; $theme = 'blue';
try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS);
    $s = $pdo->query("SELECT name, value FROM settings WHERE name IN ('appName','theme')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $name = $s['appName'] ?? $name; $theme = $s['theme'] ?? $theme;
} catch (Throwable $e) { /* ใช้ค่าเริ่มต้น */ }
$colors = ['blue' => '#1e3a8a', 'emerald' => '#065f46', 'teal' => '#115e59', 'violet' => '#4c1d95', 'sunset' => '#9a3412', 'rose' => '#9f1239'];
echo json_encode([
    'name' => $name, 'short_name' => mb_substr($name, 0, 12), 'description' => 'ระบบลงเวลาด้วยใบหน้า',
    'lang' => 'th', 'dir' => 'ltr', 'start_url' => './', 'scope' => './', 'id' => './',
    'display' => 'standalone', 'orientation' => 'any',
    'theme_color' => $colors[$theme] ?? $colors['blue'], 'background_color' => '#f1f5f9',
    'icons' => [
        ['src' => 'icon.php?size=192', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'],
        ['src' => 'icon.php?size=512', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

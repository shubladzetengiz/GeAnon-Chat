<?php
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

session_set_cookie_params(['lifetime'=>0,'path'=>'/','domain'=>'','secure'=>!empty($_SERVER['HTTPS']),'httponly'=>true,'samesite'=>'Lax']);
session_start();
$db = new PDO('sqlite:' . dirname(__DIR__) . '/chat.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$in       = json_decode(file_get_contents('php://input'), true) ?? [];
$code     = strtoupper(trim($in['room']     ?? ''));
$nickname = trim($in['nickname'] ?? '');
$isTyping = !empty($in['typing']);
$csrf     = $in['csrf_token'] ?? '';

if (!$code || !$nickname) { echo json_encode(['error' => 'invalid']); exit; }
if (!preg_match('/^[A-F0-9]{8}$/', $code)) { echo json_encode(['error' => 'invalid']); exit; }
if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) { echo json_encode(['error' => 'csrf']); exit; }
$now = time();
$last = (int)($_SESSION['rl_ping'] ?? 0);
if ($now - $last < 0) { echo json_encode(['error' => 'ratelimit']); exit; }
$_SESSION['rl_ping'] = $now;

$s = $db->prepare("SELECT * FROM rooms WHERE code = ?");
$s->execute([$code]);
$room = $s->fetch(PDO::FETCH_ASSOC);
if (!$room) { echo json_encode(['error' => 'not found']); exit; }

$sessionNick = $_SESSION["room_{$room['id']}_nick"] ?? null;
if (!$sessionNick || $sessionNick !== $nickname) { echo json_encode(['error' => 'auth']); exit; }

if ($isTyping) {
    $db->prepare("UPDATE participants SET last_ping = datetime('now'), typing_at = datetime('now') WHERE room_id = ? AND nickname = ? AND left_at IS NULL")
       ->execute([$room['id'], $nickname]);
} else {
    $db->prepare("UPDATE participants SET last_ping = datetime('now') WHERE room_id = ? AND nickname = ? AND left_at IS NULL")
       ->execute([$room['id'], $nickname]);
}

$dead = $db->prepare("SELECT id, nickname FROM participants WHERE room_id = ? AND left_at IS NULL AND (strftime('%s','now') - strftime('%s', last_ping)) > 25");
$dead->execute([$room['id']]);
$deadRows = $dead->fetchAll(PDO::FETCH_ASSOC);

foreach ($deadRows as $dp) {
    $db->prepare("UPDATE participants SET left_at = datetime('now') WHERE id = ?")->execute([$dp['id']]);
    $db->prepare("INSERT INTO messages (room_id, author, body, is_sys) VALUES (?, 'system', ?, 1)")
       ->execute([$room['id'], $dp['nickname'] . ' დატოვა საუბარი']);
}

if (!empty($deadRows) && !$room['closed_at']) {
    $db->prepare("UPDATE rooms SET closed_at = datetime('now'), close_reason = 'left' WHERE id = ? AND closed_at IS NULL")
       ->execute([$room['id']]);
}

echo json_encode(['ok' => true]);

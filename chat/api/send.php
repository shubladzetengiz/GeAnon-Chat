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
$body     = trim($in['body']     ?? '');
$csrf     = $in['csrf_token'] ?? '';
$replyTo  = isset($in['reply_to_id']) ? (int)$in['reply_to_id'] : null;

if (!$code || !$nickname || !$body) { echo json_encode(['error' => 'invalid']); exit; }
if (!preg_match('/^[A-F0-9]{8}$/', $code)) { echo json_encode(['error' => 'invalid']); exit; }
if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) { echo json_encode(['error' => 'csrf']); exit; }
$now = time();
$last = (int)($_SESSION['rl_send'] ?? 0);
if ($now - $last < 1) { echo json_encode(['error' => 'ratelimit']); exit; }
$_SESSION['rl_send'] = $now;
$body = preg_replace('/^(.{0,4000}).*/us', '$1', $body);

$s = $db->prepare("SELECT * FROM rooms WHERE code = ? AND closed_at IS NULL");
$s->execute([$code]);
$room = $s->fetch(PDO::FETCH_ASSOC);
if (!$room) { echo json_encode(['error' => 'closed']); exit; }

$sessionNick = $_SESSION["room_{$room['id']}_nick"] ?? null;
if (!$sessionNick || $sessionNick !== $nickname) { echo json_encode(['error' => 'auth']); exit; }

$s = $db->prepare("SELECT 1 FROM participants WHERE room_id = ? AND nickname = ? AND left_at IS NULL");
$s->execute([$room['id'], $nickname]);
if (!$s->fetchColumn()) { echo json_encode(['error' => 'not participant']); exit; }

if ($replyTo) {
    $s = $db->prepare("SELECT 1 FROM messages WHERE id = ? AND room_id = ?");
    $s->execute([$replyTo, $room['id']]);
    if (!$s->fetchColumn()) { echo json_encode(['error' => 'invalid reply target']); exit; }
}

$db->prepare("UPDATE participants SET last_ping = datetime('now'), typing_at = NULL WHERE room_id = ? AND nickname = ?")
   ->execute([$room['id'], $nickname]);

$s = $db->prepare("INSERT INTO messages (room_id, author, body, is_sys, reply_to_id) VALUES (?, ?, ?, 0, ?)");
$s->execute([$room['id'], $nickname, $body, $replyTo]);

echo json_encode(['ok' => true, 'id' => (int)$db->lastInsertId()]);

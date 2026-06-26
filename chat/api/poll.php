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

$code   = strtoupper(trim($_GET['room']    ?? ''));
$lastId = (int)($_GET['last_id'] ?? 0);
if (!$code || !preg_match('/^[A-F0-9]{8}$/', $code)) { echo json_encode(['error' => 'invalid']); exit; }
$now = time();
$last = (int)($_SESSION['rl_poll'] ?? 0);
if ($now - $last < 0) { echo json_encode(['error' => 'ratelimit']); exit; }
$_SESSION['rl_poll'] = $now;

$s = $db->prepare("SELECT * FROM rooms WHERE code = ?");
$s->execute([$code]);
$room = $s->fetch(PDO::FETCH_ASSOC);
if (!$room) { echo json_encode(['error' => 'not found']); exit; }

$sessionNick = $_SESSION["room_{$room['id']}_nick"] ?? null;
if (!$sessionNick) { echo json_encode(['error' => 'auth']); exit; }

$s = $db->prepare("
    SELECT m.*, r.author AS reply_to_author, r.body AS reply_to_body
    FROM messages m
    LEFT JOIN messages r ON r.id = m.reply_to_id
    WHERE m.room_id = ? AND m.id > ?
    ORDER BY m.id ASC LIMIT 200
");
$s->execute([$room['id'], $lastId]);
$msgs = $s->fetchAll(PDO::FETCH_ASSOC);

// Update last_read_id for the polling user
$db->prepare("UPDATE participants SET last_read_id = COALESCE((SELECT MAX(id) FROM messages WHERE room_id = ?), 0) WHERE room_id = ? AND nickname = ? AND left_at IS NULL")
   ->execute([$room['id'], $room['id'], $sessionNick]);

$s = $db->prepare("
    SELECT DISTINCT nickname FROM participants
    WHERE room_id = ? AND left_at IS NULL
    ORDER BY joined_at ASC
");
$s->execute([$room['id']]);
$parts = array_column($s->fetchAll(PDO::FETCH_ASSOC), 'nickname');

$s = $db->prepare("
    SELECT nickname FROM participants
    WHERE room_id = ? AND left_at IS NULL
      AND typing_at IS NOT NULL
      AND (strftime('%s','now') - strftime('%s', typing_at)) < 4
");
$s->execute([$room['id']]);
$typing = $s->fetchAll(PDO::FETCH_COLUMN);

// Get other participant's last_read_id
$s = $db->prepare("SELECT last_read_id FROM participants WHERE room_id = ? AND nickname != ? AND left_at IS NULL");
$s->execute([$room['id'], $sessionNick]);
$otherLastReadId = (int)($s->fetchColumn() ?: 0);

$goneNick = null;
if ($room['closed_at']) {
    if ($room['close_reason'] === 'left') {
        $s = $db->prepare("SELECT nickname FROM participants WHERE room_id = ? AND left_at IS NOT NULL ORDER BY left_at DESC LIMIT 1");
        $s->execute([$room['id']]);
        $goneNick = $s->fetchColumn() ?: null;
    } elseif ($room['close_reason'] === 'closed') {
        $goneNick = $room['closed_by_nick'] ?: null;
    }
}

echo json_encode([
    'messages'          => $msgs,
    'participants'      => $parts,
    'typing'            => $typing,
    'closed'            => !empty($room['closed_at']),
    'close_reason'      => $room['close_reason'],
    'gone_nick'         => $goneNick,
    'other_last_read_id'=> $otherLastReadId,
]);

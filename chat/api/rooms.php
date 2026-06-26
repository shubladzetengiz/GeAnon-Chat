<?php
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

$db = new PDO('sqlite:' . dirname(__DIR__) . '/chat.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$deadParticipants = $db->query("
    SELECT p.id, p.room_id, p.nickname
    FROM participants p
    JOIN rooms r ON r.id = p.room_id
    WHERE p.left_at IS NULL
      AND r.closed_at IS NULL
      AND (strftime('%s','now') - strftime('%s', p.last_ping)) > 25
")->fetchAll(PDO::FETCH_ASSOC);

$byRoom = [];
foreach ($deadParticipants as $p) {
    $byRoom[$p['room_id']][] = $p;
}

foreach ($byRoom as $roomId => $deadList) {
    foreach ($deadList as $dp) {
        $db->prepare("UPDATE participants SET left_at = datetime('now') WHERE id = ?")
           ->execute([$dp['id']]);
        $db->prepare("INSERT INTO messages (room_id, author, body, is_sys) VALUES (?, 'system', ?, 1)")
           ->execute([$roomId, $dp['nickname'] . ' დატოვა საუბარი']);
    }
    $db->prepare("UPDATE rooms SET closed_at = datetime('now'), close_reason = 'left' WHERE id = ? AND closed_at IS NULL")
       ->execute([$roomId]);
}

$rows = $db->query("
    SELECT r.code, r.topic, r.category, r.max_users,
           COUNT(DISTINCT CASE WHEN p.left_at IS NULL THEN p.id END) AS active_count,
           COUNT(DISTINCT CASE WHEN m.is_sys = 0 THEN m.id END)      AS mcount,
           MAX(CASE WHEN m.is_sys = 0 THEN m.sent_at END)            AS last_msg,
           r.created_at
    FROM rooms r
    LEFT JOIN participants p ON p.room_id = r.id
    LEFT JOIN messages     m ON m.room_id = r.id
    WHERE r.closed_at IS NULL
    GROUP BY r.id
    HAVING active_count < r.max_users
    ORDER BY r.created_at DESC
    LIMIT 100
")->fetchAll(PDO::FETCH_ASSOC);

echo json_encode(['rooms' => $rows]);

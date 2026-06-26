<?php
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '',
    'secure' => !empty($_SERVER['HTTPS']),
    'httponly' => true,
    'samesite' => 'Lax'
]);
session_start();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function checkRateLimit(string $key, int $minSeconds = 1): bool {
    $now = time();
    $last = (int)($_SESSION["rl_$key"] ?? 0);
    if ($now - $last < $minSeconds) return false;
    $_SESSION["rl_$key"] = $now;
    return true;
}

$db = new PDO('sqlite:' . __DIR__ . '/chat.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('PRAGMA journal_mode=WAL');
$db->exec('PRAGMA foreign_keys=ON');
$db->exec("
    CREATE TABLE IF NOT EXISTS rooms (
        id             INTEGER PRIMARY KEY AUTOINCREMENT,
        code           TEXT UNIQUE NOT NULL,
        topic          TEXT NOT NULL,
        category       TEXT NOT NULL CHECK(category IN ('საუბარი','გაცნობა')),
        max_users      INTEGER NOT NULL DEFAULT 2,
        created_at     TEXT DEFAULT (datetime('now')),
        closed_at      TEXT DEFAULT NULL,
        close_reason   TEXT DEFAULT NULL,
        closed_by_nick TEXT DEFAULT NULL
    );
    CREATE TABLE IF NOT EXISTS participants (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id   INTEGER NOT NULL REFERENCES rooms(id),
        nickname  TEXT NOT NULL,
        sess      TEXT NOT NULL,
        joined_at TEXT DEFAULT (datetime('now')),
        last_ping TEXT DEFAULT (datetime('now')),
        typing_at TEXT DEFAULT NULL,
        left_at   TEXT DEFAULT NULL,
        last_read_id INTEGER DEFAULT 0
    );
    CREATE TABLE IF NOT EXISTS messages (
        id      INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id INTEGER NOT NULL REFERENCES rooms(id),
        author  TEXT NOT NULL,
        body    TEXT NOT NULL,
        is_sys  INTEGER NOT NULL DEFAULT 0,
        reply_to_id INTEGER DEFAULT NULL,
        sent_at TEXT DEFAULT (datetime('now'))
    );
    CREATE INDEX IF NOT EXISTS idx_messages_room_id_id ON messages(room_id, id);
");
try { $db->exec("ALTER TABLE messages ADD COLUMN reply_to_id INTEGER DEFAULT NULL"); } catch (PDOException $e) {}
try { $db->exec("ALTER TABLE participants ADD COLUMN last_read_id INTEGER DEFAULT 0"); } catch (PDOException $e) {}

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function redirect(string $u): never { header("Location: $u"); exit; }
function isValidRoomCode(string $code): bool { return (bool)preg_match('/^[A-F0-9]{8}$/', $code); }
function getRoom(PDO $db, string $code): array|false {
    $s = $db->prepare("SELECT * FROM rooms WHERE code=?");
    $s->execute([$code]);
    return $s->fetch(PDO::FETCH_ASSOC);
}

$page = $_GET['page'] ?? 'home';
$code = strtoupper(trim($_GET['room'] ?? $_POST['room'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['act'] ?? '';

    if ($act === 'create') {
        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            $_SESSION['err'] = 'უსაფრთხოების შეცდომა. განაახლეთ გვერდი.'; redirect('?page=home');
        }
        if (!checkRateLimit('create', 3)) {
            $_SESSION['err'] = 'ძალიან ხშირად. დაიცადეთ ცოტა ხანი.'; redirect('?page=home');
        }
        $nick  = trim($_POST['nickname']  ?? '');
        $topic = trim($_POST['topic']     ?? '');
        $cat   = $_POST['category']       ?? '';
        if (!$nick || !$topic || !in_array($cat, ['საუბარი','გაცნობა'])) {
            $_SESSION['err'] = 'შეავსეთ ყველა ველი.'; redirect('?page=home');
        }
        $nick  = preg_replace('/^(.{0,30}).*/us', '$1', $nick);
        $topic = preg_replace('/^(.{0,120}).*/us', '$1', $topic);
        $s = $db->prepare("SELECT 1 FROM rooms WHERE topic=? AND closed_at IS NULL");
        $s->execute([$topic]);
        if ($s->fetchColumn()) {
            $_SESSION['err'] = 'ოთახი ასეთი თემით უკვე არსებობს.'; redirect('?page=home');
        }
        $maxAttempts = 5;
        $attempt = 0;
        do {
            $code = strtoupper(bin2hex(random_bytes(4)));
            try {
                $db->prepare("INSERT INTO rooms (code,topic,category,max_users) VALUES (?,?,?,2)")
                   ->execute([$code,$topic,$cat]);
                break;
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000' || ++$attempt >= $maxAttempts) {
                    throw $e;
                }
            }
        } while (true);
        $rid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO participants (room_id,nickname,sess) VALUES (?,?,?)")
           ->execute([$rid,$nick,session_id()]);
        $_SESSION["room_{$rid}_nick"] = $nick;
        session_regenerate_id(true);
        redirect("?page=room&room={$code}");
    }

    if ($act === 'enter') {
        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            $_SESSION['err'] = 'უსაფრთხოების შეცდომა. განაახლეთ გვერდი.'; redirect('?page=home');
        }
        if (!checkRateLimit('enter', 1)) {
            $_SESSION['err'] = 'ძალიან ხშირად. დაიცადეთ ცოტა ხანი.'; redirect('?page=home');
        }
        $nick = trim($_POST['nickname'] ?? '');
        $code = strtoupper(trim($_POST['code'] ?? ''));
        $room = getRoom($db, $code);
        if (!$room)             { $_SESSION['err']='ოთახი ვერ მოიძებნა.'; redirect('?page=home'); }
        if ($room['closed_at']) { $_SESSION['err']='ოთახი დახურულია.';   redirect('?page=home'); }
        if (!$nick)             { $_SESSION['err']='შეიყვანეთ ნიკი.';   redirect('?page=home'); }
        $nick = preg_replace('/^(.{0,30}).*/us', '$1', $nick);
        $s = $db->prepare("SELECT COUNT(*) FROM participants WHERE room_id=? AND left_at IS NULL");
        $s->execute([$room['id']]);
        if ((int)$s->fetchColumn() >= $room['max_users']) {
            $_SESSION['err'] = 'ოთახი სავსეა.'; redirect('?page=home');
        }
        $s = $db->prepare("SELECT 1 FROM participants WHERE room_id=? AND nickname=? AND left_at IS NULL");
        $s->execute([$room['id'],$nick]);
        if ($s->fetchColumn()) {
            $_SESSION['err']='ნიკი დაკავებულია.'; $_SESSION['enter_code']=$code; redirect('?page=home');
        }
        $db->prepare("INSERT INTO participants (room_id,nickname,sess) VALUES (?,?,?)")
           ->execute([$room['id'],$nick,session_id()]);
        $db->prepare("INSERT INTO messages (room_id,author,body,is_sys) VALUES (?,'system',?,1)")
           ->execute([$room['id'], $nick.' შემოუერთდა საუბარს']);
        $_SESSION["room_{$room['id']}_nick"] = $nick;
        session_regenerate_id(true);
        redirect("?page=room&room={$code}");
    }

    if ($act === 'close' && $code) {
        if (!isValidRoomCode($code)) { $_SESSION['err'] = 'არასწორი კოდი.'; redirect('?page=home'); }
        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'] ?? '')) {
            $_SESSION['err'] = 'უსაფრთხოების შეცდომა. განაახლეთ გვერდი.'; redirect('?page=home');
        }
        if (!checkRateLimit('close', 2)) {
            $_SESSION['err'] = 'ძალიან ხშირად. დაიცადეთ ცოტა ხანი.'; redirect('?page=home');
        }
        $room = getRoom($db, $code);
        if ($room && !$room['closed_at']) {
            $snick = $_SESSION["room_{$room['id']}_nick"] ?? null;
            if (!$snick) { $_SESSION['err'] = 'თქვენ არ ხართ ოთახში.'; redirect('?page=home'); }
            $s = $db->prepare("SELECT 1 FROM participants WHERE room_id=? AND nickname=? AND left_at IS NULL");
            $s->execute([$room['id'], $snick]);
            if (!$s->fetchColumn()) { $_SESSION['err'] = 'თქვენ არ ხართ მონაწილე.'; redirect('?page=home'); }
            $db->prepare("INSERT INTO messages (room_id,author,body,is_sys) VALUES (?,'system',?,1)")
               ->execute([$room['id'], $snick.' დაასრულა საუბარი']);
            $db->prepare("UPDATE rooms SET closed_at=datetime('now'),close_reason='closed',closed_by_nick=? WHERE id=?")
               ->execute([$snick, $room['id']]);
        }
        redirect("?page=room&room={$code}");
    }
}

$room=null; $nick=null;
if ($page==='room' && $code) {
    $room = getRoom($db,$code);
    if (!$room) redirect('?page=home');
    $nick = $_SESSION["room_{$room['id']}_nick"] ?? null;
    if (!$nick) redirect('?page=home');
}

$err       = $_SESSION['err']        ?? '';
$enterCode = $_SESSION['enter_code'] ?? '';
unset($_SESSION['err'],$_SESSION['enter_code']);
?>
<!DOCTYPE html>
<html lang="ka">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>AnonChat<?php if($room): ?> · <?php echo h($room['topic']); endif; ?></title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --bg:#0f0f17;--surface:#1a1a2e;--surface2:#16213e;--border:#2a2a4a;
  --primary:#6C63FF;--primary-h:#857dff;--accent:#43C59E;
  --danger:#FF6584;--warn:#F7A347;--text:#e8e8f8;--muted:#7a7a9a;
  --radius:14px;--radius-sm:8px;--shadow:0 8px 32px rgba(0,0,0,.5);--tr:.18s ease;
}
html{scroll-behavior:smooth}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;background:var(--bg);color:var(--text);min-height:100vh;line-height:1.6}
a{color:var(--primary);text-decoration:none}
button,input,textarea{font-family:inherit;font-size:inherit}
::-webkit-scrollbar{width:6px}::-webkit-scrollbar-track{background:transparent}::-webkit-scrollbar-thumb{background:var(--border);border-radius:3px}
.w-full{width:100%}

.badge{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:20px;font-size:12px;font-weight:600}
.badge-chat{background:rgba(108,99,255,.18);color:#a09aff;border:1px solid rgba(108,99,255,.3)}
.badge-meet{background:rgba(247,163,71,.18);color:#f7a347;border:1px solid rgba(247,163,71,.3)}
.badge-closed{background:rgba(255,101,132,.18);color:#ff6584;border:1px solid rgba(255,101,132,.3)}
.badge-open{background:rgba(67,197,158,.18);color:#43c59e;border:1px solid rgba(67,197,158,.3)}

.btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:10px 20px;border-radius:var(--radius-sm);font-weight:600;font-size:14px;border:none;cursor:pointer;transition:all var(--tr);white-space:nowrap;text-decoration:none}
.btn-primary{background:var(--primary);color:#fff}.btn-primary:hover{background:var(--primary-h);transform:translateY(-1px);box-shadow:0 4px 16px rgba(108,99,255,.4)}
.btn-accent{background:var(--accent);color:#0f1a16;font-weight:700}.btn-accent:hover{filter:brightness(1.1);transform:translateY(-1px)}
.btn-danger{background:var(--danger);color:#fff}.btn-danger:hover{filter:brightness(1.1)}
.btn-ghost{background:transparent;color:var(--muted);border:1px solid var(--border)}.btn-ghost:hover{border-color:var(--primary);color:var(--primary)}
.btn-sm{padding:7px 14px;font-size:13px}

.field{width:100%;padding:11px 14px;background:var(--surface2);border:1.5px solid var(--border);border-radius:var(--radius-sm);color:var(--text);transition:border-color var(--tr),box-shadow var(--tr);outline:none}
.field:focus{border-color:var(--primary);box-shadow:0 0 0 3px rgba(108,99,255,.15)}
.field::placeholder{color:var(--muted)}
.label{font-size:12px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.6px;margin-bottom:6px;display:block}

.rtabs{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.rtab input[type=radio]{display:none}
.rtab span{display:flex;align-items:center;justify-content:center;gap:6px;padding:10px;border-radius:var(--radius-sm);border:1.5px solid var(--border);font-weight:600;font-size:14px;cursor:pointer;transition:all var(--tr);background:var(--surface2);color:var(--muted)}
.rtab input:checked+span{border-color:var(--primary);background:rgba(108,99,255,.15);color:var(--text)}

.alert{padding:12px 16px;border-radius:var(--radius-sm);font-size:14px;font-weight:500;margin-bottom:16px}
.alert-err{background:rgba(255,101,132,.12);border:1px solid rgba(255,101,132,.3);color:#ff8fa8}

.home-wrap{max-width:1200px;margin:0 auto;padding:0 24px 60px}
.navbar{display:flex;align-items:center;justify-content:space-between;padding:18px 0;border-bottom:1px solid var(--border)}
.logo{font-size:22px;font-weight:800}.logo span{color:var(--primary)}
.refresh-dot{display:inline-block;width:7px;height:7px;border-radius:50%;background:var(--accent);animation:blink 1s infinite}
@keyframes blink{0%,100%{opacity:1}50%{opacity:.2}}

.hero{text-align:center;padding:44px 0 36px}
.hero-eyebrow{display:inline-flex;align-items:center;gap:6px;padding:4px 14px;border-radius:20px;background:rgba(108,99,255,.12);border:1px solid rgba(108,99,255,.25);font-size:13px;color:var(--primary);font-weight:600;margin-bottom:18px}
.hero h1{font-size:clamp(30px,6vw,54px);font-weight:800;line-height:1.12;margin-bottom:14px;background:linear-gradient(135deg,#fff 0%,#b0aaff 45%,#43C59E 100%);-webkit-background-clip:text;-webkit-text-fill-color:transparent;background-clip:text}
.hero-sub{font-size:clamp(14px,2vw,17px);color:var(--muted);max-width:500px;margin:0 auto 28px}
.hero-pills{display:flex;gap:8px;justify-content:center;flex-wrap:wrap}
.pill{display:flex;align-items:center;gap:5px;padding:5px 14px;border-radius:20px;background:var(--surface);border:1px solid var(--border);font-size:13px;color:var(--muted)}

.page-body{display:grid;grid-template-columns:340px 1fr;gap:28px;align-items:start;margin-top:32px}
@media(max-width:860px){.page-body{grid-template-columns:1fr}.content{order:1}.sidebar{order:2}}

.create-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:24px;box-shadow:var(--shadow);position:sticky;top:20px}
.create-card-title{font-size:17px;font-weight:700;margin-bottom:20px}
.form-group{margin-bottom:14px}

.cat-section{margin-bottom:32px}
.cat-header{display:flex;align-items:center;gap:10px;margin-bottom:14px;padding-bottom:12px;border-bottom:1px solid var(--border)}
.cat-icon{font-size:22px}.cat-title{font-size:18px;font-weight:700}
.cat-count{margin-left:auto;font-size:13px;color:var(--muted);background:var(--surface);border:1px solid var(--border);padding:2px 10px;border-radius:20px}

.rooms-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:12px;min-height:60px}
.room-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:18px 18px 14px;cursor:pointer;transition:all var(--tr);display:flex;flex-direction:column;gap:10px;position:relative;overflow:hidden}
.room-card::before{content:'';position:absolute;inset:0;background:linear-gradient(135deg,rgba(108,99,255,.06),transparent);opacity:0;transition:opacity var(--tr)}
.room-card:hover{border-color:var(--primary);transform:translateY(-2px);box-shadow:0 8px 24px rgba(108,99,255,.15)}
.room-card:hover::before{opacity:1}
.room-card.meet:hover{border-color:var(--warn);box-shadow:0 8px 24px rgba(247,163,71,.12)}
.room-card.meet::before{background:linear-gradient(135deg,rgba(247,163,71,.06),transparent)}
.room-card.entering{animation:cardIn .3s ease}
.room-card.leaving{animation:cardOut .3s ease forwards}
@keyframes cardIn{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:translateY(0)}}
@keyframes cardOut{from{opacity:1;transform:scale(1)}to{opacity:0;transform:scale(.95)}}
.room-card-top{display:flex;justify-content:space-between;align-items:flex-start;gap:8px}
.room-topic{font-size:15px;font-weight:700;line-height:1.35;flex:1}
.room-bottom{display:flex;align-items:center;justify-content:space-between}
.room-stats{display:flex;gap:10px;font-size:12px;color:var(--muted);align-items:center}
.slots{display:flex;gap:3px;align-items:center}
.slot{width:10px;height:10px;border-radius:50%;border:1.5px solid var(--border)}
.slot.filled{background:var(--primary);border-color:var(--primary)}
.slot.filled.meet{background:var(--warn);border-color:var(--warn)}
.room-enter-hint{font-size:12px;color:var(--primary);font-weight:600;opacity:0;transition:opacity var(--tr)}
.room-card:hover .room-enter-hint{opacity:1}
.cat-empty{background:var(--surface);border:1px dashed var(--border);border-radius:var(--radius);padding:40px;text-align:center;color:var(--muted);font-size:14px}
.cat-empty .eicon{font-size:32px;margin-bottom:10px}

.modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.75);display:flex;align-items:center;justify-content:center;z-index:100;padding:20px;opacity:0;visibility:hidden;transition:all var(--tr);backdrop-filter:blur(6px)}
.modal-overlay.open{opacity:1;visibility:visible}
.modal{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:28px;width:100%;max-width:400px;box-shadow:0 20px 60px rgba(0,0,0,.6);transform:scale(.95) translateY(10px);transition:transform var(--tr)}
.modal-overlay.open .modal{transform:scale(1) translateY(0)}
.modal-header{display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:20px;gap:12px}
.modal-title{font-size:18px;font-weight:700}
.modal-meta{font-size:13px;color:var(--muted);margin-top:4px;display:flex;align-items:center;gap:6px}
.modal-close{background:none;border:none;color:var(--muted);font-size:20px;cursor:pointer;padding:0;line-height:1;flex-shrink:0;transition:color var(--tr)}.modal-close:hover{color:var(--text)}

body.chat-page{padding:0}
.chat-layout{height:100vh;display:grid;grid-template-rows:64px auto 1fr auto auto;max-width:960px;margin:0 auto}
.chat-header{display:flex;align-items:center;justify-content:space-between;padding:0 20px;background:var(--surface);border-bottom:1px solid var(--border);gap:12px;position:sticky;top:0;z-index:10}
.chat-header-left{display:flex;align-items:center;gap:12px;min-width:0}
.back{display:flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:var(--radius-sm);background:var(--surface2);color:var(--muted);border:1px solid var(--border);flex-shrink:0;transition:all var(--tr);font-size:18px;text-decoration:none}
.back:hover{border-color:var(--primary);color:var(--primary)}
.chat-title{font-size:15px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.chat-sub{font-size:12px;color:var(--muted);display:flex;align-items:center;gap:6px;margin-top:2px;flex-wrap:wrap}
.chat-header-right{display:flex;align-items:center;gap:8px;flex-shrink:0}

.pbar{padding:8px 20px;background:var(--surface2);border-bottom:1px solid var(--border);display:flex;align-items:center;gap:8px;font-size:12px;color:var(--muted);flex-wrap:wrap}
.pbar-label{font-weight:600;white-space:nowrap}
.chip{padding:2px 10px;border-radius:20px;font-size:12px;font-weight:600;background:var(--surface);border:1px solid var(--border);color:var(--muted)}
.chip.me{border-color:var(--primary);color:var(--primary);background:rgba(108,99,255,.1)}

.waiting-bar{padding:10px 20px;background:rgba(247,163,71,.08);border-bottom:1px solid rgba(247,163,71,.2);text-align:center;font-size:13px;color:var(--warn);font-weight:500;display:flex;align-items:center;justify-content:center;gap:8px}
.waiting-dot{width:8px;height:8px;border-radius:50%;background:var(--warn);animation:pulse 1.4s infinite}
@keyframes pulse{0%,100%{opacity:1}50%{opacity:.3}}

.messages{overflow-y:auto;padding:20px;display:flex;flex-direction:column;gap:4px;background:var(--bg)}
.date-sep{display:flex;align-items:center;gap:10px;margin:12px 0;font-size:11px;color:var(--muted);font-weight:600}
.date-sep::before,.date-sep::after{content:'';flex:1;height:1px;background:var(--border)}
.sys-msg{align-self:center;background:var(--surface);border:1px solid var(--border);border-radius:20px;padding:4px 14px;font-size:12px;color:var(--muted);margin:6px 0;font-weight:500;text-align:center;max-width:80%}
.sys-msg.danger{background:rgba(255,101,132,.1);border-color:rgba(255,101,132,.25);color:#ff8fa8}
.sys-msg.join{background:rgba(67,197,158,.08);border-color:rgba(67,197,158,.2);color:#43c59e}

.msg-row{display:flex;gap:10px;align-items:flex-end;animation:msgIn .2s ease}
@keyframes msgIn{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:translateY(0)}}
.msg-row.mine{flex-direction:row-reverse}
.avatar{width:32px;height:32px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:13px;flex-shrink:0;color:#fff}
.bubble-wrap{display:flex;flex-direction:column;max-width:68%}
.msg-row.mine .bubble-wrap{align-items:flex-end}
.bubble-author{font-size:11px;font-weight:600;margin-bottom:3px;padding:0 4px}
.bubble{padding:10px 14px;border-radius:16px;font-size:15px;line-height:1.6;word-break:break-word;white-space:pre-wrap}
.msg-row:not(.mine) .bubble{background:var(--surface);border:1px solid var(--border);border-bottom-left-radius:4px}
.msg-row.mine .bubble{background:var(--primary);color:#fff;border-bottom-right-radius:4px}
.bubble-time{font-size:10px;color:var(--muted);padding:0 4px;margin-top:2px}

.typing-bar{min-height:26px;padding:4px 20px;font-size:12px;color:var(--muted);font-style:italic;display:flex;align-items:center;gap:6px;background:var(--bg)}
.typing-dots{display:flex;gap:3px;align-items:center}
.typing-dots span{width:5px;height:5px;border-radius:50%;background:var(--muted);animation:typingBounce 1.2s infinite}
.typing-dots span:nth-child(2){animation-delay:.2s}
.typing-dots span:nth-child(3){animation-delay:.4s}
@keyframes typingBounce{0%,60%,100%{transform:translateY(0)}30%{transform:translateY(-4px)}}

.input-area-wrap{position:relative;flex-shrink:0}
.input-area{padding:10px 20px 12px;background:var(--surface);border-top:1px solid var(--border)}
.input-row{display:flex;align-items:flex-end;gap:8px;background:var(--surface2);border:1.5px solid var(--border);border-radius:var(--radius);padding:6px 6px 6px 14px;transition:border-color var(--tr)}
.input-row:focus-within{border-color:var(--primary)}
.msg-input{flex:1;background:transparent;border:none;outline:none;color:var(--text);resize:none;line-height:1.5;font-size:15px;max-height:120px;padding:4px 0}
.msg-input::placeholder{color:var(--muted)}
.emoji-btn{width:36px;height:36px;border-radius:8px;border:none;background:transparent;color:var(--muted);cursor:pointer;font-size:20px;display:flex;align-items:center;justify-content:center;flex-shrink:0;transition:all var(--tr)}
.emoji-btn:hover{background:var(--border);color:var(--text)}
.send-btn{width:36px;height:36px;border-radius:8px;background:var(--primary);border:none;color:#fff;cursor:pointer;flex-shrink:0;display:flex;align-items:center;justify-content:center;transition:all var(--tr)}
.send-btn:hover{background:var(--primary-h);transform:scale(1.05)}
.send-btn svg{width:16px;height:16px}
.input-hint{font-size:11px;color:var(--muted);margin-top:5px;text-align:right}

.emoji-picker{
  position:absolute;bottom:calc(100% + 4px);left:20px;right:20px;
  background:var(--surface);border:1px solid var(--border);
  border-radius:var(--radius);
  box-shadow:0 -4px 24px rgba(0,0,0,.4);
  z-index:50;display:none;
  max-height:320px;
  flex-direction:column;
  overflow:hidden;
}
.emoji-picker.open{display:flex}
.ep-top{padding:10px 12px 8px;flex-shrink:0;display:flex;flex-direction:column;gap:8px}
.ep-search{width:100%;padding:8px 12px;background:var(--surface2);border:1.5px solid var(--border);border-radius:var(--radius-sm);color:var(--text);outline:none;font-size:14px}
.ep-search:focus{border-color:var(--primary)}
.ep-search::placeholder{color:var(--muted)}
.ep-cats{display:flex;gap:4px;overflow-x:auto;padding-bottom:2px}
.ep-cats::-webkit-scrollbar{height:3px}
.ep-cat{padding:4px 10px;border-radius:20px;font-size:12px;font-weight:600;cursor:pointer;border:1px solid var(--border);background:transparent;color:var(--muted);white-space:nowrap;transition:all var(--tr);flex-shrink:0}
.ep-cat.active{background:var(--primary);color:#fff;border-color:var(--primary)}
.ep-body{overflow-y:auto;padding:4px 12px 12px;flex:1}
.ep-grid{display:grid;grid-template-columns:repeat(auto-fill,34px);gap:2px}
.ep-emoji{width:34px;height:34px;display:flex;align-items:center;justify-content:center;font-size:20px;cursor:pointer;border-radius:6px;transition:background var(--tr);border:none;background:transparent;flex-shrink:0}
.ep-emoji:hover{background:var(--border)}
.ep-empty{text-align:center;color:var(--muted);padding:20px;font-size:13px;grid-column:1/-1}

.closed-bar{padding:14px 20px;text-align:center;background:rgba(255,101,132,.08);border-top:1px solid rgba(255,101,132,.2);color:var(--danger);font-size:14px;font-weight:600}

.fled-overlay{position:fixed;inset:0;z-index:300;background:rgba(10,10,20,.93);display:none;flex-direction:column;align-items:center;justify-content:center;gap:16px;backdrop-filter:blur(8px);text-align:center;padding:24px}
.fled-overlay.show{display:flex}
.fled-icon{font-size:72px;animation:shake .5s ease}
@keyframes shake{0%,100%{transform:translateX(0)}25%{transform:translateX(-8px)}75%{transform:translateX(8px)}}
.fled-title{font-size:26px;font-weight:800;color:var(--danger)}
.fled-sub{font-size:16px;color:var(--muted);max-width:360px}
.fled-actions{display:flex;gap:10px;flex-wrap:wrap;justify-content:center;margin-top:8px}

.reply-bar{display:none;align-items:center;gap:8px;padding:8px 14px;background:var(--surface2);border-top:1px solid var(--border);font-size:13px;color:var(--muted);flex-shrink:0}
.reply-bar span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.reply-bar button{background:none;border:none;color:var(--muted);cursor:pointer;font-size:16px;padding:2px 6px;flex-shrink:0;border-radius:4px;transition:all var(--tr)}
.reply-bar button:hover{color:var(--text);background:var(--border)}
.reply-badge{font-size:11px;color:var(--muted);margin-bottom:4px;padding:4px 8px;background:rgba(255,255,255,.06);border-radius:6px;border-left:2px solid var(--primary);cursor:pointer;display:flex;align-items:center;gap:4px;max-width:100%;overflow:hidden}
.reply-badge:hover{background:rgba(255,255,255,.1)}
.reply-badge-inner{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.read-status{display:inline-flex;align-items:center;gap:1px;font-size:10px;margin-left:4px;vertical-align:middle}
.read-status svg{width:10px;height:10px}
.read-status.delivered{color:var(--muted)}
.read-status.read{color:var(--accent)}
.typing-bubble{display:flex !important;align-items:center;gap:6px;align-self:flex-start;margin-top:4px;font-style:normal !important}
.msg-row.replying .bubble{border-color:var(--primary)!important;box-shadow:0 0 0 2px rgba(108,99,255,.25)}
.msg-reply-btn{display:inline-flex;align-items:center;gap:4px;margin-top:3px;margin-left:42px;padding:2px 8px;border:none;border-radius:6px;background:transparent;color:var(--muted);cursor:pointer;font-size:12px;transition:all var(--tr)}
.msg-reply-btn:hover{background:var(--surface2);color:var(--primary)}
.chip-typing{display:inline-flex;align-items:center;gap:2px;margin-left:4px;vertical-align:middle}
.chip-typing span{width:4px;height:4px;border-radius:50%;background:var(--muted);animation:typingBounce 1.2s infinite}
.chip-typing span:nth-child(2){animation-delay:.2s}
.chip-typing span:nth-child(3){animation-delay:.4s}
.read-status-text{font-size:9px;margin-left:2px;font-weight:500}

@media(max-width:600px){
  .chat-header{padding:0 10px}.messages{padding:12px}
  .input-area{padding:8px 12px 10px}.bubble-wrap{max-width:86%}
  .btn-label{display:none}.emoji-picker{left:8px;right:8px}
}
</style>
</head>
<body<?php if($page==='room'): ?> class="chat-page"<?php endif; ?>>

<?php if($page==='home'): ?>
<div class="home-wrap">
  <nav class="navbar">
    <div class="logo">Anon<span>Chat</span></div>
    <div style="display:flex;align-items:center;gap:10px">
      <span style="font-size:12px;color:var(--muted);display:flex;align-items:center;gap:4px"><span class="refresh-dot"></span>live</span>
    </div>
  </nav>

  <div class="hero">
    <div class="hero-eyebrow">✨ ანონიმური ჩატი რეგისტრაციის გარეშე</div>
    <h1>ილაპარაკე თავისუფლად.<br>დარჩი საკუთარ თავად.</h1>
    <p class="hero-sub">დააჭირე თემას — შედი საუბარში. სია განახლდება ყოველ წამს.</p>
    <div class="hero-pills">
      <div class="pill">⚡ 1 წმ განახლება</div>
      <div class="pill">🔒 ანონიმურად</div>
      <div class="pill">👥 1 on 1</div>
      <div class="pill">😊 ემოჯი + ძებნა</div>
      <div class="pill">⌨️ აკრეფის ინდიკატორი</div>
    </div>
  </div>

  <?php if($err): ?>
  <div class="alert alert-err" style="max-width:600px;margin:0 auto 8px"><?php echo h($err); ?></div>
  <?php endif; ?>

  <div class="page-body">
    <aside class="sidebar">
      <div class="create-card">
        <div class="create-card-title">✨ ოთახის შექმნა</div>
        <form method="POST">
          <input type="hidden" name="act" value="create">
          <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
          <div class="form-group">
            <label class="label">შენი ნიკი</label>
            <input class="field" type="text" name="nickname" placeholder="ანონიმი" maxlength="30" required>
          </div>
          <div class="form-group">
            <label class="label">საუბრის თემა</label>
            <input class="field" type="text" name="topic" placeholder="რაზე ვისაუბროთ?" maxlength="120" required>
          </div>
          <div class="form-group">
            <label class="label">კატეგორია</label>
            <div class="rtabs">
              <label class="rtab"><input type="radio" name="category" value="საუბარი" required><span>💬 საუბარი</span></label>
              <label class="rtab"><input type="radio" name="category" value="გაცნობა"><span>🤝 გაცნობა</span></label>
            </div>
          </div>
          <button type="submit" class="btn btn-primary w-full" style="margin-top:8px">შექმნა →</button>
        </form>
      </div>
    </aside>

    <div class="content">
      <?php foreach(['საუბარი'=>['icon'=>'💬','cls'=>''],'გაცნობა'=>['icon'=>'🤝','cls'=>'meet']] as $cat=>$meta): ?>
      <div class="cat-section">
        <div class="cat-header">
          <span class="cat-icon"><?php echo $meta['icon']; ?></span>
          <span class="cat-title"><?php echo h($cat); ?></span>
          <span class="cat-count" id="count-<?php echo $cat; ?>">...</span>
        </div>
        <div class="rooms-grid" id="grid-<?php echo $cat; ?>">
          <div class="cat-empty"><div class="eicon"><?php echo $meta['icon']; ?></div><div>იტვირთება...</div></div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<div class="modal-overlay" id="modalOverlay" onclick="closeModalOutside(event)">
  <div class="modal">
    <div class="modal-header">
      <div>
        <div class="modal-title">საუბარში შესვლა</div>
        <div class="modal-meta"><span id="modalTopic" style="color:var(--text);font-weight:600"></span></div>
      </div>
      <button class="modal-close" onclick="closeModal()">✕</button>
    </div>
    <form method="POST">
      <input type="hidden" name="act" value="enter">
      <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
      <input type="hidden" name="code" id="enterCode" value="">
      <div class="form-group">
        <label class="label">შენი ნიკი</label>
        <input class="field" type="text" name="nickname" id="enterNick" placeholder="რა გქვია?" maxlength="30" required autocomplete="off">
      </div>
      <button type="submit" class="btn btn-accent w-full">შესვლა →</button>
    </form>
  </div>
</div>



<script>
const CATS={'საუბარი':{icon:'💬',cls:''},'გაცნობა':{icon:'🤝',cls:'meet'}};
function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}
function timeAgo(ts){
    if(!ts)return'';
    const d=new Date(ts.replace(' ','T')+'Z');
    const diff=Math.floor((Date.now()-d.getTime())/1000);
    if(diff<5)return'ახლახან';if(diff<60)return diff+' წმ';
    if(diff<3600)return Math.floor(diff/60)+' წთ';return Math.floor(diff/3600)+' სთ';
}
function buildCard(r){
    const isMeet=r.category==='გაცნობა';
    const maxU=parseInt(r.max_users),activeU=parseInt(r.active_count);
    let slots='';for(let i=0;i<maxU;i++)slots+=`<div class="slot ${i<activeU?'filled'+(isMeet?' meet':''):''}"></div>`;
    const ago=r.last_msg?timeAgo(r.last_msg):timeAgo(r.created_at);
    return`<div class="room-card ${CATS[r.category]?.cls||''} entering" data-code="${esc(r.code)}"
        onclick="openEnter('${esc(r.code)}','${esc(r.topic).replace(/'/g,"\\'")}')">
      <div class="room-card-top"><div class="room-topic">${esc(r.topic)}</div></div>
      <div class="room-bottom">
        <div class="room-stats"><div class="slots">${slots}</div>
          <span style="font-size:11px">${activeU}/${maxU}</span>
          ${parseInt(r.mcount)>0?`<span>💬 ${r.mcount}</span>`:''}
          <span style="font-size:11px;color:var(--muted)">${ago}</span></div>
        <div class="room-enter-hint">შესვლა →</div>
      </div></div>`;
}
async function loadRooms(){
    try{
        const res=await fetch('api/rooms.php');
        const data=await res.json();
        const rooms=data.rooms||[];
        const byCat={'საუბარი':[],'გაცნობა':[]};
        rooms.forEach(r=>{if(byCat[r.category])byCat[r.category].push(r);});
        const newCodes=new Set(rooms.map(r=>r.code));
        Object.keys(CATS).forEach(cat=>{
            const grid=document.getElementById('grid-'+cat);
            const counter=document.getElementById('count-'+cat);
            const catRooms=byCat[cat]||[];
            counter.textContent=catRooms.length;
            grid.querySelectorAll('.room-card[data-code]').forEach(el=>{
                if(!newCodes.has(el.dataset.code)){el.classList.add('leaving');setTimeout(()=>el.remove(),280);}
            });
            if(!catRooms.length){
                setTimeout(()=>{if(!grid.querySelectorAll('.room-card[data-code]').length&&!grid.querySelector('.cat-empty'))
                    grid.innerHTML=`<div class="cat-empty"><div class="eicon">${CATS[cat].icon}</div><div>არ არის ღია ოთახები.</div></div>`;},300);
                return;
            }
            const empty=grid.querySelector('.cat-empty');if(empty)empty.remove();
            catRooms.forEach(room=>{
                const ex=grid.querySelector(`.room-card[data-code="${room.code}"]`);
                if(!ex){grid.insertAdjacentHTML('afterbegin',buildCard(room));}
                else{
                    const st=ex.querySelector('.room-stats');
                    if(st){
                        const isMeet=room.category==='გაცნობა';
                        const maxU=parseInt(room.max_users),activeU=parseInt(room.active_count);
                        let slots='';for(let i=0;i<maxU;i++)slots+=`<div class="slot ${i<activeU?'filled'+(isMeet?' meet':''):''}"></div>`;
                        const ago=room.last_msg?timeAgo(room.last_msg):timeAgo(room.created_at);
                        st.innerHTML=`<div class="slots">${slots}</div><span style="font-size:11px">${activeU}/${maxU}</span>`+
                            (parseInt(room.mcount)>0?`<span>💬 ${room.mcount}</span>`:'')+
                            `<span style="font-size:11px;color:var(--muted)">${ago}</span>`;
                    }
                }
            });
        });
    }catch(e){}
    setTimeout(loadRooms,1000);
}
loadRooms();
function openEnter(code,topic){
    document.getElementById('enterCode').value=code;
    if(topic)document.getElementById('modalTopic').textContent=topic;
    document.getElementById('modalOverlay').classList.add('open');
    setTimeout(()=>document.getElementById('enterNick').focus(),120);
}
function closeModal(){document.getElementById('modalOverlay').classList.remove('open');}
function closeModalOutside(e){if(e.target.id==='modalOverlay')closeModal();}
document.addEventListener('keydown',e=>{if(e.key==='Escape')closeModal();});
<?php if($enterCode): ?>openEnter(<?php echo json_encode($enterCode); ?>);<?php endif; ?>


</script>

<?php elseif($page==='room'&&$room&&$nick): ?>
<?php
$isClosed=$room['closed_at']!==null;
$catBadge=$room['category']==='გაცნობა'?'badge-meet':'badge-chat';
$catIcon=$room['category']==='გაცნობა'?'🤝':'💬';
?>
<div class="chat-layout">
  <header class="chat-header">
    <div class="chat-header-left">
      <a href="?page=home" class="back">←</a>
      <div style="min-width:0">
        <div class="chat-title"><?php echo h($room['topic']); ?></div>
        <div class="chat-sub">
          <span class="badge <?php echo $catBadge; ?>"><?php echo $catIcon; ?> <?php echo h($room['category']); ?></span>
          <?php if($isClosed): ?><span class="badge badge-closed">🔒 დახურულია</span>
          <?php else: ?><span class="badge badge-open">🟢 აქტიურია</span><?php endif; ?>
        </div>
      </div>
    </div>
    <div class="chat-header-right">
      <?php if(!$isClosed): ?>
      <form method="POST" style="display:inline" onsubmit="return confirm('დავასრულოთ საუბარი?')">
        <input type="hidden" name="act" value="close">
        <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
        <input type="hidden" name="room" value="<?php echo h($code); ?>">
        <button type="submit" class="btn btn-danger btn-sm">🔒 <span class="btn-label">დასრულება</span></button>
      </form>
      <?php endif; ?>
    </div>
  </header>

  <div class="pbar">
    <span class="pbar-label">👥</span>
    <span id="chips">...</span>
    <span style="margin-left:auto;font-size:11px;color:var(--muted)"><?php echo (int)$room['max_users']; ?> ადგილი</span>
  </div>

  <?php if(!$isClosed): ?>
  <div class="waiting-bar" id="waitingBar" style="display:none"><div class="waiting-dot"></div>თანამოსაუბრის მოლოდინი...</div>
  <?php endif; ?>

  <div class="messages" id="messages"></div>

  <?php if(!$isClosed): ?>
    <div class="input-area-wrap">
    <div id="replyBar" class="reply-bar"><span id="replyLabel"></span><button onclick="cancelReply()" type="button">✕</button></div>
    <div class="emoji-picker" id="emojiPicker">
      <div class="ep-top">
        <input class="ep-search" type="text" id="epSearch" placeholder="🔍 ძებნა სახელით..." oninput="filterEmoji(this.value)">
        <div class="ep-cats" id="epCats"></div>
      </div>
      <div class="ep-body"><div class="ep-grid" id="epGrid"></div></div>
    </div>
    <div class="input-area">
      <div class="input-row">
        <button class="emoji-btn" id="emojiBtn" onclick="toggleEmoji()" type="button">😊</button>
        <textarea class="msg-input" id="msgInput" placeholder="შეტყობინება... (Enter — გაგზავნა)" rows="1" maxlength="4000"></textarea>
        <button class="send-btn" id="sendBtn" type="button">
          <svg viewBox="0 0 24 24" fill="currentColor"><path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"/></svg>
        </button>
      </div>
      <div class="input-hint"><span id="charCount">0</span>/4000 · Shift+Enter ახალი ხაზისთვის</div>
    </div>
  </div>
  <?php else: ?>
  <div class="closed-bar">🔒 საუბარი დასრულებულია</div>
  <?php endif; ?>
</div>

<div class="fled-overlay" id="fledOverlay">
  <div class="fled-icon">🏃</div>
  <div class="fled-title" id="fledTitle">თანამოსაუბრე გაიქცა!</div>
  <div class="fled-sub" id="fledSub">საუბარი დასრულებულია.</div>
  <div class="fled-actions">
    <a href="?page=home" class="btn btn-primary">← მთავარზე</a>
  </div>
</div>

<script>
const ROOM  = <?php echo json_encode($code); ?>;
const NICK  = <?php echo json_encode($nick); ?>;
const OPEN  = <?php echo $isClosed?'false':'true'; ?>;
const MAX_U = <?php echo (int)$room['max_users']; ?>;
const CSRF_TOKEN = <?php echo json_encode($_SESSION['csrf_token']); ?>;
const ROOM_DATA = <?php echo json_encode(['code'=>$code,'topic'=>$room['topic'],'category'=>$room['category']]); ?>;

const msgsEl    = document.getElementById('messages');
const inputEl   = document.getElementById('msgInput');
const sendBtn   = document.getElementById('sendBtn');
const charEl    = document.getElementById('charCount');
const waitBar   = document.getElementById('waitingBar');
const fledEl    = document.getElementById('fledOverlay');

let lastId=0,atBottom=true,timer=null,roomClosed=!OPEN;
let allMessages=[],allParticipants=[];
let typingTimer=null,isTypingState=false;
let replyToId=null,currentOtherLastReadId=0,pollGen=0;

msgsEl.addEventListener('scroll',()=>{atBottom=msgsEl.scrollHeight-msgsEl.scrollTop-msgsEl.clientHeight<80;});
function scrollBottom(){msgsEl.scrollTop=msgsEl.scrollHeight;}

const PALETTE=['#6C63FF','#FF6584','#43C59E','#F7A347','#4FC3F7','#BA68C8','#FF8A65','#4DB6AC','#F06292','#7986CB'];
function avatarColor(n){let h=0;for(let i=0;i<n.length;i++)h=(Math.imul(31,h)+n.charCodeAt(i))|0;return PALETTE[Math.abs(h)%PALETTE.length];}
function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');}

const MONTHS=['იან','თებ','მარ','აპრ','მაი','ივნ','ივლ','აგვ','სექ','ოქტ','ნოე','დეკ'];
let prevDate='';

function renderMsg(m){
    allMessages.push(m);
    if(m.is_sys==1||m.author==='system'){
        const isDanger=(m.body||'').includes('დატოვა')||(m.body||'').includes('დაასრულა');
        const isJoin=(m.body||'').includes('შემოუერთდა');
        const div=document.createElement('div');
        div.className='sys-msg'+(isDanger?' danger':isJoin?' join':'');
        div.textContent=m.body;msgsEl.appendChild(div);return;
    }
    const isMine=m.author===NICK;
    const date=m.sent_at.slice(0,10),time=m.sent_at.slice(11,16);
    if(date!==prevDate){
        prevDate=date;
        const[y,mo,d]=date.split('-');
        const today=new Date().toISOString().slice(0,10);
        const label=date===today?'დღეს':`${parseInt(d)} ${MONTHS[parseInt(mo)-1]} ${y}`;
        const sep=document.createElement('div');sep.className='date-sep';sep.textContent=label;msgsEl.appendChild(sep);
    }
    const color=avatarColor(m.author);
    const row=document.createElement('div');
    row.className='msg-row'+(isMine?' mine':'');row.dataset.id=m.id;
    let replyHtml='';
    if(m.reply_to_id&&m.reply_to_author){
        replyHtml=`<div class="reply-badge" onclick="event.stopPropagation()">↩ <span class="reply-badge-inner">${esc(m.reply_to_author)}: ${esc(m.reply_to_body||'')}</span></div>`;
    }
    let readHtml='';
    if(isMine){
        const isRead=currentOtherLastReadId>=+m.id;
        const cls=isRead?'read':'delivered';
        const icon=isRead
            ?'<svg viewBox="0 0 16 11" fill="currentColor"><path d="M7.3 8.3L3.5 4.5l1.4-1.4L7.3 5.5 11.1 1.7l1.4 1.4L7.3 8.3z"/><path d="M11.1 8.3L7.3 4.5l1.4-1.4 3.8 3.8-1.4 1.4z"/></svg>'
            :'<svg viewBox="0 0 16 11" fill="currentColor"><path d="M7.3 8.3L3.5 4.5l1.4-1.4L7.3 5.5 11.1 1.7l1.4 1.4L7.3 8.3z"/></svg>';
        readHtml=`<span class="read-status ${cls}" title="${isRead?'წაკითხულია':'მიწოდებულია'}">${icon}</span>`;
    }
    row.innerHTML=`<div class="avatar" style="background:${color}">${esc(m.author.charAt(0).toUpperCase())}</div>`+
        `<div class="bubble-wrap">`+(!isMine?`<div class="bubble-author" style="color:${color}">${esc(m.author)}</div>`:'')+
        replyHtml+`<div class="bubble">${esc(m.body)}</div>`+
        `<div class="bubble-time">${time}${readHtml}</div></div>`+
        (!isMine&&m.author!=='system'?`<button class="msg-reply-btn" onclick='event.stopPropagation();setReply(${m.id},${JSON.stringify(m.author)},${JSON.stringify(m.body)})'>↩ პასუხი</button>`:'');
    msgsEl.appendChild(row);
}

function updateTypingBar(typingNicks){
    let el=document.getElementById('typingBubble');
    const others=(typingNicks||[]).filter(n=>n!==NICK);
    if(!others.length){if(el&&el.parentNode)el.remove();return;}
    if(!el){el=document.createElement('div');el.id='typingBubble';el.className='sys-msg typing-bubble';msgsEl.appendChild(el);}
    const names=others.map(n=>esc(n)).join(', ');
    const word=others.length===1?'წერს':'წერენ';
    el.innerHTML=`<span class="typing-dots"><span></span><span></span><span></span></span> ${names} ${word}...`;
    const tb=document.getElementById('typingBubble');
    if(tb)msgsEl.appendChild(tb);
}

function updateReadStatus(){
    document.querySelectorAll('.msg-row.mine[data-id]').forEach(row=>{
        const id=+(row.dataset.id||0);
        const rs=row.querySelector('.read-status');
        if(!rs)return;
        const isRead=currentOtherLastReadId>=id;
        rs.className='read-status '+(isRead?'read':'delivered');
        rs.title=isRead?'წაკითხულია':'მიწოდებულია';
        const icon=isRead
            ?'<svg viewBox="0 0 16 11" fill="currentColor"><path d="M7.3 8.3L3.5 4.5l1.4-1.4L7.3 5.5 11.1 1.7l1.4 1.4L7.3 8.3z"/><path d="M11.1 8.3L7.3 4.5l1.4-1.4 3.8 3.8-1.4 1.4z"/></svg>'
            :'<svg viewBox="0 0 16 11" fill="currentColor"><path d="M7.3 8.3L3.5 4.5l1.4-1.4L7.3 5.5 11.1 1.7l1.4 1.4L7.3 8.3z"/></svg>';
        rs.innerHTML=icon;
    });
}
function setReply(msgId,author,body){
    document.querySelectorAll('.msg-row.replying').forEach(r=>r.classList.remove('replying'));
    replyToId=msgId;
    const row=document.querySelector(`.msg-row[data-id="${msgId}"]`);
    if(row)row.classList.add('replying');
    const bar=document.getElementById('replyBar');
    document.getElementById('replyLabel').textContent=`${esc(author)}: ${esc(body).slice(0,60)}`;
    bar.style.display='flex';
    if(inputEl)inputEl.focus();
}
function cancelReply(){
    document.querySelectorAll('.msg-row.replying').forEach(r=>r.classList.remove('replying'));
    replyToId=null;
    document.getElementById('replyBar').style.display='none';
    if(inputEl)inputEl.focus();
}
async function poll(){
    const gen=++pollGen;
    try{
        const r=await fetch(`api/poll.php?room=${ROOM}&last_id=${lastId}`);
        const data=await r.json();
        if(data.messages&&data.messages.length){
            const was=atBottom;
            data.messages.forEach(m=>{renderMsg(m);lastId=Math.max(lastId,+m.id);});
            if(was)scrollBottom();
        }
        if(data.participants){
            allParticipants=data.participants;
            const typingSet=new Set(data.typing||[]);
            document.getElementById('chips').innerHTML=data.participants.map(p=>{
                const typing=p!==NICK&&typingSet.has(p);
                return `<span class="chip ${p===NICK?'me':''}">${esc(p)}${typing?'<span class="chip-typing"><span></span><span></span><span></span></span>':''}</span>`;
            }).join('');
            if(waitBar)waitBar.style.display=(data.participants.length<MAX_U)?'flex':'none';
        }
        if(data.typing!==undefined)updateTypingBar(data.typing);
        if(typeof data.other_last_read_id==='number'){currentOtherLastReadId=data.other_last_read_id;updateReadStatus();}
        if(data.closed&&!roomClosed){roomClosed=true;handleClosed(data.close_reason,data.gone_nick);}
    }catch(e){}
    if(!roomClosed&&gen===pollGen)timer=setTimeout(poll,2000);
}

function handleClosed(reason,goneNick){
    const wrap=document.querySelector('.input-area-wrap');
    if(wrap)wrap.innerHTML='<div class="closed-bar">🔒 საუბარი დასრულებულია</div>';
    const tb=document.getElementById('typingBubble');if(tb&&tb.parentNode)tb.remove();
    if(goneNick&&goneNick!==NICK){
        document.getElementById('fledTitle').textContent=reason==='left'?goneNick+' გაიქცა!':goneNick+' დაასრულა საუბარი';
        document.getElementById('fledSub').textContent=reason==='left'?'კავშირი შეწყდა.':'საუბარი დახურულია.';
        fledEl.classList.add('show');
    }
}

async function ping(typing=false){
    if(roomClosed)return;
    try{await fetch('api/ping.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({room:ROOM,nickname:NICK,typing,csrf_token:CSRF_TOKEN})});}catch(e){}
}
function onTyping(){
    if(!isTypingState){isTypingState=true;ping(true);}
    clearTimeout(typingTimer);
    typingTimer=setTimeout(()=>{isTypingState=false;ping(false);},3000);
}

async function sendMsg(){
    if(roomClosed||!inputEl)return;
    const text=inputEl.value.trim();if(!text)return;
    inputEl.value='';if(charEl)charEl.textContent='0';autoResize();
    isTypingState=false;clearTimeout(typingTimer);
    pickerOpen=false;const ep=document.getElementById('emojiPicker');if(ep)ep.classList.remove('open');
    const rid=replyToId;cancelReply();
    try{await fetch('api/send.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({room:ROOM,nickname:NICK,body:text,reply_to_id:rid,csrf_token:CSRF_TOKEN})});}catch(e){}
    clearTimeout(timer);pollGen++;poll();
}

if(sendBtn)sendBtn.addEventListener('click',sendMsg);
if(inputEl){
    inputEl.addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();sendMsg();}});
    inputEl.addEventListener('input',()=>{if(charEl)charEl.textContent=inputEl.value.length;autoResize();onTyping();});
    inputEl.focus();
}
function autoResize(){if(!inputEl)return;inputEl.style.height='auto';inputEl.style.height=Math.min(inputEl.scrollHeight,120)+'px';}

let EMOJI_ALL  = [];
let EMOJI_CATS = {};
let currentCat = '';
let pickerOpen = false;

const CAT_NAMES = {
    'smileys':   '😀 სმაილები',
    'gestures':  '👋 ჟესტები',
    'hearts':    '❤️ გულები',
    'nature':    '🌿 ბუნება',
    'food':      '🍎 საჭმელი',
    'travel':    '🚗 ტრანსპორტი',
    'activities':'⚽ სპორტი',
    'objects':   '💡 ობიექტები',
    'symbols':   '🔣 სიმბოლოები',
};

const CAT_RANGES = [
    {name:'😀 სმაილები',   from:0,   to:79},
    {name:'👋 ჟესტები',    from:80,  to:129},
    {name:'❤️ გულები',   from:130, to:159},
    {name:'🌿 ბუნება',  from:160, to:199},
    {name:'🍎 საჭმელი',      from:200, to:239},
    {name:'🚗 ტრანსპორტი',from:240, to:269},
    {name:'⚽ სპორტი',    from:270, to:299},
    {name:'💡 ობიექტები',  from:300, to:349},
    {name:'😎 სხვადასხვა',   from:350, to:9999},
];

async function loadEmojiData(){
    try{
        const r=await fetch('api/emoji.json');
        EMOJI_ALL=await r.json();
        EMOJI_CATS={};
        CAT_RANGES.forEach(cat=>{
            EMOJI_CATS[cat.name]=EMOJI_ALL.slice(cat.from,cat.to+1).map(x=>x.e);
        });
        currentCat=CAT_RANGES[0].name;
        buildCatButtons();
        renderEmojiGrid(EMOJI_CATS[currentCat]);
    }catch(e){
        EMOJI_ALL=[{e:'😀',n:'ღიმილი'},{e:'❤️',n:'გული'},{e:'👍',n:'კარგი'},{e:'😂',n:'სიცილი'},{e:'🔥',n:'ცეცხლი'},{e:'✨',n:'ბრჭყვიალა'}];
        EMOJI_CATS={'ემოჯი':EMOJI_ALL.map(x=>x.e)};
        currentCat='ემოჯი';
        buildCatButtons();
        renderEmojiGrid(EMOJI_CATS[currentCat]);
    }
}

function buildCatButtons(){
    const catsEl=document.getElementById('epCats');
    if(!catsEl)return;
    catsEl.innerHTML='';
    Object.keys(EMOJI_CATS).forEach(cat=>{
        const btn=document.createElement('button');
        btn.className='ep-cat'+(cat===currentCat?' active':'');
        btn.textContent=cat;btn.type='button';
        btn.onclick=()=>{
            currentCat=cat;
            document.querySelectorAll('.ep-cat').forEach(b=>b.classList.remove('active'));
            btn.classList.add('active');
            document.getElementById('epSearch').value='';
            renderEmojiGrid(EMOJI_CATS[cat]);
        };
        catsEl.appendChild(btn);
    });
}

function renderEmojiGrid(emojis){
    const grid=document.getElementById('epGrid');
    if(!grid)return;
    if(!emojis||!emojis.length){grid.innerHTML='<div class="ep-empty">არაფერი მოიძებნა</div>';return;}
    grid.innerHTML=emojis.map(e=>`<button class="ep-emoji" type="button" onclick="insertEmoji('${e}')" title="${e}">${e}</button>`).join('');
}

function filterEmoji(query){
    const q=(query||'').toLowerCase().trim();
    if(!q){
        renderEmojiGrid(EMOJI_CATS[currentCat]||[]);
        return;
    }
    const found=EMOJI_ALL
        .filter(item=>{
            const names=(item.n||'').toLowerCase();
            return q.split(' ').every(word=>word.length===0||names.includes(word));
        })
        .map(item=>item.e);
    renderEmojiGrid(found.length?found:null);
}

function insertEmoji(emoji){
    if(!inputEl)return;
    const start=inputEl.selectionStart,end=inputEl.selectionEnd;
    inputEl.value=inputEl.value.slice(0,start)+emoji+inputEl.value.slice(end);
    inputEl.selectionStart=inputEl.selectionEnd=start+emoji.length;
    inputEl.focus();
    if(charEl)charEl.textContent=inputEl.value.length;
    autoResize();onTyping();
}

function toggleEmoji(){
    pickerOpen=!pickerOpen;
    const ep=document.getElementById('emojiPicker');
    ep.classList.toggle('open',pickerOpen);
    if(pickerOpen)setTimeout(()=>document.getElementById('epSearch').focus(),60);
}

document.addEventListener('click',e=>{
    const ep=document.getElementById('emojiPicker');
    const btn=document.getElementById('emojiBtn');
    if(pickerOpen&&ep&&!ep.contains(e.target)&&e.target!==btn&&!btn.contains(e.target)){
        pickerOpen=false;ep.classList.remove('open');
    }
});

loadEmojiData();

if(OPEN){poll();ping(false);setInterval(()=>ping(false),10000);}
else{poll();}
</script>
<?php endif; ?>
</body>
</html>

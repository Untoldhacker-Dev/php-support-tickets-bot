<?php
/**
 * Telegram Support Ticket Bot (single file, PHP 7.4+, needs cURL)
 * Setup: https://your-domain.com/bot/index.php?token=BOT_TOKEN&admin=ADMIN_ID&setup=1
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');

const DATA_DIR = __DIR__ . '/data';
const GUARD    = "<?php exit; ?>\n"; // stops the data file being downloaded

function finish($text = 'OK', $code = 200) {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($text);
}

// ---------- CONFIG FROM URL ----------

$token   = $_GET['token'] ?? '';
$adminId = $_GET['admin'] ?? '';

if (!is_string($token) || !preg_match('/^\d+:[A-Za-z0-9_-]{30,}$/', $token)) finish('Invalid or missing token', 400);
if (!is_string($adminId) || !preg_match('/^\d{4,20}$/', $adminId)) finish('Invalid or missing admin', 400);
if (!function_exists('curl_init')) finish('PHP cURL extension is required', 500);

$dbFile = DATA_DIR . '/bot_' . hash('sha256', $token) . '.php';
$secret = hash_hmac('sha256', 'webhook|' . $adminId, $token);

// ---------- HELPERS ----------

function tg($method, $params = []) {
    global $token;
    $ch = curl_init("https://api.telegram.org/bot{$token}/{$method}");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $params,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
    ]);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);

    $data = $res === false ? null : json_decode($res, true);
    if (!is_array($data)) $data = ['ok' => false, 'description' => $err ?: 'Invalid Telegram response'];
    if (empty($data['ok'])) error_log("Telegram {$method}: " . ($data['description'] ?? 'unknown'));
    return $data;
}

function send($chatId, $text, $threadId = null) {
    $p = ['chat_id' => $chatId, 'text' => $text];
    if ($threadId) $p['message_thread_id'] = $threadId;
    return tg('sendMessage', $p);
}

function saveDB($file, $db) {
    $tmp  = $file . '.' . uniqid('', true) . '.tmp.php';
    $json = json_encode($db, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (file_put_contents($tmp, GUARD . $json) === false || !rename($tmp, $file)) {
        error_log('Cannot save database');
        @unlink($tmp);
        return false;
    }
    return true;
}

function loadDB($file) {
    $db = json_decode(substr((string)file_get_contents($file), strlen(GUARD)), true);
    // Never overwrite a damaged database with an empty one
    if (!is_array($db)) { error_log('Database is corrupted'); finish('Database error', 500); }
    return $db;
}

function prepareStorage() {
    if (!is_dir(DATA_DIR) && !mkdir(DATA_DIR, 0750, true)) finish('Cannot create data folder', 500);
    if (!is_file(DATA_DIR . '/.htaccess')) {
        file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\n");
    }
    if (!is_writable(DATA_DIR)) finish('Data folder is not writable', 500);
}

// ---------- ONE-CLICK SETUP ----------

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (!isset($_GET['setup'])) finish('Bot is online');

    prepareStorage();
    $url = 'https://' . $_SERVER['HTTP_HOST'] . $_SERVER['SCRIPT_NAME'] . '?'
         . http_build_query(['token' => $token, 'admin' => $adminId]);

    $res = tg('setWebhook', [
        'url'             => $url,
        'secret_token'    => $secret,
        'allowed_updates' => json_encode(['message']),
    ]);
    if (empty($res['ok'])) finish('Setup failed: ' . ($res['description'] ?? 'unknown'), 500);

    if (!is_file($dbFile) && !saveDB($dbFile, ['group_id' => null, 'last_id' => 1000, 'tickets' => [], 'seen' => []])) {
        finish('Cannot write database', 500);
    }
    finish("Setup complete.\n1. Send /start to your bot.\n2. Send /setGroup in your support group.");
}

// ---------- VERIFY WEBHOOK ----------

$header = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
if (!hash_equals($secret, $header)) finish('Forbidden', 403);
if (!is_file($dbFile)) finish('Run setup first', 403);

$update = json_decode(file_get_contents('php://input'), true);
if (!isset($update['message']['chat']['id'])) finish();

// One update at a time, so tickets are never duplicated or lost
$lock = fopen($dbFile . '.lock.php', 'c');
if (!$lock || !flock($lock, LOCK_EX)) finish('Busy', 503);

$db = loadDB($dbFile);

// Skip updates Telegram has re-sent
$updateId = $update['update_id'] ?? 0;
if (in_array($updateId, $db['seen'], true)) finish();
$db['seen'] = array_slice(array_merge($db['seen'], [$updateId]), -100);
saveDB($dbFile, $db);

$msg      = $update['message'];
$chatId   = (string)$msg['chat']['id'];
$chatType = $msg['chat']['type'] ?? '';
$userId   = (string)($msg['from']['id'] ?? '');
$msgId    = $msg['message_id'];
$text     = trim($msg['text'] ?? '');
$parts    = preg_split('/\s+/', $text);
$cmd      = strtolower(explode('@', $parts[0])[0]);
$arg      = $parts[1] ?? '';
$isAdmin  = $userId === $adminId;
$groupId  = $db['group_id'];

// Service messages (topic closed, member joined...) must not be relayed
$types = ['text', 'photo', 'video', 'document', 'audio', 'voice', 'video_note',
          'sticker', 'animation', 'contact', 'location', 'venue', 'poll'];
$hasContent = (bool)array_intersect($types, array_keys($msg));

function findTicket($db, $field, $value, $groupId = null) {
    foreach ($db['tickets'] as $uid => $t) {
        if ((string)$t[$field] !== (string)$value) continue;
        if ($groupId !== null && (string)$t['group_id'] !== (string)$groupId) continue;
        return (string)$uid;
    }
    return null;
}

function closeTicket($uid) {
    global $db, $dbFile;
    $t = $db['tickets'][$uid];
    $res = tg('closeForumTopic', ['chat_id' => $t['group_id'], 'message_thread_id' => $t['topic_id']]);
    $desc = $res['description'] ?? '';
    // An already closed or deleted topic should not block closing
    if (empty($res['ok']) && !preg_match('/TOPIC_NOT_MODIFIED|TOPIC_ID_INVALID|TOPIC_DELETED|thread not found/i', $desc)) {
        return $desc ?: 'Unknown error';
    }
    $db['tickets'][$uid]['status'] = 'closed';
    $db['tickets'][$uid]['closed_at'] = date('c');
    return saveDB($dbFile, $db) ? true : 'Could not save';
}

// ---------- /setGroup ----------

if ($cmd === '/setgroup') {
    if ($chatType === 'private') {
        if ($isAdmin) send($chatId, 'Send /setGroup inside your support group.');
        finish();
    }
    $thread = !empty($msg['is_topic_message']) ? $msg['message_thread_id'] : null;

    if (($msg['sender_chat']['id'] ?? null) == $chatId) {
        send($chatId, 'Turn off "Remain anonymous" in your admin rights, then try again.', $thread);
        finish();
    }
    if (!$isAdmin) finish();

    if ($chatType !== 'supergroup' || empty($msg['chat']['is_forum'])) {
        send($chatId, 'Enable Topics in this group first, then send /setGroup again.');
        finish();
    }
    $me = tg('getChatMember', ['chat_id' => $chatId, 'user_id' => explode(':', $token)[0]]);
    if (($me['result']['status'] ?? '') !== 'administrator' || empty($me['result']['can_manage_topics'])) {
        send($chatId, 'Make me an admin with the "Manage Topics" permission, then send /setGroup again.', $thread);
        finish();
    }

    // Topics in the old group cannot be used from the new one
    if ($groupId !== $chatId) {
        foreach ($db['tickets'] as &$t) $t['status'] = 'closed';
        unset($t);
    }
    $db['group_id'] = $chatId;
    send($chatId, saveDB($dbFile, $db) ? 'This group is now the support group.' : 'Could not save.', $thread);
    finish();
}

// ---------- SUPPORT GROUP ----------

if ($chatType !== 'private') {
    if ($chatId !== $groupId || !$isAdmin) finish();

    if ($cmd === '/tickets' || $cmd === '/del') {
        // handled by the admin commands below
    } else {
        if (empty($msg['is_topic_message'])) finish();
        $threadId = $msg['message_thread_id'];
        $target = findTicket($db, 'topic_id', $threadId, $chatId);

        if (!$hasContent) finish();
        if ($target === null) { send($chatId, 'No ticket is linked to this topic.', $threadId); finish(); }
        $t = $db['tickets'][$target];
        if ($t['status'] !== 'open') { send($chatId, 'This ticket is closed.', $threadId); finish(); }

        if ($cmd === '/close') {
            // Post first: closed topics are read-only for some members
            $result = closeTicket($target);
            if ($result === true) {
                send($target, "Ticket #{$t['id']} has been closed.");
                send($chatId, "Ticket #{$t['id']} closed.", $threadId);
            } else {
                send($chatId, "Failed to close: {$result}", $threadId);
            }
            finish();
        }
        if ($cmd !== '' && $cmd[0] === '/') finish(); // never leak commands to users

        $res = tg('copyMessage', ['chat_id' => $target, 'from_chat_id' => $chatId, 'message_id' => $msgId]);
        send($chatId, empty($res['ok'])
            ? 'Delivery failed: ' . ($res['description'] ?? 'Unknown error')
            : 'Reply delivered.', $threadId);
        finish();
    }
}

// ---------- ADMIN COMMANDS ----------

if ($isAdmin) {
    $thread = !empty($msg['is_topic_message']) ? $msg['message_thread_id'] : null;

    if ($cmd === '/tickets') {
        $lines = [];
        foreach ($db['tickets'] as $uid => $t) {
            if ($t['status'] === 'open') $lines[] = "#{$t['id']} - {$t['name']} ({$uid})";
        }
        if (!$lines) send($chatId, 'No open tickets.', $thread);
        // Stay under Telegram's message length limit
        foreach (array_chunk($lines, 30) as $chunk) {
            send($chatId, "OPEN TICKETS:\n\n" . implode("\n", $chunk), $thread);
        }
        finish();
    }

    if ($cmd === '/del') {
        $target = ctype_digit($arg) ? findTicket($db, 'id', $arg) : null;
        if ($target === null) { send($chatId, 'Usage: /del ID (ticket not found)', $thread); finish(); }
        $t = $db['tickets'][$target];

        $res = tg('deleteForumTopic', ['chat_id' => $t['group_id'], 'message_thread_id' => $t['topic_id']]);
        $gone = preg_match('/TOPIC_ID_INVALID|TOPIC_DELETED|thread not found/i', $res['description'] ?? '');
        if (empty($res['ok']) && !$gone && $t['group_id'] === $groupId) {
            send($chatId, 'Failed to delete topic: ' . ($res['description'] ?? 'Unknown error'), $thread);
            finish();
        }
        unset($db['tickets'][$target]);
        saveDB($dbFile, $db);
        send($target, "Your support ticket #{$arg} has been deleted by the administrator.");
        // The current topic may be the one just deleted
        send($chatId, "Deleted ticket #{$arg}.", $thread == $t['topic_id'] ? null : $thread);
        finish();
    }

    send($chatId,
        "SUPPORT ADMIN PANEL\n\n" .
        "/setGroup - Send in a group to use it for support\n" .
        "/tickets - List open tickets\n" .
        "/del ID - Delete a ticket and its topic\n" .
        "/close - Send inside a ticket topic\n\n" .
        "Reply to users inside their topics.");
    finish();
}

// ---------- USER (private chat) ----------

$name = $msg['from']['first_name'] ?? 'User';
$ticket = $db['tickets'][$chatId] ?? null;
$isOpen = ($ticket['status'] ?? '') === 'open';

if ($cmd === '/start' || $cmd === '/help') {
    send($chatId, "Hi {$name}!\n\nSend a message or file to contact our support team.\nUse /close to close your ticket.");
    finish();
}

if ($cmd === '/close') {
    if (!$isOpen) { send($chatId, "You don't have an open ticket."); finish(); }
    send($ticket['group_id'], "User {$name} is closing ticket #{$ticket['id']}.", $ticket['topic_id']);
    $result = closeTicket($chatId);
    send($chatId, $result === true ? "Ticket #{$ticket['id']} closed." : 'Could not close the ticket. Try again later.');
    finish();
}

if (!$hasContent || ($cmd !== '' && $cmd[0] === '/')) finish();
if (!$groupId) { send($chatId, 'Support is not set up yet. Please try again later.'); finish(); }

// If the topic was deleted by hand, open a new ticket
if ($isOpen) {
    $check = tg('reopenForumTopic', ['chat_id' => $groupId, 'message_thread_id' => $ticket['topic_id']]);
    if (preg_match('/TOPIC_ID_INVALID|TOPIC_DELETED|thread not found/i', $check['description'] ?? '')) $isOpen = false;
}

$isNew = !$isOpen;

if ($isNew) {
    $tid = ++$db['last_id'];
    $title = "Ticket #{$tid} - {$name}";
    preg_match('/^.{0,128}/us', $title, $m);
    $topic = tg('createForumTopic', ['chat_id' => $groupId, 'name' => $m[0] ?? "Ticket #{$tid}"]);
    if (empty($topic['ok'])) {
        send($chatId, 'Unable to open a ticket right now. Please try again later.');
        send($adminId, 'Topic creation failed: ' . ($topic['description'] ?? 'Unknown error'));
        finish();
    }
    $ticket = [
        'id' => $tid, 'name' => $name, 'status' => 'open',
        'group_id' => $groupId, 'topic_id' => $topic['result']['message_thread_id'],
        'created_at' => date('c'),
    ];
    $db['tickets'][$chatId] = $ticket;
    if (!saveDB($dbFile, $db)) {
        tg('deleteForumTopic', ['chat_id' => $groupId, 'message_thread_id' => $ticket['topic_id']]);
        send($chatId, 'Unable to save your ticket. Please try again later.');
        finish();
    }
    send($groupId, "NEW TICKET #{$tid}\nName: {$name}\nUser ID: {$chatId}\n\nReply here to answer. Use /close to close.", $ticket['topic_id']);
}

$res = tg('copyMessage', [
    'chat_id' => $groupId, 'from_chat_id' => $chatId,
    'message_id' => $msgId, 'message_thread_id' => $ticket['topic_id'],
]);

if (empty($res['ok'])) {
    send($chatId, 'Message delivery failed. Please try again.');
} elseif ($isNew) {
    send($chatId, "Your support ticket #{$ticket['id']} has been opened!\nOur team will reply here.");
}
finish();

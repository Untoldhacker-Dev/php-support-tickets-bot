
<?php

// =====================================================
// CONFIGURATION
// =====================================================

$botToken = $_GET["token"] ?? "";

$adminId = "6807574494";
$groupId = "-1005696961781";

$dbFile = __DIR__ . "/tickets.json";

if (!preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/', $botToken)) {
    http_response_code(400);
    exit("Invalid or missing token");
}

$apiUrl = "https://api.telegram.org/bot" . $botToken;


// =====================================================
// TELEGRAM API
// =====================================================

function tg($apiUrl, $method, $params = []) {

    $ch = curl_init($apiUrl . "/" . $method);

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $params,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20
    ]);

    $res = curl_exec($ch);
    $err = curl_error($ch);

    curl_close($ch);

    if ($res === false) {
        return [
            "ok" => false,
            "description" => $err
        ];
    }

    return json_decode($res, true) ?: [
        "ok" => false,
        "description" => "Invalid Telegram API response"
    ];
}


// =====================================================
// DATABASE
// =====================================================

function loadDB($dbFile) {

    $db = file_exists($dbFile)
        ? json_decode(file_get_contents($dbFile), true)
        : [];

    if (!is_array($db)) $db = [];

    $db["last_id"] = $db["last_id"] ?? 1000;
    $db["map"] = $db["map"] ?? [];
    $db["tickets"] = $db["tickets"] ?? [];

    return $db;
}

function saveDB($dbFile, $db) {

    return file_put_contents(
        $dbFile,
        json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        LOCK_EX
    ) !== false;
}

function findTicketByTopic($db, $threadId) {

    foreach ($db["tickets"] as $userId => $ticket) {

        if (
            (string)($ticket["topic_id"] ?? "") ===
            (string)$threadId
        ) {
            return (string)$userId;
        }
    }

    return null;
}

function findTicketById($db, $ticketId) {

    foreach ($db["tickets"] as $userId => $ticket) {

        if ((string)($ticket["id"] ?? "") === (string)$ticketId) {
            return (string)$userId;
        }
    }

    return null;
}


// =====================================================
// TOPIC OPERATIONS
// =====================================================

function createTicketTopic($apiUrl, $groupId, $name) {

    return tg($apiUrl, "createForumTopic", [
        "chat_id" => $groupId,
        "name" => mb_substr($name, 0, 128),
        "icon_color" => 7322096
    ]);
}

function closeTicketTopic($apiUrl, $groupId, $threadId) {

    return tg($apiUrl, "closeForumTopic", [
        "chat_id" => $groupId,
        "message_thread_id" => $threadId
    ]);
}

function deleteTicketTopic($apiUrl, $groupId, $threadId) {

    return tg($apiUrl, "deleteForumTopic", [
        "chat_id" => $groupId,
        "message_thread_id" => $threadId
    ]);
}

function closeTicket($apiUrl, $groupId, $dbFile, &$db, $userId, $notify = true) {

    if (!isset($db["tickets"][$userId])) return false;

    $ticket = $db["tickets"][$userId];

    if (($ticket["status"] ?? "") !== "open") return false;

    $topicResult = closeTicketTopic(
        $apiUrl,
        $groupId,
        $ticket["topic_id"]
    );

    if (empty($topicResult["ok"])) {
        return $topicResult;
    }

    $db["tickets"][$userId]["status"] = "closed";
    $db["tickets"][$userId]["closed_at"] = date("c");

    saveDB($dbFile, $db);

    if ($notify) {

        tg($apiUrl, "sendMessage", [
            "chat_id" => $userId,
            "text" => "Ticket #{$ticket['id']} has been closed."
        ]);
    }

    return true;
}


// =====================================================
// READ TELEGRAM UPDATE
// =====================================================

$update = json_decode(
    file_get_contents("php://input"),
    true
);

if (!isset($update["message"])) {
    http_response_code(200);
    exit("OK");
}

$msg = $update["message"];

$chatId = (string)$msg["chat"]["id"];
$userId = (string)($msg["from"]["id"] ?? "");

$msgId = $msg["message_id"];

$text = trim($msg["text"] ?? $msg["caption"] ?? "");

$cmd = strtolower(
    explode("@", explode(" ", $text)[0])[0]
);

$chatType = $msg["chat"]["type"] ?? "";

$isAdmin = ($userId === $adminId);

$isGroup = ($chatId === $groupId);


// Ignore unrelated groups
if ($chatType !== "private" && !$isGroup) {
    http_response_code(200);
    exit("OK");
}

// Ignore messages from non-admin group members
if ($isGroup && !$isAdmin) {
    http_response_code(200);
    exit("OK");
}

$db = loadDB($dbFile);


// =====================================================
// ADMIN COMMANDS
// =====================================================

if ($isAdmin) {

    // ---------------------------------------------
    // START / HELP
    // ---------------------------------------------

    if ($cmd === "/start" || $cmd === "/help") {

        tg($apiUrl, "sendMessage", [
            "chat_id" => $chatId,
            "text" =>
                "SUPPORT ADMIN PANEL\n\n" .
                "/tickets - List open tickets\n" .
                "/del ID - Delete a ticket and topic\n" .
                "/close - Close ticket inside its topic\n\n" .
                "Reply to users directly inside their topics."
        ]);

        exit("OK");
    }


    // ---------------------------------------------
    // LIST TICKETS
    // ---------------------------------------------

    if ($cmd === "/tickets") {

        $list = [];

        foreach ($db["tickets"] as $u => $t) {

            $status = strtoupper($t["status"] ?? "unknown");

            $list[] =
                "#" . $t["id"] .
                " - " . $t["name"] .
                " (" . $u . ") - " . $status;
        }

        $reply = $list
            ? "SUPPORT TICKETS:\n\n" . implode("\n", $list)
            : "No tickets found.";

        tg($apiUrl, "sendMessage", [
            "chat_id" => $chatId,
            "text" => $reply
        ]);

        exit("OK");
    }


    // ---------------------------------------------
    // DELETE TICKET: /del ID
    // ---------------------------------------------

    if (preg_match('/^\/del(?:@\w+)?\s+(\d+)$/i', $text, $match)) {

        $ticketId = $match[1];

        $target = findTicketById($db, $ticketId);

        if ($target === null) {

            tg($apiUrl, "sendMessage", [
                "chat_id" => $chatId,
                "text" => "Ticket #{$ticketId} not found."
            ]);

            exit("OK");
        }

        $ticket = $db["tickets"][$target];

        $threadId = $ticket["topic_id"] ?? null;

        if ($threadId) {

            // Close first, then delete.
            // An already-closed topic can still be deleted.

            closeTicketTopic($apiUrl, $groupId, $threadId);

            $delResult = deleteTicketTopic(
                $apiUrl,
                $groupId,
                $threadId
            );

            if (empty($delResult["ok"])) {

                tg($apiUrl, "sendMessage", [
                    "chat_id" => $chatId,
                    "text" =>
                        "Failed to delete topic for ticket #{$ticketId}.\n" .
                        ($delResult["description"] ?? "Unknown error")
                ]);

                exit("OK");
            }
        }

        unset($db["tickets"][$target]);

        saveDB($dbFile, $db);

        tg($apiUrl, "sendMessage", [
            "chat_id" => $target,
            "text" => "Your support ticket #{$ticketId} has been deleted by the administrator."
        ]);

        tg($apiUrl, "sendMessage", [
            "chat_id" => $chatId,
            "text" => "Successfully deleted ticket #{$ticketId} and its topic."
        ]);

        exit("OK");
    }


    // ---------------------------------------------
    // ADMIN REPLY INSIDE A TOPIC
    // ---------------------------------------------

    if ($isGroup && isset($msg["message_thread_id"])) {

        $threadId = (string)$msg["message_thread_id"];

        $target = findTicketByTopic($db, $threadId);

        if ($target === null) {

            tg($apiUrl, "sendMessage", [
                "chat_id" => $groupId,
                "message_thread_id" => $threadId,
                "text" => "Error: No ticket is associated with this topic."
            ]);

            exit("OK");
        }

        $ticket = $db["tickets"][$target];

        if (($ticket["status"] ?? "") !== "open") {

            tg($apiUrl, "sendMessage", [
                "chat_id" => $groupId,
                "message_thread_id" => $threadId,
                "text" => "This ticket is already closed."
            ]);

            exit("OK");
        }

        // Close ticket from inside topic

        if ($cmd === "/close") {

            $result = closeTicket(
                $apiUrl,
                $groupId,
                $dbFile,
                $db,
                $target
            );

            tg($apiUrl, "sendMessage", [
                "chat_id" => $groupId,
                "message_thread_id" => $threadId,
                "text" => $result === true
                    ? "Ticket #{$ticket['id']} closed successfully."
                    : "Failed to close ticket: " . ($result["description"] ?? "Unknown error")
            ]);

            exit("OK");
        }

        // Copy admin's message to the ticket owner

        $result = tg($apiUrl, "copyMessage", [
            "chat_id" => $target,
            "from_chat_id" => $groupId,
            "message_id" => $msgId
        ]);

        if (empty($result["ok"])) {

            tg($apiUrl, "sendMessage", [
                "chat_id" => $groupId,
                "message_thread_id" => $threadId,
                "text" => "Delivery failed: " . ($result["description"] ?? "Unknown error")
            ]);

            exit("OK");
        }

        tg($apiUrl, "sendMessage", [
            "chat_id" => $groupId,
            "message_thread_id" => $threadId,
            "text" => "Reply delivered to ticket owner."
        ]);

        exit("OK");
    }


    // ---------------------------------------------
    // ADMIN PRIVATE CHAT
    // ---------------------------------------------

    if ($chatType === "private") {

        tg($apiUrl, "sendMessage", [
            "chat_id" => $adminId,
            "text" => "Use the support group topics to reply to tickets.\n\nSend /tickets to view tickets."
        ]);

        exit("OK");
    }

    // Ignore unrelated group messages
    exit("OK");
}


// =====================================================
// USER TICKET SYSTEM
// =====================================================

if ($chatType !== "private") {
    http_response_code(200);
    exit("OK");
}

$name = $msg["from"]["first_name"] ?? "User";


// ---------------------------------------------
// USER START
// ---------------------------------------------

if ($cmd === "/start") {

    tg($apiUrl, "sendMessage", [
        "chat_id" => $chatId,
        "text" =>
            "Hi {$name}!\n\n" .
            "Send any message or file to contact our support team.\n\n" .
            "Use /close to close your ticket."
    ]);

    exit("OK");
}


// ---------------------------------------------
// USER CLOSE
// ---------------------------------------------

if ($cmd === "/close") {

    if (($db["tickets"][$chatId]["status"] ?? "") === "open") {

        $tid = $db["tickets"][$chatId]["id"];

        $result = closeTicket(
            $apiUrl,
            $groupId,
            $dbFile,
            $db,
            $chatId,
            false
        );

        if ($result === true) {

            tg($apiUrl, "sendMessage", [
                "chat_id" => $chatId,
                "text" => "Ticket #{$tid} closed successfully."
            ]);

            tg($apiUrl, "sendMessage", [
                "chat_id" => $groupId,
                "message_thread_id" => $db["tickets"][$chatId]["topic_id"],
                "text" => "User {$name} closed ticket #{$tid}."
            ]);

        } else {

            tg($apiUrl, "sendMessage", [
                "chat_id" => $chatId,
                "text" => "Could not close ticket: " .
                    ($result["description"] ?? "Unknown error")
            ]);
        }

    } else {

        tg($apiUrl, "sendMessage", [
            "chat_id" => $chatId,
            "text" => "You don't have an open ticket."
        ]);
    }

    exit("OK");
}


// ---------------------------------------------
// CREATE OR CONTINUE TICKET
// ---------------------------------------------

$isNew = (
    ($db["tickets"][$chatId]["status"] ?? "") !== "open"
);

if ($isNew) {

    // Generate ticket ID

    $tid = ++$db["last_id"];

    // Create Telegram topic

    $topicName = "Ticket #{$tid} - {$name}";

    $topic = createTicketTopic(
        $apiUrl,
        $groupId,
        $topicName
    );

    if (empty($topic["ok"])) {

        tg($apiUrl, "sendMessage", [
            "chat_id" => $chatId,
            "text" => "Unable to open your ticket right now.\n\nError: " .
                ($topic["description"] ?? "Unknown error")
        ]);

        exit("OK");
    }

    $threadId = $topic["result"]["message_thread_id"];

    // Save ticket

    $db["tickets"][$chatId] = [
        "id" => $tid,
        "name" => $name,
        "status" => "open",
        "topic_id" => $threadId,
        "last_msg" => $msgId,
        "created_at" => date("c")
    ];

    if (!saveDB($dbFile, $db)) {

        closeTicketTopic($apiUrl, $groupId, $threadId);

        tg($apiUrl, "sendMessage", [
            "chat_id" => $chatId,
            "text" => "Unable to save your ticket. Please try again later."
        ]);

        exit("OK");
    }

    // Notify support group

    tg($apiUrl, "sendMessage", [
        "chat_id" => $groupId,
        "message_thread_id" => $threadId,
        "text" =>
            "NEW SUPPORT TICKET\n\n" .
            "Ticket: #{$tid}\n" .
            "Name: {$name}\n" .
            "User ID: {$chatId}\n\n" .
            "Reply directly in this topic to respond to the user.\n" .
            "Use /close to close this ticket."
    ]);

} else {

    // Existing open ticket

    $tid = $db["tickets"][$chatId]["id"];

    $threadId = $db["tickets"][$chatId]["topic_id"];

    $db["tickets"][$chatId]["last_msg"] = $msgId;

    $db["tickets"][$chatId]["name"] = $name;

    saveDB($dbFile, $db);
}


// ---------------------------------------------
// COPY USER MESSAGE INTO TOPIC
// ---------------------------------------------

$copyResult = tg($apiUrl, "copyMessage", [
    "chat_id" => $groupId,
    "from_chat_id" => $chatId,
    "message_id" => $msgId,
    "message_thread_id" => $threadId
]);

if (empty($copyResult["ok"])) {

    tg($apiUrl, "sendMessage", [
        "chat_id" => $chatId,
        "text" =>
            "Message delivery failed.\n" .
            ($copyResult["description"] ?? "Unknown error")
    ]);

    exit("OK");
}


// ---------------------------------------------
// USER CONFIRMATION
// ---------------------------------------------

if ($isNew) {

    tg($apiUrl, "sendMessage", [
        "chat_id" => $chatId,
        "text" =>
            "Your support ticket #{$tid} has been opened!\n\n" .
            "Our team will respond shortly.\n" .
            "Send additional messages here to continue the conversation."
    ]);
}

http_response_code(200);
echo "OK";

?>

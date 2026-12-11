<?php
require_once __DIR__ . '/classes/BookingPricing.php';

function chatReadSchemaReady(PDO $pdo, bool $refresh = false): bool {
    static $cache = [];
    try {
        $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    } catch (Throwable) {
        return false;
    }
    if ($dbName === '') {
        return false;
    }
    if (!$refresh && isset($cache[$dbName])) {
        return $cache[$dbName];
    }
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'messages' AND COLUMN_NAME = 'read_at'
        ");
        $stmt->execute([$dbName]);
        $cache[$dbName] = ((int)$stmt->fetchColumn() === 1);
    } catch (Throwable) {
        $cache[$dbName] = false;
    }
    return $cache[$dbName];
}

function resetUnreadChatMessageCache(?int $userId = null): void {
    if (!isset($GLOBALS['_fixitpro_unread_chat_cache']) || !is_array($GLOBALS['_fixitpro_unread_chat_cache'])) {
        $GLOBALS['_fixitpro_unread_chat_cache'] = [];
        return;
    }
    if ($userId === null) {
        $GLOBALS['_fixitpro_unread_chat_cache'] = [];
        return;
    }
    $suffix = ':' . $userId;
    foreach (array_keys($GLOBALS['_fixitpro_unread_chat_cache']) as $cacheKey) {
        if (str_ends_with((string)$cacheKey, $suffix)) {
            unset($GLOBALS['_fixitpro_unread_chat_cache'][$cacheKey]);
        }
    }
}

function getUnreadChatMessageCount(PDO $pdo, int $userId, bool $fresh = false): int {
    if ($userId <= 0 || !chatReadSchemaReady($pdo)) {
        return 0;
    }
    $cacheKey = spl_object_id($pdo) . ':' . $userId;
    if (!$fresh && isset($GLOBALS['_fixitpro_unread_chat_cache']) && array_key_exists($cacheKey, $GLOBALS['_fixitpro_unread_chat_cache'])) {
        return (int)$GLOBALS['_fixitpro_unread_chat_cache'][$cacheKey];
    }
    $stmt = $pdo->prepare('
        SELECT COUNT(*)
        FROM messages m
        JOIN bookings b ON b.id = m.booking_id
        WHERE m.receiver_id = ?
          AND m.read_at IS NULL
          AND (b.customer_id = ? OR b.worker_id = ?)
    ');
    $stmt->execute([$userId, $userId, $userId]);
    $count = (int)$stmt->fetchColumn();
    $GLOBALS['_fixitpro_unread_chat_cache'][$cacheKey] = $count;
    return $count;
}

function getChatConversations(PDO $pdo, int $userId, string $role): array {
    if ($userId <= 0 || !in_array($role, [ROLE_CUSTOMER, ROLE_WORKER], true)) {
        return [];
    }
    $ownerCol = $role === ROLE_CUSTOMER ? 'b.customer_id' : 'b.worker_id';
    $otherCol = $role === ROLE_CUSTOMER ? 'b.worker_id' : 'b.customer_id';
    $scopeSql = BookingPricing::serviceScopeSql('b', 'c');
    $hasReadCol = chatReadSchemaReady($pdo);
    $unreadSql = $hasReadCol
        ? '(SELECT COUNT(*) FROM messages um WHERE um.booking_id = b.id AND um.receiver_id = ? AND um.read_at IS NULL)'
        : '0';

    $sql = "
        SELECT b.id AS booking_id,
               b.status AS booking_status,
               b.booking_model,
               b.scheduled_at,
               {$scopeSql} AS service_name,
               u.id AS other_user_id,
               u.name AS other_user_name,
               lm.id AS last_message_id,
               lm.message AS last_message,
               lm.sender_id AS last_sender_id,
               lm.created_at AS last_message_at,
               COALESCE(lm.created_at, b.updated_at, b.created_at) AS sort_at,
               {$unreadSql} AS unread_count
        FROM bookings b
        JOIN users u ON u.id = {$otherCol}
        LEFT JOIN categories c ON b.category_id = c.id
        LEFT JOIN messages lm ON lm.id = (
            SELECT MAX(m2.id) FROM messages m2 WHERE m2.booking_id = b.id
        )
        WHERE {$ownerCol} = ?
          AND (
              lm.id IS NOT NULL
              OR b.status IN ('quotation_pending','pending','accepted','arrived','in_progress','reschedule_requested','overdue')
          )
        ORDER BY sort_at DESC, b.id DESC
    ";
    $stmt = $pdo->prepare($sql);
    $params = $hasReadCol ? [$userId, $userId] : [$userId];
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function markBookingMessagesRead(PDO $pdo, int $userId, int $bookingId, ?int $upToMessageId = null): int {
    if ($userId <= 0 || $bookingId <= 0) {
        throw new InvalidArgumentException('A valid booking is required.');
    }
    $userStmt = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1');
    $userStmt->execute([$userId]);
    if (!$userStmt->fetchColumn()) {
        throw new DomainException('Please sign in again to update chat status.');
    }
    $bookingStmt = $pdo->prepare('SELECT customer_id, worker_id FROM bookings WHERE id = ?');
    $bookingStmt->execute([$bookingId]);
    $booking = $bookingStmt->fetch(PDO::FETCH_ASSOC);
    if (!$booking || !in_array($userId, [(int)$booking['customer_id'], (int)$booking['worker_id']], true)) {
        throw new DomainException('You cannot access this conversation.');
    }
    if (!chatReadSchemaReady($pdo)) {
        return 0;
    }

    if ($upToMessageId !== null && $upToMessageId > 0) {
        $upd = $pdo->prepare('
            UPDATE messages
            SET read_at = NOW()
            WHERE booking_id = ? AND receiver_id = ? AND read_at IS NULL AND id <= ?
        ');
        $upd->execute([$bookingId, $userId, $upToMessageId]);
    } else {
        $upd = $pdo->prepare('
            UPDATE messages
            SET read_at = NOW()
            WHERE booking_id = ? AND receiver_id = ? AND read_at IS NULL
        ');
        $upd->execute([$bookingId, $userId]);
    }
    $marked = $upd->rowCount();

    $notifUpd = $pdo->prepare("
        UPDATE notifications
        SET is_read = 1
        WHERE user_id = ? AND type = 'message' AND dedupe_key LIKE ? AND is_read = 0
    ");
    $notifUpd->execute([$userId, 'chat:' . $bookingId . ':%']);
    resetUnreadChatMessageCache($userId);

    return $marked;
}

/** A client request ID identifies one send, including an ambiguous HTTP retry. */
function sendBookingMessage(PDO $pdo,int $userId,int $bookingId,mixed $text,mixed $requestId): array {
    if(!is_string($text)||trim($text)===''||strlen($text)>65535)throw new InvalidArgumentException('Enter a message of up to 65,535 bytes.');
    if(!is_string($requestId)||!preg_match('/^[a-f0-9]{32}$/D',$requestId))throw new InvalidArgumentException('Please reload this chat before sending. Your draft has not been sent.');
    $text=trim($text);$pdo->beginTransaction();
    try{
        $q=$pdo->prepare('SELECT customer_id,worker_id FROM bookings WHERE id=? FOR UPDATE');$q->execute([$bookingId]);$booking=$q->fetch();
        if(!$booking||!in_array($userId,[(int)$booking['customer_id'],(int)$booking['worker_id']],true))throw new DomainException('You cannot access this conversation.');
        $q=$pdo->prepare('SELECT id FROM users WHERE id=? AND is_active=1');$q->execute([$userId]);if(!$q->fetchColumn())throw new DomainException('Please sign in again to send messages.');
        $receiver=$userId===(int)$booking['customer_id']?(int)$booking['worker_id']:(int)$booking['customer_id'];
        $prefix='chat:'.$bookingId.':'.$userId.':'.$requestId.':';
        $q=$pdo->prepare('SELECT dedupe_key FROM notifications WHERE user_id=? AND dedupe_key LIKE ?');$q->execute([$receiver,$prefix.'%']);$existing=$q->fetchColumn();
        if($existing!==false){
            $id=(int)substr($existing,strrpos($existing,':')+1);$q=$pdo->prepare('SELECT id,message,created_at FROM messages WHERE id=? AND booking_id=? AND sender_id=?');$q->execute([$id,$bookingId,$userId]);$row=$q->fetch();
            if(!$row)throw new RuntimeException('Message delivery requires review.');
            if(!hash_equals($row['message'],$text))throw new DomainException('This send was already used for a different message. Reload the conversation before sending again.',409);
        }else{
            $pdo->prepare('INSERT INTO messages(booking_id,sender_id,receiver_id,message) VALUES (?,?,?,?)')->execute([$bookingId,$userId,$receiver,$text]);$id=(int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO notifications(user_id,title,message,type,dedupe_key) VALUES (?,'New message',?,'message',?)")->execute([$receiver,'New message in booking #'.$bookingId.'. Open the conversation to reply.',$prefix.$id]);
            $q=$pdo->prepare('SELECT id,message,created_at FROM messages WHERE id=?');$q->execute([$id]);$row=$q->fetch();
        }
        $pdo->commit();resetUnreadChatMessageCache($receiver);$row['id']=(int)$row['id'];$row['is_mine']=true;$row['time']=date('g:i A',strtotime($row['created_at']));return $row;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

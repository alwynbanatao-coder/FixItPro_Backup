<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/messaging.php';
requireLogin();

$pdo = getDB();
$userId = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['user_role'] ?? '');
if (!in_array($role, [ROLE_CUSTOMER, ROLE_WORKER], true)) {
    flash('error', 'Chat is available to customers and workers only.');
    redirectToDashboard();
}

$bookingId = (int)($_GET['booking_id'] ?? 0);
$isModal = !empty($_GET['modal']);

if ($isModal && $bookingId <= 0) {
    flash('error', 'Booking not specified.');
    redirectToDashboard();
}

$booking = null;
$otherUserName = 'User';
$otherUserPhone = '';
$isCustomer = ($role === ROLE_CUSTOMER);
$backUrl = BASE_URL . '/chat.php';
$bookingContextUrl = BASE_URL . ($isCustomer ? '/customer/history.php' : '/worker/dashboard.php');

if ($bookingId > 0) {
    $scopeSql = BookingPricing::serviceScopeSql('b', 'c');
    $stmt = $pdo->prepare("SELECT b.*, {$scopeSql} AS cat_name, c.icon AS cat_icon FROM bookings b LEFT JOIN categories c ON b.category_id = c.id WHERE b.id = ?");
    $stmt->execute([$bookingId]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$booking || ((int)$booking['customer_id'] !== $userId && (int)$booking['worker_id'] !== $userId)) {
        flash('error', 'You do not have permission to view this chat.');
        redirect($isModal ? ($isCustomer ? '/customer/dashboard.php' : '/worker/dashboard.php') : '/chat.php');
    }

    $isCustomer = ($userId === (int)$booking['customer_id']);
    $otherUserId = $isCustomer ? (int)$booking['worker_id'] : (int)$booking['customer_id'];

    $uStmt = $pdo->prepare('SELECT name, phone FROM users WHERE id = ?');
    $uStmt->execute([$otherUserId]);
    $otherUser = $uStmt->fetch(PDO::FETCH_ASSOC);
    $otherUserName = (string)($otherUser['name'] ?? 'User');
    $otherUserPhone = (string)($otherUser['phone'] ?? '');

    if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && BookingPricing::specificQuoteEnabled($pdo)) {
        $bookingContextUrl = BASE_URL . '/quotation_requests.php?id=' . $bookingId;
    } else {
        $bookingContextUrl = $isCustomer
            ? (in_array($booking['status'], ['accepted', 'arrived', 'in_progress'], true) ? BASE_URL . '/customer/tracking.php?id=' . $bookingId : BASE_URL . '/customer/history.php')
            : BASE_URL . '/worker/dashboard.php?booking_id=' . $bookingId . '#activeJobHandoffSection';
    }
    $backUrl = $isModal ? $bookingContextUrl : BASE_URL . '/chat.php';
}

$conversations = $isModal ? [] : getChatConversations($pdo, $userId, $role);
$unreadTotal = $isModal ? 0 : getUnreadChatMessageCount($pdo, $userId);
$pageTitle = $booking ? ('Chat with ' . $otherUserName) : ($isCustomer ? 'Messages' : 'Customer Messages');
$chatPhaseCss = $isCustomer ? '/assets/css/customer_phase2b.css' : '/assets/css/worker_phase3b.css';
$extraHead = !$isModal ? '<link rel="stylesheet" href="' . e(BASE_URL) . $chatPhaseCss . '?v=' . filemtime(__DIR__ . $chatPhaseCss) . '">' : '';
include __DIR__ . '/includes/header.php';
?>

<style>
.chat-embedded .tracking-embedded-content {
  padding: 0 !important;
  margin: 0 !important;
  height: 100vh;
  height: 100dvh;
  display: flex;
  flex-direction: column;
}
.chat-embedded .messenger-wrapper {
  max-width: 100% !important;
  height: 100% !important;
  border: none !important;
  border-radius: 0 !important;
  box-shadow: none !important;
  min-height: 0 !important;
}
.chat-workspace {
  display: grid;
  grid-template-columns: 320px minmax(0, 1fr);
  gap: 1rem;
  height: calc(100vh - 132px);
  height: calc(100dvh - 132px);
  min-height: 500px;
}
.chat-inbox-pane,
.chat-thread-pane {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: var(--radius-lg, 16px);
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
}
.chat-inbox-header {
  padding: 0.9rem 1rem;
  border-bottom: 1px solid var(--border);
  display: flex;
  flex-direction: column;
  gap: 0.6rem;
}
.chat-inbox-title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}
.chat-inbox-title-row h1 {
  margin: 0;
  font-size: 1.15rem;
  font-weight: 700;
}
.chat-thread-list {
  flex: 1;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding: 0.5rem;
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
}
.chat-thread-item {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
  padding: 0.75rem 0.85rem;
  border-radius: 10px;
  border: 1px solid transparent;
  text-decoration: none;
  color: var(--text-primary);
  background: transparent;
  transition: background-color 140ms var(--ease-out, ease), border-color 140ms var(--ease-out, ease);
}
.chat-thread-item[hidden] { display: none !important; }
@media (hover: hover) and (pointer: fine) {
  .chat-thread-item:hover {
    background: var(--bg-secondary);
    border-color: var(--border);
  }
}
.chat-thread-item.active {
  background: var(--color-primary-subtle);
  border-color: var(--border-accent);
}
.chat-thread-item-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}
.chat-thread-name {
  font-weight: 700;
  font-size: 0.9rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.chat-thread-time {
  font-size: 0.72rem;
  color: var(--text-muted);
  font-variant-numeric: tabular-nums;
  flex-shrink: 0;
}
.chat-thread-meta {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  flex-wrap: wrap;
  font-size: 0.75rem;
  color: var(--text-secondary);
}
.chat-thread-bottom {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.5rem;
}
.chat-thread-snippet {
  font-size: 0.8rem;
  color: var(--text-muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
.chat-thread-item.has-unread .chat-thread-snippet {
  color: var(--text-primary);
  font-weight: 600;
}
.chat-thread-unread {
  min-width: 20px;
  height: 20px;
  padding: 0 6px;
  border-radius: 999px;
  background: var(--color-primary, #EA580C);
  color: #FFFFFF;
  font-size: 0.72rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.chat-thread-unread[hidden] { display: none !important; }
.chat-empty-state {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  text-align: center;
  padding: 2rem 1.5rem;
  color: var(--text-muted);
  gap: 0.65rem;
}
.chat-conversation-empty { margin: auto; padding: 1.5rem; text-align: center; color: var(--text-secondary); }
.chat-conversation-empty > span { display: inline-flex; width: 46px; height: 46px; align-items: center; justify-content: center; border-radius: 50%; background: var(--bg-secondary); color: var(--color-primary); }
.chat-conversation-empty h2 { margin: .7rem 0 .25rem; font-size: 1.05rem; color: var(--text-primary); }
.chat-conversation-empty p { margin: 0; font-size: .85rem; }
.chat-conversation-empty[hidden] { display: none !important; }
.messenger-wrapper {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  background: var(--bg-card);
  overflow: hidden;
}
.messenger-header {
  padding: 0.85rem 1.15rem;
  background: var(--bg-card);
  border-bottom: 1px solid var(--border);
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 0.75rem;
}
.messenger-feed {
  flex: 1;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding: 1.15rem 1.25rem;
  display: flex;
  flex-direction: column;
  gap: 0.85rem;
  background: var(--bg-secondary);
}
.quick-reply-bar {
  padding: 0.6rem 1rem;
  background: var(--bg-card);
  border-top: 1px solid var(--border);
  display: flex;
  gap: 0.5rem;
  overflow-x: auto;
  white-space: nowrap;
  scrollbar-width: none;
}
.quick-reply-bar::-webkit-scrollbar { display: none; }
.quick-chip {
  background: var(--bg-secondary);
  border: 1px solid var(--border);
  border-radius: 999px;
  padding: 5px 12px;
  font-size: 0.78rem;
  font-weight: 500;
  color: var(--text-secondary);
  cursor: pointer;
  user-select: none;
  flex-shrink: 0;
}
@media (hover: hover) and (pointer: fine) {
  .quick-chip:hover {
    background: rgba(234, 88, 12, 0.1);
    border-color: var(--color-primary);
    color: var(--color-primary);
  }
}
.messenger-input-bar {
  position: sticky;
  bottom: 0;
  padding: 0.85rem 1.15rem;
  background: var(--bg-card);
  border-top: 1px solid var(--border);
}
#chatStatus[hidden] { display: none !important; }
#messageInput { min-width: 0; width: 0; min-height: 44px; border-radius: var(--radius-md, 10px); }
#chatForm > button[type="submit"] { flex: 0 0 auto; width: auto; min-height: 44px; border-radius: 9999px; }
.chat-bubble-mine {
  background: var(--action-primary, #C2410C);
  color: #FFFFFF;
  border-radius: 16px 16px 4px 16px;
}
.chat-bubble-theirs {
  background: var(--bg-card);
  border: 1px solid var(--border);
  color: var(--text-primary);
  border-radius: 16px 16px 16px 4px;
}
.chat-mobile-back { display: none; }
@media (max-width: 768px) {
  .chat-workspace {
    grid-template-columns: 1fr;
    height: calc(100vh - 150px);
    height: calc(100dvh - 150px);
    min-height: 360px;
  }
  .chat-workspace:not(.has-active-thread) .chat-thread-pane {
    display: none;
  }
  .chat-workspace.has-active-thread .chat-inbox-pane {
    display: none;
  }
  .chat-workspace.has-active-thread .chat-thread-pane {
    animation: fxFadeRise 200ms var(--motion-ease-out, cubic-bezier(0.22, 1, 0.36, 1)) both;
  }
  .chat-mobile-back {
    display: inline-flex;
    flex-shrink: 0;
    white-space: nowrap;
    min-height: 44px;
    padding: 0 0.75rem;
  }
  .messenger-header {
    flex-wrap: wrap;
    gap: 0.5rem;
    padding: 0.7rem 0.85rem;
  }
  .messenger-feed {
    padding: 0.9rem;
  }
  .messenger-input-bar {
    padding: 0.65rem 0.85rem calc(0.65rem + env(safe-area-inset-bottom, 0px));
  }
}
@media (prefers-reduced-motion: reduce) {
  .chat-workspace.has-active-thread .chat-thread-pane {
    animation: none !important;
  }
}
</style>

<?php if ($isModal): ?>
<div class="messenger-wrapper messenger-modal-mode">
  <div class="messenger-header">
    <div style="display:flex;align-items:center;gap:0.75rem;min-width:0;">
      <div style="width:38px;height:38px;border-radius:50%;background:rgba(234,88,12,0.1);border:2px solid var(--color-primary);color:var(--color-primary);font-size:1rem;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
        <?= e(strtoupper(mb_substr($otherUserName, 0, 1))) ?>
      </div>
      <div style="min-width:0;">
        <div style="font-weight:700;font-size:0.95rem;color:var(--text-primary);display:flex;align-items:center;gap:6px;">
          <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= e($otherUserName) ?></span>
          <span class="badge badge-success" style="font-size:0.65rem;padding:1px 6px;"><?= $isCustomer ? 'Worker' : 'Customer' ?></span>
        </div>
        <div style="font-size:0.75rem;color:var(--text-muted);">Booking #<?= $bookingId ?> • <?= e((string)$booking['cat_name']) ?></div>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:0.5rem;flex-shrink:0;">
      <?php if ($otherUserPhone !== ''): ?>
      <a href="tel:<?= e($otherUserPhone) ?>" class="btn btn-ghost btn-sm" style="border:1px solid var(--border);font-variant-numeric:tabular-nums;"><?= e($otherUserPhone) ?></a>
      <?php endif; ?>
      <button type="button" class="btn btn-ghost btn-sm" onclick="window.parent.postMessage({type:'fixitpro:close-chat'}, '*')" style="min-height:36px;font-size:1.35rem;line-height:1;border:1px solid var(--border);" aria-label="Close chat modal" title="Close chat">&times;</button>
    </div>
  </div>
  <div id="chatMessages" class="messenger-feed">
    <div style="text-align:center;color:var(--text-muted);font-size:0.78rem;margin:0.25rem 0 0.75rem;padding:0.5rem 0.75rem;background:var(--bg-card);border:1px solid var(--border);border-radius:10px;">
      <?= svgIcon('shield', 14) ?> Private booking conversation for <strong>Booking #<?= $bookingId ?></strong>. Official quotes, schedules, travel, completion, and cash payments stay in the booking workflow.
    </div>
    <div id="chatConversationEmpty" class="chat-conversation-empty"><span><?= svgIcon('message', 22) ?></span><h2>Start your conversation</h2><p>Share arrival details or ask a question about this booking.</p></div>
  </div>
  <div class="quick-reply-bar" id="quickReplyBar">
    <?php if ($isCustomer): ?>
      <button type="button" class="quick-chip" onclick="sendQuickReply('I am outside at the gate')"><?= svgIcon('pin', 13) ?> I'm outside at the gate</button>
      <button type="button" class="quick-chip" onclick="sendQuickReply('Please call me when you arrive')"><?= svgIcon('phone', 13) ?> Call when you arrive</button>
      <button type="button" class="quick-chip" onclick="sendQuickReply('The house has a landmark nearby')"><?= svgIcon('home', 13) ?> Near landmark</button>
      <button type="button" class="quick-chip" onclick="sendQuickReply('Are you on the way?')"><?= svgIcon('time', 13) ?> Are you on the way?</button>
    <?php else: ?>
      <button type="button" class="quick-chip" onclick="sendQuickReply('I am on my way now')"><?= svgIcon('compass', 13) ?> On my way now</button>
      <button type="button" class="quick-chip" onclick="sendQuickReply('I have arrived outside')"><?= svgIcon('pin', 13) ?> I have arrived outside</button>
      <button type="button" class="quick-chip" onclick="sendQuickReply('Traffic is heavy, delayed ~5 mins')"><?= svgIcon('hourglass', 13) ?> Delayed ~5 mins</button>
      <button type="button" class="quick-chip" onclick="sendQuickReply('Please check your front gate/door')"><?= svgIcon('door', 13) ?> Check front gate</button>
    <?php endif; ?>
  </div>
  <div class="messenger-input-bar">
    <div id="chatStatus" class="alert alert-info alert-persistent" role="status" hidden></div>
    <form id="chatForm" data-no-loader style="display:flex;gap:0.5rem;align-items:center;">
      <label class="sr-only" for="messageInput">Message</label>
      <input type="text" id="messageInput" maxlength="65535" class="form-control" placeholder="Type a message..." required autocomplete="off" enterkeyhint="send" style="flex:1;background:var(--bg-secondary);padding:0.65rem 1rem;">
      <button type="submit" class="btn btn-primary" style="padding:0.65rem 1.15rem;border-radius:9999px;display:inline-flex;align-items:center;gap:6px;font-weight:600;">
        <span>Send</span> <?= svgIcon('send', 15) ?>
      </button>
    </form>
  </div>
</div>
<?php else: ?>
<div class="chat-workspace <?= $booking ? 'has-active-thread' : '' ?> <?= $isCustomer ? '' : 'worker-chat-workspace' ?>">
  <aside class="chat-inbox-pane" aria-label="Conversation inbox">
    <div class="chat-inbox-header">
      <div class="chat-inbox-title-row">
        <h1><?= $isCustomer ? 'Messages' : 'Customer Messages' ?></h1>
        <span class="badge badge-neutral" id="inboxUnreadSummary" style="font-variant-numeric:tabular-nums;"><?= $unreadTotal > 0 ? $unreadTotal . ' unread' : count($conversations) . ' threads' ?></span>
      </div>
      <?php if ($conversations): ?>
      <label class="sr-only" for="chatSearchInput">Search conversations</label>
      <input type="search" id="chatSearchInput" class="form-control" placeholder="Search person, service, or #id..." autocomplete="off">
      <?php endif; ?>
    </div>
    <?php if (!$conversations): ?>
      <div class="chat-empty-state">
        <?= svgIcon('message', 32) ?>
        <p style="margin:0;font-weight:600;color:var(--text-primary);">No conversations yet</p>
        <p style="margin:0;font-size:0.85rem;">When you have an active booking or quotation request, your private booking threads appear here.</p>
        <a href="<?= BASE_URL . ($isCustomer ? '/customer/' . (BookingPricing::specificQuoteEnabled($pdo) ? 'discover.php' : 'book.php') : '/worker/dashboard.php') ?>" class="btn btn-primary btn-sm">
          <?= $isCustomer ? 'Book a Service' : 'Go to Dashboard' ?>
        </a>
      </div>
    <?php else: ?>
      <nav class="chat-thread-list" id="chatThreadList" aria-label="Booking conversations">
        <?php foreach ($conversations as $conv):
          $cid = (int)$conv['booking_id'];
          $cUnread = (int)$conv['unread_count'];
          $isSelected = ($bookingId === $cid);
          $snippet = $conv['last_message'] !== null
            ? (((int)$conv['last_sender_id'] === $userId ? 'You: ' : '') . (string)$conv['last_message'])
            : 'No messages yet — start the conversation';
          $timeLabel = !empty($conv['last_message_at'])
            ? date('M j, g:i A', strtotime((string)$conv['last_message_at']))
            : date('M j', strtotime((string)$conv['scheduled_at']));
          $searchText = strtolower('#' . $cid . ' ' . $conv['other_user_name'] . ' ' . $conv['service_name'] . ' ' . $conv['booking_status']);
        ?>
          <a href="<?= BASE_URL ?>/chat.php?booking_id=<?= $cid ?>"
             class="chat-thread-item <?= $isSelected ? 'active' : '' ?> <?= $cUnread > 0 ? 'has-unread' : '' ?>"
             data-booking-id="<?= $cid ?>"
             data-search-text="<?= e($searchText) ?>"
             <?= $isSelected ? 'aria-current="page"' : '' ?>>
            <div class="chat-thread-item-top">
              <span class="chat-thread-name"><?= e($conv['other_user_name']) ?></span>
              <span class="chat-thread-time"><?= e($timeLabel) ?></span>
            </div>
            <div class="chat-thread-meta">
              <span>#<?= $cid ?> · <?= e((string)$conv['service_name']) ?></span>
              <span data-status="<?= e($conv['booking_status']) ?>" style="font-size:0.68rem;padding:1px 6px;"><?= e(ucwords(str_replace('_', ' ', (string)$conv['booking_status']))) ?></span>
            </div>
            <div class="chat-thread-bottom">
              <span class="chat-thread-snippet"><?= e($snippet) ?></span>
              <span class="chat-thread-unread" data-thread-unread="<?= $cid ?>" <?= $cUnread > 0 ? '' : 'hidden' ?> aria-label="<?= $cUnread ?> unread"><?= $cUnread > 99 ? '99+' : $cUnread ?></span>
            </div>
          </a>
        <?php endforeach; ?>
        <p id="chatSearchEmpty" hidden style="text-align:center;color:var(--text-muted);font-size:0.85rem;padding:1.5rem 0.75rem;margin:0;">No matching conversations.</p>
      </nav>
    <?php endif; ?>
  </aside>

  <section class="chat-thread-pane" aria-label="Active conversation">
    <?php if (!$booking): ?>
      <div class="chat-empty-state">
        <?= svgIcon('message', 36) ?>
        <h2 style="margin:0;font-size:1.15rem;color:var(--text-primary);">Select a conversation</h2>
        <p style="margin:0;max-width:34ch;font-size:0.875rem;">Choose a booking conversation to coordinate arrival, gate instructions, or job questions. Official quotes, schedules, and payments stay in the booking page.</p>
      </div>
    <?php else: ?>
      <div class="messenger-wrapper fx-tab-panel-entering">
        <div class="messenger-header">
          <div style="display:flex;align-items:center;gap:0.75rem;min-width:0;">
            <a href="<?= BASE_URL ?>/chat.php" class="btn btn-ghost btn-sm chat-mobile-back" style="border:1px solid var(--border);min-height:36px;">← Chats</a>
            <div style="width:38px;height:38px;border-radius:50%;background:rgba(234,88,12,0.1);border:2px solid var(--color-primary);color:var(--color-primary);font-size:1rem;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
              <?= e(strtoupper(mb_substr($otherUserName, 0, 1))) ?>
            </div>
            <div style="min-width:0;">
              <div style="font-weight:700;font-size:0.95rem;color:var(--text-primary);display:flex;align-items:center;gap:6px;">
                <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= e($otherUserName) ?></span>
                <span class="badge badge-success" style="font-size:0.65rem;padding:1px 6px;"><?= $isCustomer ? 'Worker' : 'Customer' ?></span>
              </div>
              <div style="font-size:0.75rem;color:var(--text-muted);display:flex;align-items:center;gap:4px;flex-wrap:wrap;">
                <span class="tabular-nums">Booking #<?= $bookingId ?></span>
                <span>•</span>
                <span><?= e((string)$booking['cat_name']) ?></span>
              </div>
            </div>
          </div>
          <div style="display:flex;align-items:center;gap:0.5rem;flex-shrink:0;">
            <?php if ($otherUserPhone !== ''): ?>
            <a href="tel:<?= e($otherUserPhone) ?>" class="btn btn-ghost btn-sm" style="border:1px solid var(--border);min-height:36px;font-variant-numeric:tabular-nums;" title="Call <?= e($otherUserPhone) ?>"><?= e($otherUserPhone) ?></a>
            <?php endif; ?>
            <a href="<?= e($bookingContextUrl) ?>" class="btn btn-ghost btn-sm" style="border:1px solid var(--border);min-height:36px;"><?= ($isCustomer && in_array($booking['status'], ['accepted', 'arrived', 'in_progress'], true)) ? 'Track Live' : 'View Booking' ?></a>
          </div>
        </div>
        <div class="fx-chat-context-bar" aria-label="Booking context">
          <div class="fx-chat-context-meta">
            <span class="badge" data-status="<?= e((string)$booking['status']) ?>"><?= e(ucwords(str_replace('_', ' ', (string)$booking['status']))) ?></span>
            <span class="fx-chat-context-service"><?= e((string)$booking['cat_name']) ?></span>
            <span id="chatConnPill" class="fx-conn-pill is-live" aria-live="polite">Live</span>
          </div>
          <a href="<?= e($bookingContextUrl) ?>" class="fx-chat-context-link"><?= ($isCustomer && in_array($booking['status'], ['accepted', 'arrived', 'in_progress'], true)) ? 'Open Live Tracking →' : 'Open Booking →' ?></a>
        </div>

        <div id="chatMessages" class="messenger-feed">
          <div style="text-align:center;color:var(--text-muted);font-size:0.78rem;margin:0.25rem 0 0.75rem;padding:0.5rem 0.75rem;background:var(--bg-card);border:1px solid var(--border);border-radius:10px;">
            <?= svgIcon('shield', 14) ?> Private booking conversation for <strong>Booking #<?= $bookingId ?></strong>. Official quotes, schedules, travel, completion, and cash confirmation remain in the booking workflow.
          </div>
          <div id="chatConversationEmpty" class="chat-conversation-empty"><span><?= svgIcon('message', 22) ?></span><h2>Start your conversation</h2><p>Share arrival details or ask a question about this booking.</p></div>
        </div>

        <div class="quick-reply-bar" id="quickReplyBar">
          <?php if ($isCustomer): ?>
            <button type="button" class="quick-chip" onclick="sendQuickReply('I am outside at the gate')"><?= svgIcon('pin', 13) ?> I'm outside at the gate</button>
            <button type="button" class="quick-chip" onclick="sendQuickReply('Please call me when you arrive')"><?= svgIcon('phone', 13) ?> Call when you arrive</button>
            <button type="button" class="quick-chip" onclick="sendQuickReply('The house has a landmark nearby')"><?= svgIcon('home', 13) ?> Near landmark</button>
            <button type="button" class="quick-chip" onclick="sendQuickReply('Are you on the way?')"><?= svgIcon('time', 13) ?> Are you on the way?</button>
          <?php else: ?>
            <button type="button" class="quick-chip" onclick="sendQuickReply('I am on my way now')"><?= svgIcon('compass', 13) ?> On my way now</button>
            <button type="button" class="quick-chip" onclick="sendQuickReply('I have arrived outside')"><?= svgIcon('pin', 13) ?> I have arrived outside</button>
            <button type="button" class="quick-chip" onclick="sendQuickReply('Traffic is heavy, delayed ~5 mins')"><?= svgIcon('hourglass', 13) ?> Delayed ~5 mins</button>
            <button type="button" class="quick-chip" onclick="sendQuickReply('Please check your front gate/door')"><?= svgIcon('door', 13) ?> Check front gate</button>
          <?php endif; ?>
        </div>

        <div class="messenger-input-bar">
          <div id="chatStatus" class="alert alert-info alert-persistent" role="status" hidden></div>
          <form id="chatForm" data-no-loader style="display:flex;gap:0.5rem;align-items:center;">
            <label class="sr-only" for="messageInput">Message</label>
            <input type="text" id="messageInput" maxlength="65535" class="form-control" placeholder="Type a message..." required autocomplete="off" enterkeyhint="send" style="flex:1;background:var(--bg-secondary);padding:0.65rem 1rem;">
            <button type="submit" class="btn btn-primary" style="padding:0.65rem 1.15rem;border-radius:9999px;display:inline-flex;align-items:center;gap:6px;font-weight:600;">
              <span>Send</span> <?= svgIcon('send', 15) ?>
            </button>
          </form>
        </div>
      </div>
    <?php endif; ?>
  </section>
</div>
<?php endif; ?>

<script>
window.FIXITPRO_CHAT = <?= json_encode([
  'booking_id' => $booking ? $bookingId : 0,
  'user_id' => $userId,
  'base_url' => BASE_URL,
  'csrf_token' => csrf(),
  'is_modal' => $isModal,
], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
</script>
<script src="<?= BASE_URL ?>/assets/js/chat.js?v=<?= filemtime(__DIR__ . '/assets/js/chat.js') ?>" defer></script>

<?php include __DIR__ . '/includes/footer.php'; ?>

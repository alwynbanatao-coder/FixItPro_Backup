<?php
/** Keep retired billing notices in storage without presenting them as current instructions. */
function visibleNotificationPredicate(): string {
    return "(LOCATE(':overtime_review:', COALESCE(dedupe_key,''))=0
        AND COALESCE(title,'') NOT IN ('Job Completed — Billing Flagged for Review','Job Completed — Overtime Flagged for Review')
        AND COALESCE(title,'') NOT LIKE 'Billing Confirmed for Booking #%')";
}
function notificationAccessibleBooking(PDO $pdo,int $bookingId,string $role,int $userId): bool {
    if ($bookingId <= 0 || $userId <= 0 || !in_array($role, ['customer', 'worker', 'admin'], true)) return false;
    $owner = $role === 'admin' ? '1=1' : "b.{$role}_id = ?";
    $q = $pdo->prepare("SELECT 1 FROM bookings b WHERE b.id = ? AND {$owner} LIMIT 1");
    $q->execute($role === 'admin' ? [$bookingId] : [$bookingId, $userId]);
    return (bool)$q->fetchColumn();
}
function notificationDestination(array $notification,string $role,?PDO $pdo=null,?int $userId=null): string {
    $key=(string)($notification['dedupe_key']??'');
    $quoteBookingId = null;
    if (preg_match('/^quote-request:([1-9][0-9]*)(?::|$)/', $key, $m)) {
        $quoteBookingId = (int)$m[1];
    } elseif (preg_match('/^quotation:([1-9][0-9]*):/', $key, $m)) {
        if ($pdo !== null) {
            $q = $pdo->prepare('SELECT booking_id FROM booking_quotations WHERE id = ? LIMIT 1');
            $q->execute([(int)$m[1]]);
            $bid = (int)$q->fetchColumn();
            if ($bid > 0) $quoteBookingId = $bid;
        }
        if ($quoteBookingId === null && preg_match('/^Request #([1-9][0-9]*):/', (string)($notification['message'] ?? ''), $mm)) {
            $quoteBookingId = (int)$mm[1];
        }
    } elseif (preg_match('/^booking:([1-9][0-9]*):reserved_conflict:/', $key, $m)) {
        $quoteBookingId = (int)$m[1];
    }
    if ($quoteBookingId !== null) {
        if ($pdo !== null && $userId !== null && !notificationAccessibleBooking($pdo, $quoteBookingId, $role, $userId)) {
            return BASE_URL . ($role === 'admin' ? '/admin/bookings.php' : '/quotation_requests.php');
        }
        return BASE_URL . '/quotation_requests.php?booking_id=' . $quoteBookingId;
    }
    if ($role === 'customer'
        && preg_match('/^(?:quote-(?!request:)|5b-settle-)/', $key)
        && preg_match('/\bBooking #([1-9]\d*)\b/', (string)($notification['message'] ?? ''), $m)) {
        $bookingId = (int)$m[1];
        if ($pdo !== null && $userId !== null && !notificationAccessibleBooking($pdo, $bookingId, $role, $userId)) {
            return BASE_URL . '/customer/history.php';
        }
        return BASE_URL . '/customer/tracking.php?booking_id=' . $bookingId;
    }
    if($role==='customer'&&preg_match('/^booking:([1-9][0-9]*):5d:/',$key,$m))return BASE_URL.'/customer/tracking.php?booking_id='.$m[1];
    if($role==='worker'&&preg_match('/^booking:([1-9][0-9]*):5d:/',$key,$m))return BASE_URL.'/worker/dashboard.php?booking_id='.$m[1];
    if(preg_match('/^chat:(\d+):/',$key,$m))return BASE_URL.'/chat.php?booking_id='.$m[1];
    if($role==='admin'&&preg_match('/^complaint:([1-9]\d*):filed:admin:/',$key,$m))return BASE_URL.'/admin/complaints.php?tab=complaints&edit='.$m[1];
    if($role==='admin'&&preg_match('/^review_report:([1-9]\d*):admin:/',$key))return BASE_URL.'/admin/reviews.php';
    if($role==='admin'&&preg_match('/^booking:[1-9]\d*:cancellation:([1-9]\d*):/',$key,$m))return BASE_URL.'/admin/complaints.php?tab=cancellations&case='.$m[1];
    if($role==='worker'&&preg_match('/^booking:([1-9]\d*):cancellation:/',$key,$m))return BASE_URL.'/worker/dashboard.php?booking_id='.$m[1].'#booking-cancellation-'.$m[1];
    if($role==='worker'&&preg_match('/^booking:([1-9]\d*):payment_/',$key,$m))return BASE_URL.'/worker/dashboard.php?booking_id='.$m[1].'#selected-job-update';
    if($role==='admin'&&preg_match('/^watchdog:booking:([1-9]\d*):/',$key,$m))return BASE_URL.'/admin/bookings.php?q='.$m[1];
    if($role==='customer'&&preg_match('/^booking:([1-9]\d*):manual_arrival_requested:[1-9]\d*$/D',$key,$m))return BASE_URL.'/customer/tracking.php?booking_id='.$m[1];
    if($role==='customer'&&preg_match('/^booking:([1-9]\d*):(?:accepted|travel_started):[1-9]\d*$/D',$key,$m))return BASE_URL.'/customer/tracking.php?booking_id='.$m[1];
    if(preg_match('/^booking:(\d+):/',$key,$m)) {
        if ($role === 'customer') {
            $bookingId = (int)$m[1];
            if ($pdo !== null && $userId !== null && !notificationAccessibleBooking($pdo, $bookingId, $role, $userId)) {
                return BASE_URL . '/customer/history.php';
            }
            return BASE_URL . '/customer/tracking.php?booking_id=' . $bookingId;
        }
        return BASE_URL . ($role === 'worker' ? '/worker/dashboard.php?booking_id=' . $m[1] . '#booking-' . $m[1] : '/admin/bookings.php?q=' . $m[1]);
    }
    if (preg_match('/^booking-sla:([1-9]\d*):(customer|worker)$/D', $key, $m)) {
        $bookingId = (int)$m[1];
        $participantRole = $m[2];
        if ($role === 'admin') return BASE_URL . '/admin/bookings.php?q=' . $bookingId;
        if ($role !== $participantRole || $pdo === null || $userId === null
            || !notificationAccessibleBooking($pdo, $bookingId, $role, $userId)) {
            return BASE_URL . ($role === 'worker' ? '/worker/dashboard.php' : '/customer/history.php');
        }
        if ($role === 'worker') return BASE_URL . '/worker/dashboard.php?booking_id=' . $bookingId;

        $bookingQuery = $pdo->prepare('SELECT booking_model,category_id FROM bookings WHERE id=? AND customer_id=? LIMIT 1');
        $bookingQuery->execute([$bookingId, $userId]);
        $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
        if (!$booking) return BASE_URL . '/customer/history.php';

        $params = [];
        if (($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote') {
            $scopeQuery = $pdo->prepare("
                SELECT rs.service_id,sc.category_id
                FROM booking_requested_services rs
                JOIN service_catalog sc ON sc.id=rs.service_id
                WHERE rs.booking_id=? AND rs.progress_status NOT IN ('cancelled','staged')
                ORDER BY rs.service_id
            ");
            $scopeQuery->execute([$bookingId]);
            $scope = $scopeQuery->fetchAll(PDO::FETCH_ASSOC);
            $serviceIds = [];
            $categoryIds = [];
            foreach ($scope as $service) {
                $serviceId = filter_var($service['service_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $categoryId = filter_var($service['category_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($serviceId === false || $categoryId === false) {
                    $serviceIds = [];
                    break;
                }
                $serviceIds[] = (int)$serviceId;
                $categoryIds[] = (int)$categoryId;
            }
            if ($serviceIds && count($serviceIds) <= 25) {
                $params['services'] = implode(',', $serviceIds);
                $uniqueCategories = array_unique($categoryIds);
                if (count($uniqueCategories) === 1) $params['category'] = $uniqueCategories[0];
            }
        } elseif ((int)($booking['category_id'] ?? 0) > 0) {
            $params['category'] = (int)$booking['category_id'];
        }
        $rebookPage = ($pdo !== null && ($booking['booking_model'] ?? 'legacy_hourly') === 'specific_quote' && BookingPricing::specificQuoteEnabled($pdo))
            ? '/customer/discover.php'
            : '/customer/book.php';
        return $params
            ? BASE_URL . $rebookPage . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986)
            : BASE_URL . '/customer/history.php#booking-' . $bookingId;
    }
    $notifType = strtolower((string)($notification['type'] ?? ''));
    $notifTitle = (string)($notification['title'] ?? '');
    if ($role === 'admin') {
        if (preg_match('/^complaint:([1-9]\d*):/', $key, $m)) return BASE_URL . '/admin/complaints.php?tab=complaints&edit=' . $m[1];
        if ($notifType === 'complaint' || preg_match('/dispute|complaint|discrepancy/i', $notifTitle)) return BASE_URL . '/admin/complaints.php?status=unresolved';
        if (preg_match('/deletion/i', $notifTitle) || $notifType === 'account_deletion') return BASE_URL . '/admin/account_deletion_requests.php';
        if ($notifType === 'portfolio' || preg_match('/portfolio/i', $notifTitle)) return BASE_URL . '/admin/portfolio.php?status=pending';
        if (preg_match('/service application|qualification/i', $notifTitle)) return BASE_URL . '/admin/verifications.php?specific_services=1';
        if (preg_match('/verif|identity|certific|credential/i', $notifTitle)) return BASE_URL . '/admin/verifications.php?status=pending';
        return BASE_URL . '/admin/bookings.php';
    }
    if ($role === 'worker') {
        if ($notifType === 'portfolio') return BASE_URL . '/worker/profile.php#portfolio-gallery';
        if (preg_match('/service application|qualification|specific service/i', $notifTitle)) return BASE_URL . '/worker/profile.php?specific_services=1';
        if (preg_match('/certific/i', $notifTitle)) return BASE_URL . '/worker/profile.php#trade-credentials';
        if (preg_match('/verif|identity/i', $notifTitle)) return BASE_URL . '/worker/profile.php#identity-verification';
        if ($notifType === 'complaint') return BASE_URL . '/worker/reports.php';
        return BASE_URL . '/worker/dashboard.php';
    }
    if ($notifType === 'complaint') return BASE_URL . '/customer/history.php';
    return BASE_URL . '/customer/history.php';
}
function notificationFeed(PDO $pdo,int $userId,string $role): array {
    $visible=visibleNotificationPredicate();
    $q=$pdo->prepare("SELECT id,title,message,type,is_read,created_at,dedupe_key FROM notifications WHERE user_id=? AND $visible ORDER BY id DESC LIMIT 20");$q->execute([$userId]);$rows=$q->fetchAll();
    foreach($rows as&$row){$row['id']=(int)$row['id'];$row['is_read']=(int)$row['is_read'];$row['url']=notificationDestination($row,$role,$pdo,$userId);unset($row['dedupe_key']);}unset($row);
    $q=$pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0 AND $visible");$q->execute([$userId]);
    return ['success'=>true,'notifications'=>$rows,'unread'=>(int)$q->fetchColumn(),'latest_id'=>$rows?(int)$rows[0]['id']:0];
}
function acknowledgeNotifications(PDO $pdo,int $userId,array $input): void {
    foreach(['id','through_id']as$key)if(array_key_exists($key,$input)&&(!is_string($input[$key])||!preg_match('/^[1-9]\d*$/D',$input[$key])||(float)$input[$key]>PHP_INT_MAX))throw new InvalidArgumentException('Invalid notification selection.');
    if(isset($input['id'])){
        $q=$pdo->prepare('SELECT id FROM notifications WHERE id=? AND user_id=?');$q->execute([$input['id'],$userId]);if(!$q->fetchColumn())throw new DomainException('This notification is unavailable.');
        $pdo->prepare('UPDATE notifications SET is_read=1 WHERE id=? AND user_id=?')->execute([$input['id'],$userId]);
    }elseif(isset($input['through_id']))$pdo->prepare('UPDATE notifications SET is_read=1 WHERE user_id=? AND id<=?')->execute([$userId,$input['through_id']]);
    else $pdo->prepare('UPDATE notifications SET is_read=1 WHERE user_id=?')->execute([$userId]); // Existing clients; new UI always supplies its snapshot.
}

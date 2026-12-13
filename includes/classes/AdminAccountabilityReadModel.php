<?php
declare(strict_types=1);

final class AdminAccountabilityReadModel
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public static function schemaReady(PDO $pdo): bool
    {
        $required = [
            'users',
            'bookings',
            'complaints',
            'review_reports',
            'reviews',
            'booking_accountability_incidents',
            'booking_cancellation_cases',
            'booking_cancellation_events',
            'booking_status_history',
            'booking_settlements',
            'booking_travel_authorizations',
            'admin_audit_log',
        ];
        $stmt = $pdo->prepare(
            'SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(',', array_fill(0, count($required), '?')) . ')'
        );
        $stmt->execute($required);
        if ((int)$stmt->fetchColumn() !== count($required)) {
            return false;
        }

        $columns = $pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND (
                 (TABLE_NAME='complaints' AND COLUMN_NAME IN ('resolved_by','resolved_at','resolution_notes'))
                 OR (TABLE_NAME='review_reports' AND COLUMN_NAME IN ('resolved_by','resolved_at','resolution_notes'))
             )"
        )->fetchAll(PDO::FETCH_ASSOC);
        $seen = [];
        foreach ($columns as $column) {
            $seen[$column['TABLE_NAME']][$column['COLUMN_NAME']] = true;
        }
        foreach (['complaints', 'review_reports'] as $table) {
            foreach (['resolved_by', 'resolved_at', 'resolution_notes'] as $column) {
                if (empty($seen[$table][$column])) {
                    return false;
                }
            }
        }
        $statusType = $pdo->query(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='review_reports' AND COLUMN_NAME='status'"
        )->fetchColumn();
        if (!is_string($statusType) || !str_contains($statusType, "'upheld'") || !str_contains($statusType, "'not_upheld'")) {
            return false;
        }
        return true;
    }

    public function getUser(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, name, email, role, is_active, booking_restricted_until
             FROM users WHERE id=? AND role IN ('worker','customer')"
        );
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function listUsers(array $filters, int $page = 1, int $pageSize = 25): array
    {
        $pageSize = max(1, min(100, $pageSize));
        $page = max(1, $page);
        $metricsSql = $this->metricsSql();
        $fromSql = "FROM users u LEFT JOIN ({$metricsSql}) m ON m.subject_user_id=u.id";
        $where = ["u.role IN ('worker','customer')"];
        $params = [];

        $role = (string)($filters['role'] ?? 'all');
        if (in_array($role, ['worker', 'customer'], true)) {
            $where[] = 'u.role=?';
            $params[] = $role;
        }

        $search = trim((string)($filters['search'] ?? ''));
        if ($search !== '') {
            $where[] = '(u.name LIKE ? OR u.email LIKE ? OR CAST(u.id AS CHAR) LIKE ?)';
            $term = '%' . $search . '%';
            array_push($params, $term, $term, $term);
        }

        $standing = (string)($filters['standing'] ?? 'all');
        if ($standing === 'active') {
            $where[] = 'u.is_active=1 AND (u.booking_restricted_until IS NULL OR u.booking_restricted_until<=NOW())';
        } elseif ($standing === 'restricted') {
            $where[] = 'u.is_active=1 AND u.booking_restricted_until>NOW()';
        } elseif ($standing === 'suspended') {
            $where[] = 'u.is_active=0';
        }

        $open = (string)($filters['open'] ?? 'all');
        if ($open === 'yes') {
            $where[] = 'COALESCE(m.open_total,0)>0';
        } elseif ($open === 'no') {
            $where[] = 'COALESCE(m.open_total,0)=0';
        }
        $whereSql = ' WHERE ' . implode(' AND ', $where);

        $count = $this->pdo->prepare('SELECT COUNT(*) ' . $fromSql . $whereSql);
        $count->execute($params);
        $total = (int)$count->fetchColumn();
        $pages = max(1, (int)ceil($total / $pageSize));
        $page = min($page, $pages);
        $offset = ($page - 1) * $pageSize;

        $sql = "SELECT u.id, u.name, u.email, u.role, u.is_active, u.booking_restricted_until,
                    COALESCE(m.cancellations_confirmed,0) AS cancellations_confirmed,
                    COALESCE(m.cancellations_total,0) AS cancellations_total,
                    COALESCE(m.cancellations_open,0) AS cancellations_open,
                    COALESCE(m.complaints_confirmed,0) AS complaints_confirmed,
                    COALESCE(m.complaints_total,0) AS complaints_total,
                    COALESCE(m.complaints_open,0) AS complaints_open,
                    COALESCE(m.disputes_confirmed,0) AS disputes_confirmed,
                    COALESCE(m.disputes_total,0) AS disputes_total,
                    COALESCE(m.disputes_open,0) AS disputes_open,
                    COALESCE(m.no_shows_confirmed,0) AS no_shows_confirmed,
                    COALESCE(m.no_shows_total,0) AS no_shows_total,
                    COALESCE(m.no_shows_open,0) AS no_shows_open,
                    COALESCE(m.open_total,0) AS open_total,
                    GREATEST(COALESCE(m.cancellations_total,0), COALESCE(m.complaints_total,0),
                        COALESCE(m.disputes_total,0), COALESCE(m.no_shows_total,0)) AS highest_metric
                {$fromSql}{$whereSql}
                ORDER BY highest_metric DESC,
                    (COALESCE(m.cancellations_confirmed,0)+COALESCE(m.complaints_confirmed,0)+
                     COALESCE(m.disputes_confirmed,0)+COALESCE(m.no_shows_confirmed,0)) DESC,
                    open_total DESC, u.name ASC
                LIMIT {$pageSize} OFFSET {$offset}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return [
            'users' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    public function incidentsForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM (' . $this->incidentUnionSql() . ')
             AS normalized_incidents WHERE subject_user_id=?
             ORDER BY created_at DESC, source_table ASC, source_id DESC'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function auditHistoryForUser(int $userId): array
    {
        $targetIds = [
            'complaint' => [],
            'review_report' => [],
            'booking_accountability_incident' => [],
            'booking_cancellation_case' => [],
            'booking_settlement' => [],
            'booking' => [],
        ];
        foreach ($this->incidentsForUser($userId) as $incident) {
            $sourceId = (int)$incident['source_id'];
            switch ($incident['source_table']) {
                case 'complaints':
                    $targetIds['complaint'][$sourceId] = $sourceId;
                    break;
                case 'review_reports':
                    $targetIds['review_report'][$sourceId] = $sourceId;
                    break;
                case 'booking_accountability_incidents':
                    $targetIds['booking_accountability_incident'][$sourceId] = $sourceId;
                    break;
                case 'booking_cancellation_cases':
                    $targetIds['booking_cancellation_case'][$sourceId] = $sourceId;
                    break;
                case 'booking_settlements':
                    $targetIds['booking_settlement'][$sourceId] = $sourceId;
                    break;
                case 'booking_travel_authorizations':
                    $targetIds['booking'][(int)$incident['booking_id']] = (int)$incident['booking_id'];
                    break;
            }
        }

        $conditions = ['(a.target_type=? AND a.target_id=?)'];
        $params = ['user', $userId];
        foreach ($targetIds as $targetType => $ids) {
            if (!$ids) {
                continue;
            }
            $ids = array_values($ids);
            $conditions[] = '(a.target_type=? AND a.target_id IN (' . implode(',', array_fill(0, count($ids), '?')) . '))';
            array_push($params, $targetType, ...$ids);
        }
        $stmt = $this->pdo->prepare(
            'SELECT a.*, admin.name AS admin_name FROM admin_audit_log a
             JOIN users admin ON admin.id=a.admin_id
             WHERE ' . implode(' OR ', $conditions) . '
             ORDER BY a.created_at DESC, a.id DESC LIMIT 100'
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function metricsSql(): string
    {
        return "SELECT subject_user_id,
            COUNT(DISTINCT CASE WHEN category='cancellation' THEN metric_key END) AS cancellations_total,
            COUNT(DISTINCT CASE WHEN category='cancellation' AND is_confirmed_finding=1 THEN metric_key END) AS cancellations_confirmed,
            COUNT(DISTINCT CASE WHEN category='cancellation' AND is_open_case=1 THEN metric_key END) AS cancellations_open,
            COUNT(DISTINCT CASE WHEN category='complaint' THEN metric_key END) AS complaints_total,
            COUNT(DISTINCT CASE WHEN category='complaint' AND is_confirmed_finding=1 THEN metric_key END) AS complaints_confirmed,
            COUNT(DISTINCT CASE WHEN category='complaint' AND is_open_case=1 THEN metric_key END) AS complaints_open,
            COUNT(DISTINCT CASE WHEN category='dispute' THEN metric_key END) AS disputes_total,
            COUNT(DISTINCT CASE WHEN category='dispute' AND is_confirmed_finding=1 THEN metric_key END) AS disputes_confirmed,
            COUNT(DISTINCT CASE WHEN category='dispute' AND is_open_case=1 THEN metric_key END) AS disputes_open,
            COUNT(DISTINCT CASE WHEN category='no_show' THEN metric_key END) AS no_shows_total,
            COUNT(DISTINCT CASE WHEN category='no_show' AND is_confirmed_finding=1 THEN metric_key END) AS no_shows_confirmed,
            COUNT(DISTINCT CASE WHEN category='no_show' AND is_open_case=1 THEN metric_key END) AS no_shows_open,
            COUNT(DISTINCT CASE WHEN is_open_case=1 THEN metric_key END) AS open_total
            FROM (" . $this->incidentUnionSql() . ') AS case_rows
            GROUP BY subject_user_id';
    }

    private function incidentUnionSql(): string
    {
        return "
            SELECT c.against_id AS subject_user_id, subject.role AS subject_role,
                c.complainant_id AS reporter_user_id, c.against_id AS counterpart_user_id,
                counterpart.name AS counterpart_name, c.booking_id,
                CASE WHEN c.complaint_type='worker_no_show' THEN 'no_show'
                     WHEN c.dispute_scope='cash_discrepancy' OR c.complaint_type='cash_discrepancy' THEN 'dispute'
                     ELSE 'complaint' END AS category,
                'complaints' AS source_table, c.id AS source_id, c.status,
                (c.status='upheld') AS is_confirmed_finding,
                c.description, c.evidence_file AS evidence_path, NULL AS evidence_text,
                c.created_at, c.updated_at, c.resolved_by, c.resolved_at,
                COALESCE(c.resolution_notes,c.admin_notes) AS resolution_notes,
                (c.status IN ('open','under_review')) AS is_open_case,
                NULL AS source_variant, NULL AS settlement_amount,
                CASE WHEN c.complaint_type='worker_no_show' THEN CONCAT('no_show:',c.booking_id,':',c.against_id)
                     ELSE CONCAT('complaint:',c.id) END AS metric_key
            FROM complaints c
            JOIN users subject ON subject.id=c.against_id
            JOIN users counterpart ON counterpart.id=c.complainant_id

            UNION ALL

            SELECT CASE WHEN r.reviewer_role='worker' THEN r.worker_id ELSE r.customer_id END AS subject_user_id,
                subject.role AS subject_role, rr.reported_by AS reporter_user_id,
                rr.reported_by AS counterpart_user_id, counterpart.name AS counterpart_name,
                r.booking_id, 'complaint' AS category, 'review_reports' AS source_table,
                rr.id AS source_id, rr.status,
                (rr.status IN ('upheld','removed')) AS is_confirmed_finding,
                rr.reason AS description, NULL AS evidence_path, r.comment AS evidence_text,
                rr.created_at, COALESCE(rr.resolved_at,rr.created_at) AS updated_at,
                rr.resolved_by, rr.resolved_at, rr.resolution_notes,
                (rr.status='pending') AS is_open_case,
                NULL AS source_variant, NULL AS settlement_amount,
                CONCAT('review_report:',rr.id) AS metric_key
            FROM review_reports rr
            JOIN reviews r ON r.id=rr.review_id
            JOIN users subject ON subject.id=CASE WHEN r.reviewer_role='worker' THEN r.worker_id ELSE r.customer_id END
            JOIN users counterpart ON counterpart.id=rr.reported_by

            UNION ALL

            SELECT i.user_id AS subject_user_id, i.user_role AS subject_role,
                i.reported_by_id AS reporter_user_id,
                CASE WHEN i.user_role='worker' THEN b.customer_id ELSE b.worker_id END AS counterpart_user_id,
                counterpart.name AS counterpart_name, i.booking_id,
                CASE WHEN i.incident_type IN ('customer_no_show','worker_no_show') THEN 'no_show'
                     WHEN i.incident_type='late_cancellation' THEN 'cancellation'
                     ELSE 'dispute' END AS category,
                'booking_accountability_incidents' AS source_table, i.id AS source_id, i.status,
                (i.status='confirmed_qualifying') AS is_confirmed_finding,
                i.reason AS description, NULL AS evidence_path,
                CONCAT_WS('\n', NULLIF(i.dispute_text,''), NULLIF(i.evidence_summary,'')) AS evidence_text,
                i.created_at, i.updated_at, i.admin_id AS resolved_by, i.resolved_at,
                i.admin_notes AS resolution_notes,
                (i.status IN ('reported','disputed')) AS is_open_case,
                NULL AS source_variant, NULL AS settlement_amount,
                CASE WHEN i.incident_type='late_cancellation' THEN CONCAT('cancellation:',i.booking_id,':',i.user_id)
                     WHEN i.incident_type IN ('customer_no_show','worker_no_show') THEN CONCAT('no_show:',i.booking_id,':',i.user_id)
                     ELSE CONCAT('accountability:',i.id) END AS metric_key
            FROM booking_accountability_incidents i
            JOIN bookings b ON b.id=i.booking_id
            JOIN users counterpart ON counterpart.id=CASE WHEN i.user_role='worker' THEN b.customer_id ELSE b.worker_id END

            UNION ALL

            SELECT cc.initiator_id AS subject_user_id, cc.initiator_role AS subject_role,
                cc.initiator_id AS reporter_user_id,
                CASE WHEN cc.initiator_role='worker' THEN b.customer_id ELSE b.worker_id END AS counterpart_user_id,
                counterpart.name AS counterpart_name, cc.booking_id, 'cancellation' AS category,
                'booking_cancellation_cases' AS source_table, cc.id AS source_id, cc.state AS status,
                0 AS is_confirmed_finding, cc.reason AS description, NULL AS evidence_path,
                NULL AS evidence_text, cc.opened_at AS created_at,
                COALESCE(cc.closed_at,cc.opened_at) AS updated_at,
                (SELECT ev.actor_id FROM booking_cancellation_events ev
                    WHERE ev.case_id=cc.id AND ev.actor_role='admin' ORDER BY ev.id DESC LIMIT 1) AS resolved_by,
                (SELECT ev.occurred_at FROM booking_cancellation_events ev
                    WHERE ev.case_id=cc.id AND ev.actor_role='admin' ORDER BY ev.id DESC LIMIT 1) AS resolved_at,
                COALESCE((SELECT ev.note FROM booking_cancellation_events ev
                    WHERE ev.case_id=cc.id AND ev.actor_role='admin' ORDER BY ev.id DESC LIMIT 1),cc.resolution) AS resolution_notes,
                (cc.state IN ('pending_counterparty','pending_admin')) AS is_open_case,
                cc.case_type AS source_variant, NULL AS settlement_amount,
                CONCAT('cancellation:',cc.booking_id,':',cc.initiator_id) AS metric_key
            FROM booking_cancellation_cases cc
            JOIN bookings b ON b.id=cc.booking_id
            JOIN users counterpart ON counterpart.id=CASE WHEN cc.initiator_role='worker' THEN b.customer_id ELSE b.worker_id END
            WHERE cc.initiator_role IN ('worker','customer')

            UNION ALL

            SELECT h.changed_by AS subject_user_id, h.actor_role AS subject_role,
                h.changed_by AS reporter_user_id,
                CASE WHEN h.actor_role='worker' THEN b.customer_id ELSE b.worker_id END AS counterpart_user_id,
                counterpart.name AS counterpart_name, h.booking_id, 'cancellation' AS category,
                'booking_status_history' AS source_table, h.id AS source_id, 'recorded' AS status,
                0 AS is_confirmed_finding, COALESCE(h.reason,'Legacy booking cancellation') AS description,
                NULL AS evidence_path, NULL AS evidence_text, h.created_at, h.created_at AS updated_at,
                NULL AS resolved_by, NULL AS resolved_at, NULL AS resolution_notes, 0 AS is_open_case,
                NULL AS source_variant, NULL AS settlement_amount,
                CONCAT('cancellation:',h.booking_id,':',h.changed_by) AS metric_key
            FROM booking_status_history h
            JOIN bookings b ON b.id=h.booking_id
            JOIN users subject ON subject.id=h.changed_by
            JOIN users counterpart ON counterpart.id=CASE WHEN h.actor_role='worker' THEN b.customer_id ELSE b.worker_id END
            WHERE h.to_status='cancelled' AND h.actor_role IN ('worker','customer') AND h.changed_by IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM booking_cancellation_cases cc WHERE cc.booking_id=h.booking_id)
                AND NOT EXISTS (SELECT 1 FROM booking_accountability_incidents i
                    WHERE i.booking_id=h.booking_id AND i.user_id=h.changed_by AND i.incident_type='late_cancellation')

            UNION ALL

            SELECT CASE WHEN s.proposed_by_role='worker' THEN b.customer_id ELSE b.worker_id END AS subject_user_id,
                CASE WHEN s.proposed_by_role='worker' THEN 'customer' ELSE 'worker' END AS subject_role,
                s.proposed_by_id AS reporter_user_id, s.proposed_by_id AS counterpart_user_id,
                reporter.name AS counterpart_name, s.booking_id, 'dispute' AS category,
                'booking_settlements' AS source_table, s.id AS source_id,
                CASE WHEN s.status='admin_resolved' THEN COALESCE(
                    (SELECT JSON_UNQUOTE(JSON_EXTRACT(a.after_state,'$.resolution_outcome'))
                     FROM admin_audit_log a WHERE a.target_type='booking_settlement'
                        AND a.target_id=s.id AND a.action='settlement.admin_resolved'
                     ORDER BY a.id DESC LIMIT 1),
                    s.status) ELSE s.status END AS status,
                (CASE WHEN s.status='admin_resolved' AND COALESCE(
                    (SELECT JSON_UNQUOTE(JSON_EXTRACT(a.after_state,'$.resolution_outcome'))
                     FROM admin_audit_log a WHERE a.target_type='booking_settlement'
                        AND a.target_id=s.id AND a.action='settlement.admin_resolved'
                     ORDER BY a.id DESC LIMIT 1),s.status)='upheld' THEN 1 ELSE 0 END) AS is_confirmed_finding,
                COALESCE(s.dispute_reason,s.adjustment_notes) AS description,
                NULL AS evidence_path, s.dispute_reason AS evidence_text,
                s.created_at, s.updated_at, s.admin_id AS resolved_by, s.admin_resolved_at AS resolved_at,
                s.admin_notes AS resolution_notes,
                (s.status='disputed') AS is_open_case,
                NULL AS source_variant, s.proposed_settlement_amount AS settlement_amount,
                CONCAT('settlement:',s.id) AS metric_key
            FROM booking_settlements s
            JOIN bookings b ON b.id=s.booking_id
            JOIN users reporter ON reporter.id=s.proposed_by_id
            WHERE s.disputed_at IS NOT NULL AND s.status IN ('disputed','admin_resolved')

            UNION ALL

            SELECT b.worker_id AS subject_user_id, 'worker' AS subject_role,
                b.customer_id AS reporter_user_id, b.customer_id AS counterpart_user_id,
                customer.name AS counterpart_name, b.id AS booking_id, 'dispute' AS category,
                'booking_travel_authorizations' AS source_table, ta.id AS source_id,
                CASE WHEN b.requires_admin_review=1 THEN 'disputed' ELSE COALESCE(
                    (SELECT JSON_UNQUOTE(JSON_EXTRACT(a.after_state,'$.resolution_outcome'))
                     FROM admin_audit_log a WHERE a.target_type='booking' AND a.target_id=b.id
                        AND a.action='booking.completion_dispute_reviewed' ORDER BY a.id DESC LIMIT 1),
                    'resolved') END AS status,
                (CASE WHEN b.requires_admin_review=0 AND COALESCE(
                    (SELECT JSON_UNQUOTE(JSON_EXTRACT(a.after_state,'$.resolution_outcome'))
                     FROM admin_audit_log a WHERE a.target_type='booking' AND a.target_id=b.id
                        AND a.action='booking.completion_dispute_reviewed'
                     ORDER BY a.id DESC LIMIT 1),'resolved')='upheld' THEN 1 ELSE 0 END) AS is_confirmed_finding,
                ta.customer_completion_dispute_reason AS description,
                ta.worker_completion_evidence AS evidence_path, ta.worker_completion_notes AS evidence_text,
                COALESCE(ta.customer_completion_disputed_at,b.updated_at) AS created_at,
                COALESCE((SELECT a.created_at FROM admin_audit_log a WHERE a.target_type='booking'
                    AND a.target_id=b.id AND a.action='booking.completion_dispute_reviewed'
                    ORDER BY a.id DESC LIMIT 1),ta.customer_completion_disputed_at,b.updated_at) AS updated_at,
                (SELECT a.admin_id FROM admin_audit_log a WHERE a.target_type='booking'
                    AND a.target_id=b.id AND a.action='booking.completion_dispute_reviewed'
                    ORDER BY a.id DESC LIMIT 1) AS resolved_by,
                (SELECT a.created_at FROM admin_audit_log a WHERE a.target_type='booking'
                    AND a.target_id=b.id AND a.action='booking.completion_dispute_reviewed'
                    ORDER BY a.id DESC LIMIT 1) AS resolved_at,
                (SELECT a.reason FROM admin_audit_log a WHERE a.target_type='booking'
                    AND a.target_id=b.id AND a.action='booking.completion_dispute_reviewed'
                    ORDER BY a.id DESC LIMIT 1) AS resolution_notes,
                (b.requires_admin_review=1) AS is_open_case,
                NULL AS source_variant, NULL AS settlement_amount,
                CONCAT('completion:',b.id,':',ta.id) AS metric_key
            FROM booking_travel_authorizations ta
            JOIN bookings b ON b.id=ta.booking_id
            JOIN users customer ON customer.id=b.customer_id
            WHERE ta.completion_status='disputed'
        ";
    }
}

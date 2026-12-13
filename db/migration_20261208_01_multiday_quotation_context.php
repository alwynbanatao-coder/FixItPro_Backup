<?php
declare(strict_types=1);

function migrateMultiDayQuotationContext(PDO $pdo, string $target, bool $authorizeDevelopment = false): void
{
    if (!in_array($target, ['skilledworker_backupdb_test', 'skilledworker_backupdb'], true)
        || ($target === 'skilledworker_backupdb' && !$authorizeDevelopment)
        || $pdo->query('SELECT DATABASE()')->fetchColumn() !== $target
        || (int)$pdo->query('SELECT @@port')->fetchColumn() !== 3307
        || $pdo->inTransaction()) {
        throw new RuntimeException('Unauthorized multi-day quotation migration target.');
    }

    $version = '20261208_01_multiday_quotation_context';
    $checksum = hash_file('sha256', __FILE__);
    $lockName = 'phase3b:' . $target;
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) {
        throw new RuntimeException('Migration locked.');
    }

    try {
        $columns = [
            'multi_day_material_staging',
            'multi_day_material_note',
            'multi_day_milestones_json',
            'multi_day_storage_note',
        ];
        $placeholders = implode(',', array_fill(0, count($columns), '?'));
        $columnQuery = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_quotations'
              AND COLUMN_NAME IN ({$placeholders})");
        $columnQuery->execute($columns);
        $existingColumns = $columnQuery->fetchAll(PDO::FETCH_COLUMN);
        $triggerQuery = $pdo->prepare("SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_3b_quote_multiday_update'");
        $triggerQuery->execute();
        $existingTrigger = $triggerQuery->fetchColumn();

        $migrationQuery = $pdo->prepare('SELECT * FROM schema_migrations WHERE version=?');
        $migrationQuery->execute([$version]);
        $record = $migrationQuery->fetch(PDO::FETCH_ASSOC);
        if ($record && !hash_equals((string)$record['checksum'], $checksum)) {
            throw new RuntimeException('Migration checksum mismatch.');
        }
        if (!$record && ($existingColumns || $existingTrigger !== false)) {
            throw new RuntimeException('Untracked quotation-context schema exists; reconcile it explicitly.');
        }
        if ($record && $record['state'] === 'applied') {
            if (count($existingColumns) !== count($columns)
                || !is_string($existingTrigger)
                || strpos($existingTrigger, 'multi_day_milestones_json') === false) {
                throw new RuntimeException('Applied multi-day quotation schema is incomplete.');
            }
            return;
        }
        if (!$record) {
            $pdo->prepare("INSERT INTO schema_migrations(version,checksum,state,completed_steps,started_at)
                VALUES (?,?,'running','{}',NOW())")->execute([$version, $checksum]);
        }
        if ($existingColumns && count($existingColumns) !== count($columns)) {
            throw new RuntimeException('Partial multi-day quotation columns require manual reconciliation.');
        }
        if (!$existingColumns) {
            $pdo->exec("ALTER TABLE booking_quotations
                ADD COLUMN multi_day_material_staging ENUM('none','day1_upfront','phased') NULL,
                ADD COLUMN multi_day_material_note TEXT NULL,
                ADD COLUMN multi_day_milestones_json TEXT NULL,
                ADD COLUMN multi_day_storage_note TEXT NULL");
        }
        if ($existingTrigger === false) {
            $pdo->exec(<<<'SQL'
CREATE TRIGGER trg_3b_quote_multiday_update BEFORE UPDATE ON booking_quotations FOR EACH ROW
BEGIN
 IF OLD.status<>'draft' AND (
  NOT(NEW.multi_day_material_staging<=>OLD.multi_day_material_staging)
  OR NOT(NEW.multi_day_material_note<=>OLD.multi_day_material_note)
  OR NOT(NEW.multi_day_milestones_json<=>OLD.multi_day_milestones_json)
  OR NOT(NEW.multi_day_storage_note<=>OLD.multi_day_storage_note)
 ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Published multi-day quotation context is immutable; create a new version.'; END IF;
END
SQL);
        } elseif (strpos((string)$existingTrigger, 'multi_day_milestones_json') === false) {
            throw new RuntimeException('Existing multi-day quotation trigger does not match the migration.');
        }

        $columnQuery->execute($columns);
        if (count($columnQuery->fetchAll(PDO::FETCH_COLUMN)) !== count($columns)) {
            throw new RuntimeException('Multi-day quotation columns failed verification.');
        }
        $triggerQuery->execute();
        $triggerStatement = $triggerQuery->fetchColumn();
        if (!is_string($triggerStatement) || strpos($triggerStatement, 'multi_day_milestones_json') === false) {
            throw new RuntimeException('Multi-day quotation immutability trigger failed verification.');
        }
        $pdo->prepare("UPDATE schema_migrations SET state='applied',completed_steps=?,applied_at=COALESCE(applied_at,NOW()),last_error=NULL
            WHERE version=?")->execute([json_encode(['columns' => $columns, 'trigger' => 'trg_3b_quote_multiday_update']), $version]);
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
}

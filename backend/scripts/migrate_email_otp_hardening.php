<?php
/**
 * Migrate `email_verification_tokens` away from the permanent
 * `UNIQUE KEY uq_email_token_pending_email (pending_email)` lock so expired,
 * consumed, or invalidated emails can be re-verified while preserving atomic
 * uniqueness across currently active reservations.
 *
 * Usage:
 *   C:\xampp\php\php.exe backend\scripts\migrate_email_otp_hardening.php
 *   C:\xampp\php\php.exe backend\scripts\migrate_email_otp_hardening.php --dry-run
 *   C:\xampp\php\php.exe backend\scripts\migrate_email_otp_hardening.php --rollback
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This migration script can only be run from the command line.\n");
}

ini_set('session.save_path', sys_get_temp_dir());
require __DIR__ . '/../bootstrap.php';

use Guinhawa\Database;
use Guinhawa\Schema;

$args = array_slice($argv ?? [], 1);
$dryRun = in_array('--dry-run', $args, true);
$rollback = in_array('--rollback', $args, true);

if ($dryRun && $rollback) {
    fwrite(STDERR, "Specify either --dry-run or --rollback, not both.\n");
    exit(1);
}

function migTableExists(string $table): bool
{
    $row = Database::fetchOne(
        'SELECT COUNT(*) AS total
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$table],
    );
    return (int) ($row['total'] ?? 0) > 0;
}

function migColumnExists(string $table, string $column): bool
{
    $row = Database::fetchOne(
        'SELECT COUNT(*) AS total
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column],
    );
    return (int) ($row['total'] ?? 0) > 0;
}

function migIndexExists(string $table, string $indexName): bool
{
    $row = Database::fetchOne(
        'SELECT COUNT(*) AS total
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
        [$table, $indexName],
    );
    return (int) ($row['total'] ?? 0) > 0;
}

function migQuoteId(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('Unsafe identifier rejected: ' . $name);
    }
    return '`' . $name . '`';
}

$versionRow = Database::fetchOne('SELECT VERSION() AS version');
$serverVersion = (string) ($versionRow['version'] ?? 'unknown');
$isMariaDb = stripos($serverVersion, 'mariadb') !== false;

echo "Guinhawa email_verification_tokens hardening migration\n";
echo "-----------------------------------------------------\n";
echo 'Database server : ' . ($isMariaDb ? 'MariaDB ' : 'MySQL ') . $serverVersion . "\n";
echo 'Mode            : ' . ($rollback ? 'ROLLBACK' : ($dryRun ? 'DRY-RUN (read-only)' : 'APPLY')) . "\n";
echo "Note            : MySQL/MariaDB DDL statements commit implicitly; DML backfill runs first.\n\n";

$candidates = array_values(array_unique([
    Schema::t('email_verification_tokens'),
    'email_verification_tokens',
]));

$targets = [];
foreach ($candidates as $tableName) {
    if (migTableExists($tableName)) {
        $targets[] = $tableName;
    }
}

if ($targets === []) {
    echo "[warn] No email_verification_tokens table found in current database.\n";
    exit(0);
}

$exitCode = 0;

foreach ($targets as $table) {
    $qTable = migQuoteId($table);
    echo "=== Table: {$table} ===\n";

    $hasActiveCol = migColumnExists($table, 'active_pending_email');
    $hasOldUnique = migIndexExists($table, 'uq_email_token_pending_email');
    $hasNewUnique = migIndexExists($table, 'uq_email_token_active_pending_email');
    $hasPendingIdx = migIndexExists($table, 'idx_email_token_pending_email');

    echo sprintf(
        "  Current schema: active_pending_email=%s, uq_email_token_pending_email=%s, uq_email_token_active_pending_email=%s, idx_email_token_pending_email=%s\n",
        $hasActiveCol ? 'yes' : 'no',
        $hasOldUnique ? 'yes' : 'no',
        $hasNewUnique ? 'yes' : 'no',
        $hasPendingIdx ? 'yes' : 'no',
    );

    if ($rollback) {
        $dups = Database::fetchAll(
            "SELECT LOWER(TRIM(pending_email)) AS norm_email, COUNT(*) AS cnt
             FROM {$qTable}
             GROUP BY LOWER(TRIM(pending_email))
             HAVING cnt > 1",
        );
        if ($dups !== []) {
            echo "  [abort] Cannot restore uq_email_token_pending_email because historical duplicate pending_email rows exist:\n";
            foreach ($dups as $dup) {
                echo '    - ' . $dup['norm_email'] . ' (' . $dup['cnt'] . " rows)\n";
            }
            $exitCode = 2;
            continue;
        }
        if ($hasNewUnique) {
            echo "  [plan] DROP INDEX uq_email_token_active_pending_email ON {$table}\n";
            Database::execute("ALTER TABLE {$qTable} DROP INDEX `uq_email_token_active_pending_email`");
        }
        if ($hasPendingIdx) {
            echo "  [plan] DROP INDEX idx_email_token_pending_email ON {$table}\n";
            Database::execute("ALTER TABLE {$qTable} DROP INDEX `idx_email_token_pending_email`");
        }
        if (!$hasOldUnique) {
            echo "  [plan] ADD UNIQUE KEY uq_email_token_pending_email (pending_email) ON {$table}\n";
            Database::execute("ALTER TABLE {$qTable} ADD UNIQUE KEY `uq_email_token_pending_email` (`pending_email`)");
        }
        if ($hasActiveCol) {
            echo "  [plan] DROP COLUMN active_pending_email ON {$table}\n";
            Database::execute("ALTER TABLE {$qTable} DROP COLUMN `active_pending_email`");
        }
        echo "  [ok] Rollback completed for {$table}.\n\n";
        continue;
    }

    // 1. Pre-flight check: detect genuinely conflicting active email_change rows.
    $activeConflicts = Database::fetchAll(
        "SELECT LOWER(TRIM(pending_email)) AS norm_email,
                COUNT(*) AS cnt,
                GROUP_CONCAT(CONCAT('id=', id, ':user=', user_id) ORDER BY id ASC SEPARATOR ', ') AS rows_info
         FROM {$qTable}
         WHERE token_type = 'email_change' AND used_at IS NULL AND expires_at > NOW()
         GROUP BY LOWER(TRIM(pending_email))
         HAVING cnt > 1",
    );
    if ($activeConflicts !== []) {
        echo "  [conflict] Duplicate active non-expired email_change reservations detected; aborting without data loss:\n";
        foreach ($activeConflicts as $conflict) {
            echo '    - ' . $conflict['norm_email'] . ': ' . $conflict['rows_info'] . "\n";
        }
        $exitCode = 2;
        continue;
    }

    $expiredOpen = (int) (Database::fetchOne(
        "SELECT COUNT(*) AS cnt FROM {$qTable}
         WHERE token_type = 'email_change' AND used_at IS NULL AND expires_at <= NOW()",
    )['cnt'] ?? 0);
    $activeCount = (int) (Database::fetchOne(
        "SELECT COUNT(*) AS cnt FROM {$qTable}
         WHERE token_type = 'email_change' AND used_at IS NULL AND expires_at > NOW()",
    )['cnt'] ?? 0);
    echo "  Rows: active_email_change={$activeCount}, expired_unclosed={$expiredOpen}\n";

    if ($dryRun) {
        if (!$hasActiveCol) {
            echo "  [dry-run] Would ADD COLUMN active_pending_email VARCHAR(190) NULL AFTER pending_email\n";
        }
        echo "  [dry-run] Would mark {$expiredOpen} expired unclosed row(s) used_at = NOW(), active_pending_email = NULL\n";
        echo "  [dry-run] Would set active_pending_email = LOWER(TRIM(pending_email)) for {$activeCount} active email_change row(s)\n";
        if ($hasOldUnique) {
            echo "  [dry-run] Would DROP INDEX uq_email_token_pending_email\n";
        }
        if (!$hasPendingIdx) {
            echo "  [dry-run] Would ADD KEY idx_email_token_pending_email (pending_email)\n";
        }
        if (!$hasNewUnique) {
            echo "  [dry-run] Would ADD UNIQUE KEY uq_email_token_active_pending_email (active_pending_email)\n";
        }
        echo "\n";
        continue;
    }

    if (!$hasActiveCol) {
        Database::execute(
            "ALTER TABLE {$qTable} ADD COLUMN `active_pending_email` VARCHAR(190) NULL AFTER `pending_email`",
        );
        echo "  [ok] Added column active_pending_email.\n";
    } else {
        echo "  [skip] Column active_pending_email already exists.\n";
    }

    Database::transaction(static function () use ($qTable): void {
        Database::execute(
            "UPDATE {$qTable}
             SET used_at = COALESCE(used_at, NOW()), active_pending_email = NULL
             WHERE token_type <> 'email_change' OR used_at IS NOT NULL OR expires_at <= NOW()",
        );

        Database::execute(
            "UPDATE {$qTable}
             SET active_pending_email = LOWER(TRIM(pending_email))
             WHERE token_type = 'email_change' AND used_at IS NULL AND expires_at > NOW()",
        );
    });
    echo "  [ok] Normalized active_pending_email backfill and released expired reservations.\n";

    if ($hasOldUnique) {
        Database::execute("ALTER TABLE {$qTable} DROP INDEX `uq_email_token_pending_email`");
        echo "  [ok] Dropped permanent unique index uq_email_token_pending_email.\n";
    } else {
        echo "  [skip] uq_email_token_pending_email already absent.\n";
    }

    if (!$hasPendingIdx) {
        Database::execute("ALTER TABLE {$qTable} ADD KEY `idx_email_token_pending_email` (`pending_email`)");
        echo "  [ok] Added non-unique index idx_email_token_pending_email.\n";
    } else {
        echo "  [skip] idx_email_token_pending_email already exists.\n";
    }

    if (!$hasNewUnique) {
        Database::execute(
            "ALTER TABLE {$qTable} ADD UNIQUE KEY `uq_email_token_active_pending_email` (`active_pending_email`)",
        );
        echo "  [ok] Added active-reservation unique index uq_email_token_active_pending_email.\n";
    } else {
        echo "  [skip] uq_email_token_active_pending_email already exists.\n";
    }

    $verify = Database::fetchOne(
        "SELECT COUNT(*) AS total,
                SUM(CASE WHEN active_pending_email IS NOT NULL THEN 1 ELSE 0 END) AS active_reserved
         FROM {$qTable}",
    );
    echo '  [verify] total_rows=' . (int) ($verify['total'] ?? 0)
        . ', active_reserved=' . (int) ($verify['active_reserved'] ?? 0) . "\n\n";
}

exit($exitCode);

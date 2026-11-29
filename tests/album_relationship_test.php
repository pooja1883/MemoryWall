<?php
declare(strict_types=1);

/**
 * Database relationship test for albums & event_photo_associations composite FK:
 * - Creating an album for an event
 * - Associating a photo with an album from the same event
 * - Rejecting an album from another event (server-side check & composite FK constraint)
 * - Deleting an album transactionally and setting album_id to NULL
 * - Confirming event_id and photo associations remain intact
 *
 * Requires a live MySQL database configured in config/db.local.php with database/schema.sql applied.
 * Run via CLI (`php tests/album_relationship_test.php`) or browser.
 */

require_once __DIR__ . '/../includes/test_guard.php';
mw_require_test_environment();
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');

$failures = [];

function mw_alb_assert(bool $cond, string $label, array &$failures): void
{
    if (!$cond) {
        $failures[] = $label;
    }
}

try {
    $pdo = mw_get_pdo();
} catch (Throwable $e) {
    http_response_code(500);
    echo "MemoryWall Album Relationship Test: SKIPPED / UNAVAILABLE (no live MySQL connection)
";
    echo "Reason: " . $e->getMessage() . "
";
    exit(1);
}

$suffix = bin2hex(random_bytes(6));
$visitorId = null;
$eventAId = null;
$eventBId = null;
$photoId = null;

try {
    $pdo->beginTransaction();

    // Create test visitor
    $vStmt = $pdo->prepare('INSERT INTO visitors (username, display_name, password_hash) VALUES (:u, :d, :p)');
    $vStmt->execute([
        ':u' => 'test_alb_' . $suffix,
        ':d' => 'Album Test Visitor',
        ':p' => password_hash('TestPass123!', PASSWORD_DEFAULT),
    ]);
    $visitorId = (int) $pdo->lastInsertId();

    // Create Event A and Event B
    $evStmt = $pdo->prepare(
        "INSERT INTO events (title, status, qr_token_hash, slideshow_token_hash) VALUES (:t, 'active', :q, :s)"
    );
    $evStmt->execute([
        ':t' => 'Album Test Event A ' . $suffix,
        ':q' => mw_sha256_hex(mw_generate_random_token()),
        ':s' => mw_sha256_hex(mw_generate_random_token()),
    ]);
    $eventAId = (int) $pdo->lastInsertId();

    $evStmt->execute([
        ':t' => 'Album Test Event B ' . $suffix,
        ':q' => mw_sha256_hex(mw_generate_random_token()),
        ':s' => mw_sha256_hex(mw_generate_random_token()),
    ]);
    $eventBId = (int) $pdo->lastInsertId();

    // Create Album A1 for Event A and Album B1 for Event B
    $albStmt = $pdo->prepare('INSERT INTO albums (event_id, title) VALUES (:eid, :title)');
    $albStmt->execute([':eid' => $eventAId, ':title' => 'Album A1']);
    $albumA1Id = (int) $pdo->lastInsertId();

    $albStmt->execute([':eid' => $eventBId, ':title' => 'Album B1']);
    $albumB1Id = (int) $pdo->lastInsertId();

    // Create Photo owned by visitor
    $pStmt = $pdo->prepare(
        'INSERT INTO photos (visitor_id, storage_key, mime_type, file_size_bytes) VALUES (:vid, :sk, :mt, :sz)'
    );
    $pStmt->execute([
        ':vid' => $visitorId,
        ':sk' => 'test_' . $suffix . '.jpg',
        ':mt' => 'image/jpeg',
        ':sz' => 1024,
    ]);
    $photoId = (int) $pdo->lastInsertId();

    // 1. Server-side ownership check: same event succeeds, cross-event fails
    mw_alb_assert(
        mw_validate_album_event_ownership($pdo, $eventAId, $albumA1Id) === true,
        'Server-side validation accepts album belonging to the same event',
        $failures
    );
    mw_alb_assert(
        mw_validate_album_event_ownership($pdo, $eventAId, $albumB1Id) === false,
        'Server-side validation rejects album belonging to another event',
        $failures
    );

    // 2. Associate photo with Event A and Album A1 (same event)
    $epaStmt = $pdo->prepare(
        "INSERT INTO event_photo_associations (event_id, photo_id, album_id, consent_status, moderation_status, consented_at, eligible_at)
         VALUES (:eid, :pid, :aid, 'granted', 'active', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
    );
    $epaStmt->execute([
        ':eid' => $eventAId,
        ':pid' => $photoId,
        ':aid' => $albumA1Id,
    ]);
    $assocId = (int) $pdo->lastInsertId();

    // 3. Composite FK must reject cross-event album association (Event A association -> Album B1)
    $crossFkRejected = false;
    try {
        $pdo->exec('SAVEPOINT sp_cross_fk');
        $badUpd = $pdo->prepare('UPDATE event_photo_associations SET album_id = :bad_aid WHERE id = :id');
        $badUpd->execute([':bad_aid' => $albumB1Id, ':id' => $assocId]);
        $pdo->exec('RELEASE SAVEPOINT sp_cross_fk');
    } catch (PDOException $fkErr) {
        $crossFkRejected = true;
        $pdo->exec('ROLLBACK TO SAVEPOINT sp_cross_fk');
        $pdo->exec('RELEASE SAVEPOINT sp_cross_fk');
    }
    mw_alb_assert($crossFkRejected, 'Composite FK rejects cross-event album_id update at DB level', $failures);

    // 4. Deleting Album A1 transactionally sets album_id = NULL while preserving event_id and photo association
    $deleted = mw_delete_album_safely($pdo, $eventAId, $albumA1Id);
    mw_alb_assert($deleted === true, 'mw_delete_album_safely deletes album cleanly', $failures);

    $chkAssoc = $pdo->prepare('SELECT id, event_id, photo_id, album_id FROM event_photo_associations WHERE id = :id LIMIT 1');
    $chkAssoc->execute([':id' => $assocId]);
    $assocAfter = $chkAssoc->fetch();
    mw_alb_assert(
        is_array($assocAfter)
            && (int) $assocAfter['event_id'] === $eventAId
            && (int) $assocAfter['photo_id'] === $photoId
            && $assocAfter['album_id'] === null,
        'Deleting album sets album_id to NULL while keeping event_id and photo association intact',
        $failures
    );

    // Roll back test data so the DB remains clean
    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $failures[] = 'Unexpected exception during test: ' . $e->getMessage();
}

if (empty($failures)) {
    echo "MemoryWall Album & Composite FK Relationship Test: PASSED
";
} else {
    http_response_code(500);
    echo "MemoryWall Album & Composite FK Relationship Test: FAILED
";
    foreach ($failures as $f) {
        echo " - {$f}
";
    }
}

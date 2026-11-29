<?php
declare(strict_types=1);

require_once __DIR__ . '/storage.php';

/**
 * Checks whether an event-photo association + photo row is currently eligible for slideshow display.
 *
 * @param array<string, mixed> $row
 */
function mw_is_association_eligible(array $row): bool
{
    return ($row['consent_status'] ?? '') === 'granted'
        && ($row['moderation_status'] ?? '') === 'active'
        && ($row['deletion_status'] ?? 'none') === 'none'
        && !empty($row['eligible_at']);
}

/**
 * Returns a human-readable eligibility status label for admin/visitor UIs.
 *
 * @param array<string, mixed> $row
 */
function mw_describe_association_eligibility(array $row): string
{
    $delStatus = (string) ($row['deletion_status'] ?? 'none');
    if ($delStatus === 'deleted') {
        return 'Ineligible (Globally Deleted)';
    }
    if ($delStatus === 'pending') {
        return 'Hidden Globally (Deletion Request Pending)';
    }
    if (($row['moderation_status'] ?? '') === 'removed') {
        return 'Ineligible (Removed by Admin)';
    }
    if (($row['consent_status'] ?? '') !== 'granted') {
        return 'Ineligible (Consent Withdrawn)';
    }
    if (empty($row['eligible_at'])) {
        return 'Ineligible (Missing eligible_at)';
    }

    return 'Eligible for Slideshow';
}

/**
 * Appends an audit entry to `photo_action_logs` for a given association ID.
 */
function mw_log_photo_action(PDO $pdo, int $associationId, string $actorType, string $actionType): void
{
    if (!in_array($actorType, ['visitor', 'admin', 'system'], true)) {
        throw new InvalidArgumentException('Invalid photo action actor_type.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO photo_action_logs (event_photo_association_id, actor_type, action_type)
         VALUES (:epa_id, :actor_type, :action_type)'
    );
    $stmt->execute([
        ':epa_id' => $associationId,
        ':actor_type' => $actorType,
        ':action_type' => substr(trim($actionType), 0, 64),
    ]);
}

/**
 * Moderates an event-photo association (`remove` or `restore`) inside a transaction
 * and logs the action in `photo_action_logs`. Never overrides withdrawn consent on restore.
 *
 * @return array{ok: bool, message: string, event_id?: int}
 */
function mw_admin_moderate_association(PDO $pdo, int $associationId, string $action): array
{
    if (!in_array($action, ['remove', 'restore'], true)) {
        return ['ok' => false, 'message' => 'Invalid moderation action.'];
    }

    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT epa.id, epa.event_id, epa.consent_status, epa.moderation_status, p.deletion_status
             FROM event_photo_associations epa
             INNER JOIN photos p ON p.id = epa.photo_id
             WHERE epa.id = :id
             LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([':id' => $associationId]);
        $row = $stmt->fetch();

        if (!is_array($row)) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'Photo association not found.'];
        }

        $eventId = (int) $row['event_id'];
        if ((string) $row['deletion_status'] === 'deleted') {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'This photo has been globally deleted and cannot be restored.', 'event_id' => $eventId];
        }

        if ($action === 'remove') {
            $upd = $pdo->prepare(
                "UPDATE event_photo_associations
                 SET moderation_status = 'removed',
                     eligible_at = NULL
                 WHERE id = :id"
            );
            $upd->execute([':id' => $associationId]);
            mw_log_photo_action($pdo, $associationId, 'admin', 'admin_removed');
            $msg = 'Photo removed from this event slideshow.';
        } else {
            // Never grant or override withdrawn consent when restoring admin moderation status
            if ((string) $row['consent_status'] === 'granted') {
                $upd = $pdo->prepare(
                    "UPDATE event_photo_associations
                     SET moderation_status = 'active',
                         eligible_at = COALESCE(eligible_at, UTC_TIMESTAMP(6))
                     WHERE id = :id"
                );
            } else {
                $upd = $pdo->prepare(
                    "UPDATE event_photo_associations
                     SET moderation_status = 'active'
                     WHERE id = :id"
                );
            }
            $upd->execute([':id' => $associationId]);
            mw_log_photo_action($pdo, $associationId, 'admin', 'admin_restored');
            $msg = (string) $row['consent_status'] === 'granted'
                ? 'Photo moderation status restored to active.'
                : 'Admin removal cleared; photo remains ineligible until the visitor grants consent.';
        }

        if ($startedTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'message' => $msg, 'event_id' => $eventId];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Allows the owning visitor to withdraw or re-grant consent for a specific event association.
 *
 * @return array{ok: bool, message: string}
 */
function mw_visitor_set_consent(PDO $pdo, int $visitorId, int $associationId, bool $grant): array
{
    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT epa.id, epa.event_id, epa.moderation_status, p.visitor_id, p.deletion_status, e.status AS event_status
             FROM event_photo_associations epa
             INNER JOIN photos p ON p.id = epa.photo_id
             INNER JOIN events e ON e.id = epa.event_id
             WHERE epa.id = :id
             LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([':id' => $associationId]);
        $row = $stmt->fetch();

        if (!is_array($row) || (int) $row['visitor_id'] !== $visitorId) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'Photo association not found for your account.'];
        }

        if ((string) $row['deletion_status'] === 'deleted') {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'This photo has been deleted and cannot be updated.'];
        }

        if ($grant) {
            if ((string) $row['event_status'] !== 'active') {
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['ok' => false, 'message' => 'Consent can only be granted while the event is active.'];
            }

            if ((string) $row['moderation_status'] === 'active') {
                $upd = $pdo->prepare(
                    "UPDATE event_photo_associations
                     SET consent_status = 'granted',
                         withdrawn_at = NULL,
                         consented_at = UTC_TIMESTAMP(6),
                         eligible_at = UTC_TIMESTAMP(6)
                     WHERE id = :id"
                );
            } else {
                // Preserve admin removal (`moderation_status = 'removed'`) without restoring eligibility
                $upd = $pdo->prepare(
                    "UPDATE event_photo_associations
                     SET consent_status = 'granted',
                         withdrawn_at = NULL,
                         consented_at = UTC_TIMESTAMP(6)
                     WHERE id = :id"
                );
            }
            $upd->execute([':id' => $associationId]);
            mw_log_photo_action($pdo, $associationId, 'visitor', 'consent_granted');
            $msg = 'Event consent granted.';
        } else {
            $upd = $pdo->prepare(
                "UPDATE event_photo_associations
                 SET consent_status = 'withdrawn',
                     withdrawn_at = UTC_TIMESTAMP(6),
                     eligible_at = NULL
                 WHERE id = :id"
            );
            $upd->execute([':id' => $associationId]);
            mw_log_photo_action($pdo, $associationId, 'visitor', 'consent_withdrawn');
            $msg = 'Event consent withdrawn. This photo is no longer eligible for this event.';
        }

        if ($startedTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'message' => $msg];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Reuses a visitor-owned photo into another active event with fresh explicit consent.
 *
 * @return array{ok: bool, message: string, association_id?: int}
 */
function mw_visitor_reuse_photo_in_event(PDO $pdo, int $visitorId, int $photoId, int $targetEventId): array
{
    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        $pStmt = $pdo->prepare('SELECT id, visitor_id, deletion_status FROM photos WHERE id = :pid LIMIT 1 FOR UPDATE');
        $pStmt->execute([':pid' => $photoId]);
        $pRow = $pStmt->fetch();
        if (!is_array($pRow) || (int) $pRow['visitor_id'] !== $visitorId) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'Photo not found for your account.'];
        }
        if ((string) $pRow['deletion_status'] !== 'none') {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'Photos with a pending or approved deletion request cannot be reused.'];
        }

        $eStmt = $pdo->prepare('SELECT id, status FROM events WHERE id = :eid LIMIT 1 FOR UPDATE');
        $eStmt->execute([':eid' => $targetEventId]);
        $eRow = $eStmt->fetch();
        if (!is_array($eRow) || (string) $eRow['status'] !== 'active') {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'Target event is not active.'];
        }

        $chkAssoc = $pdo->prepare(
            'SELECT id, moderation_status FROM event_photo_associations WHERE event_id = :eid AND photo_id = :pid LIMIT 1 FOR UPDATE'
        );
        $chkAssoc->execute([':eid' => $targetEventId, ':pid' => $photoId]);
        $existingAssoc = $chkAssoc->fetch();

        if (is_array($existingAssoc)) {
            $assocId = (int) $existingAssoc['id'];
            if ((string) $existingAssoc['moderation_status'] === 'removed') {
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['ok' => false, 'message' => 'This photo was removed by an admin for that event and cannot be re-added.'];
            }
            $upd = $pdo->prepare(
                "UPDATE event_photo_associations
                 SET consent_status = 'granted',
                     withdrawn_at = NULL,
                     consented_at = UTC_TIMESTAMP(6),
                     eligible_at = UTC_TIMESTAMP(6)
                 WHERE id = :id"
            );
            $upd->execute([':id' => $assocId]);
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO event_photo_associations
                   (event_id, photo_id, consent_status, moderation_status, consented_at, withdrawn_at, eligible_at)
                 VALUES
                   (:eid, :pid, 'granted', 'active', UTC_TIMESTAMP(6), NULL, UTC_TIMESTAMP(6))"
            );
            $ins->execute([':eid' => $targetEventId, ':pid' => $photoId]);
            $assocId = (int) $pdo->lastInsertId();
        }

        mw_log_photo_action($pdo, $assocId, 'visitor', 'photo_reused_with_consent');

        if ($startedTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'message' => 'Photo reused in the selected event with fresh consent.', 'association_id' => $assocId];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Submits a global deletion request for a visitor-owned photo.
 * Immediately marks `photos.deletion_status = 'pending'` (hiding it from all slideshows).
 *
 * @return array{ok: bool, message: string}
 */
function mw_visitor_request_photo_deletion(PDO $pdo, int $visitorId, int $photoId): array
{
    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    try {
        $pStmt = $pdo->prepare('SELECT id, visitor_id, deletion_status FROM photos WHERE id = :pid LIMIT 1 FOR UPDATE');
        $pStmt->execute([':pid' => $photoId]);
        $pRow = $pStmt->fetch();

        if (!is_array($pRow) || (int) $pRow['visitor_id'] !== $visitorId) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'Photo not found for your account.'];
        }

        $curStatus = (string) $pRow['deletion_status'];
        if ($curStatus === 'deleted') {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'This photo has already been deleted.'];
        }
        if ($curStatus === 'pending') {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'A deletion request for this photo is already pending review.'];
        }

        $upd = $pdo->prepare(
            "UPDATE photos
             SET deletion_status = 'pending',
                 deletion_requested_at = UTC_TIMESTAMP(6)
             WHERE id = :pid"
        );
        $upd->execute([':pid' => $photoId]);

        $assocStmt = $pdo->prepare('SELECT id FROM event_photo_associations WHERE photo_id = :pid FOR UPDATE');
        $assocStmt->execute([':pid' => $photoId]);
        foreach ($assocStmt->fetchAll(PDO::FETCH_COLUMN) as $assocId) {
            mw_log_photo_action($pdo, (int) $assocId, 'visitor', 'deletion_requested');
        }

        if ($startedTx) {
            $pdo->commit();
        }
        return ['ok' => true, 'message' => 'Deletion request submitted. This photo is now hidden from all slideshows while pending review.'];
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Handles an admin decision (`approve` or `reject`) on a pending global photo deletion request.
 * - Preserves `event_photo_associations` consent/moderation history intact.
 * - On `reject`, restores `photos.deletion_status = 'none'` without re-granting withdrawn consent or undoing admin removal.
 * - On `approve`, verifies no active upload lease exists, marks `photos.deletion_status = 'deleted'` and
 *   `upload_request_items.state = 'deleted'`, preserves audit history, commits DB first, and safely deletes
 *   the physical file only when no non-deleted `photos` row references the `storage_key`.
 *
 * @return array{ok: bool, message: string, physical_deleted?: bool}
 */
function mw_admin_handle_deletion_request(PDO $pdo, int $photoId, string $decision): array
{
    if (!in_array($decision, ['approve', 'reject'], true)) {
        return ['ok' => false, 'message' => 'Invalid deletion decision.'];
    }

    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }

    $shouldDeletePhysical = false;
    $storageKeyToDelete = '';

    try {
        $pStmt = $pdo->prepare(
            'SELECT id, storage_key, deletion_status FROM photos WHERE id = :pid LIMIT 1 FOR UPDATE'
        );
        $pStmt->execute([':pid' => $photoId]);
        $pRow = $pStmt->fetch();

        if (!is_array($pRow)) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'Photo record not found.'];
        }

        if ((string) $pRow['deletion_status'] !== 'pending') {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'Only pending deletion requests can be approved or rejected.'];
        }

        $assocStmt = $pdo->prepare('SELECT id FROM event_photo_associations WHERE photo_id = :pid FOR UPDATE');
        $assocStmt->execute([':pid' => $photoId]);
        $assocIds = $assocStmt->fetchAll(PDO::FETCH_COLUMN);

        if ($decision === 'reject') {
            $upd = $pdo->prepare(
                "UPDATE photos
                 SET deletion_status = 'none',
                     deletion_requested_at = NULL
                 WHERE id = :pid"
            );
            $upd->execute([':pid' => $photoId]);

            foreach ($assocIds as $aid) {
                mw_log_photo_action($pdo, (int) $aid, 'admin', 'deletion_rejected');
            }

            if ($startedTx) {
                $pdo->commit();
            }
            return [
                'ok' => true,
                'message' => 'Deletion request rejected. Previous consent and moderation states were preserved.',
                'physical_deleted' => false,
            ];
        }

        // Approve deletion: verify no active unexpired upload lease references this photo
        $leaseStmt = $pdo->prepare(
            "SELECT id
             FROM upload_request_items
             WHERE photo_id = :pid
               AND state = 'in_progress'
               AND lease_expires_at IS NOT NULL
               AND lease_expires_at > UTC_TIMESTAMP(6)
             LIMIT 1 FOR UPDATE"
        );
        $leaseStmt->execute([':pid' => $photoId]);
        if ($leaseStmt->fetch() !== false) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'message' => 'An active upload lease still references this photo. Please wait briefly and try again.'];
        }

        $updPhoto = $pdo->prepare(
            "UPDATE photos
             SET deletion_status = 'deleted',
                 deleted_at = UTC_TIMESTAMP(6)
             WHERE id = :pid"
        );
        $updPhoto->execute([':pid' => $photoId]);

        // Tombstone any matching upload_request_items (`deleted` is in enum) so retries cannot recreate
        $updItems = $pdo->prepare(
            "UPDATE upload_request_items
             SET state = 'deleted',
                 lease_token_hash = NULL,
                 lease_expires_at = NULL,
                 lease_heartbeat_at = NULL
             WHERE photo_id = :pid
               AND state <> 'deleted'"
        );
        $updItems->execute([':pid' => $photoId]);

        foreach ($assocIds as $aid) {
            mw_log_photo_action($pdo, (int) $aid, 'admin', 'deletion_approved');
        }

        $storageKey = (string) $pRow['storage_key'];
        $refStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM photos WHERE storage_key = :sk AND id <> :pid AND deletion_status <> 'deleted'"
        );
        $refStmt->execute([
            ':sk' => $storageKey,
            ':pid' => $photoId,
        ]);
        $otherActiveRefs = (int) $refStmt->fetchColumn();

        if ($otherActiveRefs === 0 && $storageKey !== '') {
            $shouldDeletePhysical = true;
            $storageKeyToDelete = $storageKey;
        }

        if ($startedTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // Physical file deletion happens only after DB commit and when reference checks allow it
    $physicalDeleted = false;
    if ($shouldDeletePhysical) {
        try {
            $fullPath = mw_resolve_private_file_path('photos', $storageKeyToDelete);
            $osPath = str_replace('/', DIRECTORY_SEPARATOR, $fullPath);
            if (is_file($osPath)) {
                $physicalDeleted = @unlink($osPath);
            }
        } catch (Throwable $fileErr) {
            error_log('[MemoryWall Deletion] Safe physical unlink failed for photo ID ' . $photoId);
        }
    }

    return [
        'ok' => true,
        'message' => $physicalDeleted
            ? 'Deletion request approved, audit history preserved, and private photo file deleted.'
            : 'Deletion request approved and photo hidden globally (audit history preserved).',
        'physical_deleted' => $physicalDeleted,
    ];
}

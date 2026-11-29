<?php
declare(strict_types=1);

/**
 * Slideshow queue derivation and AJAX polling diff helpers.
 * Derives the eligible queue directly from `event_photo_associations` + `photos` + `visitors`
 * without a separate persistent slideshow queue table.
 */

const MW_DEFAULT_SLIDE_DURATION_FALLBACK = 10;

/**
 * Loads event metadata and slide duration settings for a given event ID.
 *
 * @return array{id: int, title: string, status: string, slideshow_token_hash: string, slide_duration_seconds: int}|null
 */
function mw_get_event_slideshow_config(PDO $pdo, int $eventId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT e.id, e.title, e.status, e.slideshow_token_hash,
                COALESCE(s.slide_duration_seconds, :def_dur) AS slide_duration_seconds
         FROM events e
         LEFT JOIN slideshow_settings s ON s.event_id = e.id
         WHERE e.id = :id
         LIMIT 1'
    );
    $stmt->execute([
        ':def_dur' => MW_DEFAULT_SLIDE_DURATION_FALLBACK,
        ':id' => $eventId,
    ]);
    $row = $stmt->fetch();
    if (!is_array($row)) {
        return null;
    }

    $dur = (int) $row['slide_duration_seconds'];
    if ($dur < 1 || $dur > 3600) {
        $dur = MW_DEFAULT_SLIDE_DURATION_FALLBACK;
    }

    return [
        'id' => (int) $row['id'],
        'title' => (string) $row['title'],
        'status' => (string) $row['status'],
        'slideshow_token_hash' => (string) $row['slideshow_token_hash'],
        'slide_duration_seconds' => $dur,
    ];
}

/**
 * Queries currently eligible slideshow items strictly for one event,
 * ordered newest-first by `eligible_at DESC, association_id DESC`.
 * Globally excludes any photo with `deletion_status <> 'none'` (`pending` or `deleted`).
 *
 * @return array<int, array{association_id: int, photo_id: int, eligible_at: string, visitor_display_name: string, mime_type: string}>
 */
function mw_get_eligible_slideshow_items(PDO $pdo, int $eventId): array
{
    $stmt = $pdo->prepare(
        "SELECT
           epa.id AS association_id,
           epa.photo_id,
           epa.eligible_at,
           v.display_name AS visitor_display_name,
           p.mime_type
         FROM event_photo_associations epa
         INNER JOIN photos p ON p.id = epa.photo_id
         INNER JOIN visitors v ON v.id = p.visitor_id
         WHERE epa.event_id = :event_id
           AND epa.consent_status = 'granted'
           AND epa.moderation_status = 'active'
           AND epa.eligible_at IS NOT NULL
           AND p.deletion_status = 'none'
         ORDER BY epa.eligible_at DESC, epa.id DESC"
    );
    $stmt->execute([':event_id' => $eventId]);
    $rows = $stmt->fetchAll();

    $items = [];
    if (is_array($rows)) {
        foreach ($rows as $r) {
            $items[] = [
                'association_id' => (int) $r['association_id'],
                'photo_id' => (int) $r['photo_id'],
                'eligible_at' => (string) $r['eligible_at'],
                'visitor_display_name' => (string) $r['visitor_display_name'],
                'mime_type' => (string) $r['mime_type'],
            ];
        }
    }

    return $items;
}

/**
 * Computes newly eligible items (ordered `eligible_at DESC, association_id DESC`)
 * and newly ineligible association IDs relative to the client's known association IDs.
 *
 * @param array<int, array{association_id: int, photo_id: int, eligible_at: string, visitor_display_name: string, mime_type: string}> $eligibleRows
 * @param int[] $knownAssociationIds
 * @return array{
 *   newly_eligible: array<int, array{association_id: int, photo_id: int, eligible_at: string, visitor_display_name: string, mime_type: string}>,
 *   newly_ineligible_ids: int[],
 *   eligible_order: array<int, array{association_id: int, photo_id: int, eligible_at: string, visitor_display_name: string, mime_type: string}>
 * }
 */
function mw_compute_slideshow_poll_diff(array $eligibleRows, array $knownAssociationIds): array
{
    $knownLookup = [];
    foreach ($knownAssociationIds as $kid) {
        $idInt = (int) $kid;
        if ($idInt > 0) {
            $knownLookup[$idInt] = true;
        }
    }

    $eligibleLookup = [];
    $newlyEligible = [];
    foreach ($eligibleRows as $item) {
        $aid = (int) $item['association_id'];
        $eligibleLookup[$aid] = true;
        if (!isset($knownLookup[$aid])) {
            $newlyEligible[] = $item;
        }
    }

    $newlyIneligibleIds = [];
    foreach (array_keys($knownLookup) as $kid) {
        if (!isset($eligibleLookup[$kid])) {
            $newlyIneligibleIds[] = $kid;
        }
    }

    return [
        'newly_eligible' => $newlyEligible,
        'newly_ineligible_ids' => $newlyIneligibleIds,
        'eligible_order' => $eligibleRows,
    ];
}

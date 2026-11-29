<?php
declare(strict_types=1);

require_once __DIR__ . '/ui_layout.php';

/**
 * Renders the shared admin Visitor Access Link & QR Code panel
 * used after event creation, regeneration, and when reopening an event.
 *
 * @param array{
 *   id?: int,
 *   title?: string,
 *   status?: string,
 *   starts_at_display?: string,
 *   ends_at_display?: string,
 *   slide_duration_seconds?: int,
 *   visitor_qr_link?: string,
 *   slideshow_link?: string,
 *   raw_qr_token?: string,
 *   raw_slideshow_token?: string
 * } $eventData
 * @param array{
 *   banner_heading?: string,
 *   banner_note?: string,
 *   show_banner?: bool,
 *   show_schedule?: bool,
 *   show_raw_qr_token?: bool,
 *   show_slideshow_token?: bool,
 *   fallback_details_url?: string
 * } $options
 */
function mw_render_visitor_access_panel(
    array $eventData,
    ?string $qrSvg,
    string $qrRenderError,
    array $options = []
): string {
    $eventId = (int) ($eventData['id'] ?? 0);
    $title = (string) ($eventData['title'] ?? '');
    $status = (string) ($eventData['status'] ?? '');
    $visitorLink = (string) ($eventData['visitor_qr_link'] ?? '');
    $slideshowLink = (string) ($eventData['slideshow_link'] ?? '');
    $rawQrToken = (string) ($eventData['raw_qr_token'] ?? '');
    $rawSlideshowToken = (string) ($eventData['raw_slideshow_token'] ?? '');

    $bannerHeading = (string) ($options['banner_heading'] ?? 'Event Ready');
    $bannerNote = (string) ($options['banner_note'] ?? '');
    $showBanner = !array_key_exists('show_banner', $options) || !empty($options['show_banner']);
    $showSchedule = !empty($options['show_schedule']);
    $showRawQrToken = !array_key_exists('show_raw_qr_token', $options) || !empty($options['show_raw_qr_token']);
    $showSlideshowToken = !empty($options['show_slideshow_token']) && $rawSlideshowToken !== '';
    $fallbackDetailsUrl = (string) ($options['fallback_details_url'] ?? '');

    $qrDataUri = '';
    $qrUriError = $qrRenderError;
    if ($qrUriError === '' && is_string($qrSvg) && $qrSvg !== '') {
        try {
            $qrDataUri = mw_qr_svg_to_data_uri($qrSvg);
        } catch (Throwable $e) {
            error_log('[MemoryWall QR] Failed converting SVG to data URI.');
            $qrUriError = 'Event was saved, but the QR code image could not be encoded for display. You can still copy the visitor link below.';
        }
    }

    $linkHost = strtolower((string) (parse_url($visitorLink, PHP_URL_HOST) ?? ''));
    $isLoopbackHost = in_array($linkHost, ['localhost', '127.0.0.1', '::1'], true);
    $copyInputId = 'mw-visitor-link-' . $eventId;
    $copyBtnId = 'mw-copy-btn-' . $eventId;
    $copyStatusId = 'mw-copy-status-' . $eventId;

    ob_start();
    ?>
    <section class="mw-card" id="visitor-qr" aria-label="Visitor Access Link and QR Code">
      <?php if ($showBanner): ?>
        <div class="mw-alert mw-alert-success" role="status">
          <?php echo mw_svg_icon('check'); ?>
          <div class="mw-alert-body">
            <strong><?php echo mw_escape($bannerHeading); ?>:</strong>
            <?php echo mw_escape($title); ?>
            (ID #<?php echo $eventId; ?>,
            Status: <strong><?php echo mw_escape($status); ?></strong><?php
            if ($showSchedule && isset($eventData['slide_duration_seconds'])) {
                echo ', Default Slideshow Duration: ' . (int) $eventData['slide_duration_seconds'] . 's';
            }
            ?>).
            <?php if ($showSchedule): ?>
              <div style="margin-top:6px;font-size:0.84rem;">
                Start: <?php echo mw_escape((string) ($eventData['starts_at_display'] ?? 'Not set')); ?>
                &middot; End: <?php echo mw_escape((string) ($eventData['ends_at_display'] ?? 'Not set')); ?>
              </div>
            <?php endif; ?>
            <?php if ($bannerNote !== ''): ?>
              <div style="margin-top:6px;font-size:0.86rem;">
                <?php echo mw_escape($bannerNote); ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php else: ?>
        <h2 class="mw-section-title">Visitor Access Link &amp; QR Code</h2>
      <?php endif; ?>

      <div class="mw-alert mw-alert-info" role="note">
        <?php echo mw_svg_icon('qr'); ?>
        <div class="mw-alert-body">
          <strong>Saved Securely:</strong> This visitor access link and QR code are stored encrypted at rest so you can view the same link and QR code whenever you reopen this event.
          <?php if ($status !== 'active'): ?>
            <div style="margin-top:6px;">
              <strong>Note:</strong> This event is currently <strong><?php echo mw_escape($status); ?></strong>. Visitors will only be able to enter and upload once the event status is set to <strong>Active</strong>.
            </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="mw-token-box">
        <strong style="font-size:0.9rem;">Visitor Access Link</strong>
        <div class="mw-link-row">
          <input
            type="text"
            id="<?php echo mw_escape($copyInputId); ?>"
            class="mw-input"
            value="<?php echo mw_escape($visitorLink); ?>"
            readonly
            aria-label="Visitor Access Link"
            onclick="this.select();"
          >
          <button
            type="button"
            id="<?php echo mw_escape($copyBtnId); ?>"
            class="mw-btn mw-btn-primary mw-btn-sm"
            data-copy-target="<?php echo mw_escape($copyInputId); ?>"
            data-copy-status="<?php echo mw_escape($copyStatusId); ?>"
          >
            <?php echo mw_svg_icon('copy', 'mw-icon-sm'); ?>
            <span>Copy Link</span>
          </button>
          <a href="<?php echo mw_escape($visitorLink); ?>" target="_blank" rel="noopener" class="mw-btn mw-btn-secondary mw-btn-sm">Open Link</a>
        </div>
        <div id="<?php echo mw_escape($copyStatusId); ?>" class="mw-hint" aria-live="polite" style="color:var(--mw-success);font-weight:600;"></div>
        <p style="margin:10px 0 0;font-size:0.86rem;color:var(--mw-muted);">
          <strong>Visitor Instructions:</strong> Share this QR code or link with guests. Visitors can scan the QR code with a phone camera or open the link, sign in or register, and upload photos to this event.
        </p>
        <?php if ($isLoopbackHost): ?>
          <p class="mw-hint">
            <strong>Phone scanning tip:</strong> The current base URL uses <code><?php echo mw_escape($linkHost); ?></code>, which only resolves on this computer. To scan with a phone on the same Wi-Fi, set your computer's LAN IP (e.g. <code>http://192.168.1.x/MemoryWall</code>) in <code>config/app.local.php</code>.
          </p>
        <?php endif; ?>
      </div>

      <?php if ($qrUriError !== ''): ?>
        <div class="mw-alert mw-alert-warning" role="alert" style="margin-top:14px;">
          <?php echo mw_svg_icon('warning'); ?>
          <div class="mw-alert-body">
            <?php echo mw_escape($qrUriError); ?>
            <?php if ($fallbackDetailsUrl !== ''): ?>
              <div style="margin-top:8px;">
                <a href="<?php echo mw_escape($fallbackDetailsUrl); ?>" class="mw-btn mw-btn-secondary mw-btn-sm">Open Event Details</a>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php elseif ($qrDataUri !== ''): ?>
        <div class="mw-qr-box">
          <div style="font-weight:700;font-size:0.95rem;">Scannable Visitor Entry QR Code</div>
          <img
            src="<?php echo mw_escape($qrDataUri); ?>"
            alt="Scannable visitor entry QR code for <?php echo mw_escape($title); ?>"
            width="260"
            height="260"
            style="max-width:100%;height:auto;border:1px solid var(--mw-border);border-radius:10px;"
          >
          <a
            href="<?php echo mw_escape($qrDataUri); ?>"
            download="<?php echo mw_escape('memorywall-event-' . $eventId . '-qr.svg'); ?>"
            class="mw-btn mw-btn-navy mw-btn-sm"
          >
            <?php echo mw_svg_icon('download', 'mw-icon-sm'); ?>
            <span>Download QR</span>
          </a>
        </div>
      <?php endif; ?>

      <?php if ($showRawQrToken && $rawQrToken !== ''): ?>
        <div class="mw-token-box">
          <strong>Raw QR Access Token:</strong><br>
          <code style="font-size:0.84rem;"><?php echo mw_escape($rawQrToken); ?></code>
        </div>
      <?php endif; ?>

      <?php if ($showSlideshowToken): ?>
        <div class="mw-token-box">
          <strong>Raw Slideshow Access Token (Shown Once):</strong><br>
          <code style="font-size:0.84rem;"><?php echo mw_escape($rawSlideshowToken); ?></code>
          <?php if ($slideshowLink !== ''): ?>
            <div style="margin-top:8px;">
              <strong>Live Slideshow Display Link (Shown Once):</strong><br>
              <a href="<?php echo mw_escape($slideshowLink); ?>" target="_blank" rel="noopener"><?php echo mw_escape($slideshowLink); ?></a>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
    <?php
    return (string) ob_get_clean();
}

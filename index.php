<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/ui_layout.php';

if (!empty($_SESSION['mw_visitor_authenticated']) && !empty($_SESSION['mw_visitor_id'])) {
    $visitorId = mw_parse_positive_int($_SESSION['mw_visitor_id']);
    if ($visitorId !== null) {
        header('Location: visitor/dashboard.php');
        exit;
    }
    $_SESSION = [];
}

mw_render_html_head('MemoryWall — Event Photo Sharing & Live Slideshow', '');
?>
<body class="mw-visitor-page mw-visitor-page-centered">
  <main class="mw-visitor-shell">
    <div class="mw-visitor-split">
      <section class="mw-split-aside">
        <div class="mw-card" style="text-align:left;">
          <div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;">
            <span class="mw-brand-dot mw-brand-dot-lg">
              <?php echo mw_svg_icon('camera', 'mw-icon-lg'); ?>
            </span>
            <div>
              <h1 class="mw-page-title" style="margin-bottom:2px;">MemoryWall</h1>
              <div class="mw-muted" style="font-size:0.88rem;">Event Photo Sharing &amp; Live Slideshow</div>
            </div>
          </div>
          <p class="mw-subtitle" style="margin-bottom:0;">
            Sign in or create a visitor account to scan an event QR code, upload photos with event-specific consent, and watch the live display.
          </p>

          <ul class="mw-hero-points">
            <li>
              <?php echo mw_svg_icon('qr', 'mw-icon-sm'); ?>
              <span><strong>Event-specific QR access:</strong> Every event issues its own secure access link and QR code.</span>
            </li>
            <li>
              <?php echo mw_svg_icon('check', 'mw-icon-sm'); ?>
              <span><strong>Fresh consent per event:</strong> Sharing at one event never auto-enables display at another.</span>
            </li>
            <li>
              <?php echo mw_svg_icon('tv', 'mw-icon-sm'); ?>
              <span><strong>Real-time slideshow display:</strong> Consented photos appear live on the venue screen.</span>
            </li>
          </ul>
        </div>
      </section>

      <section class="mw-card">
        <h2 class="mw-section-title">Get Started</h2>
        <p class="mw-subtitle">Choose how you would like to continue.</p>

        <div class="mw-stack">
          <a href="visitor/login.php" class="mw-btn mw-btn-primary mw-btn-block">Visitor Login</a>
          <a href="visitor/register.php" class="mw-btn mw-btn-secondary mw-btn-block">Create Visitor Account</a>
          <a href="admin/login.php" class="mw-btn mw-btn-navy mw-btn-block">Administrator Login</a>
        </div>
      </section>
    </div>
  </main>
</body>
</html>

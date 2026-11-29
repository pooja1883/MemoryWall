# MemoryWall — Final Demonstration Plan & Submission Checklist

## 1. Live Demonstration Sequence (5–7 Minutes)

Prepare two browser profiles (or one desktop browser for **Admin** + **16:9 Slideshow** and one mobile phone/responsive DevTools window for **Visitor**) and at least two test images (one valid PNG/JPG photo and one invalid `.txt` renamed to `.jpg`).

1. **Public Entry & Separate Role Architecture (`index.php`):**
   - Open `MemoryWall`, briefly point out separate **Visitor Login / Register** and **Administrator Login** portals (admin accounts are provisioned only via `bin/provision_admin.php`).
2. **Admin Event Creation & Persistent Encrypted QR (`admin/events.php`, `admin/create_event.php`):**
   - Sign in as Admin -> open **Create Event**, create **Event A** (`Status: Active`, default `10`s slide duration).
   - Point out the generated Visitor Access Link, Scannable SVG QR Code, and one-time Slideshow Link.
   - Leave the page (`Events`) -> reopen `Edit` on Event A -> show that the **exact same QR code and visitor link** reappear automatically without regenerating (stored with AES-256-GCM encryption).
3. **Live Slideshow Setup (`slideshow/index.php`):**
   - Open Event A's slideshow link in a second window (`1280x720` or `1920x1080` fullscreen): confirm `"Waiting for the first photo"`, the `"Up next"` sidebar, and the `"Scan to add your photos"` corner QR card (no admin controls visible).
4. **Visitor QR Entry, Validation & Consent Upload (`visitor/dashboard.php`, `visitor/upload.php`):**
   - Open Event A's QR URL as a Visitor (shows `"Event QR Detected: Event A"` on login/register if signed out -> lands verified at `"You are at Event A"`).
   - Attempt to upload an invalid file -> show rejection; confirm `"Upload and share"` remains disabled until consent is checked; upload a valid photo with event-specific consent checked (`1 -> Choose photo`, `2 -> Consent`, `3 -> Done`).
   - Show the newly consented photo appearing in Event A's slideshow with `"Shared by <Display Name>"` (login `username` remains private).
5. **Non-Interrupting Queue, Consent Withdrawal & Cross-Event Isolation (`visitor/my_photos.php`, `slideshow/poll.php`):**
   - While Photo 1 is actively showing on the slideshow, upload Photo 2 (or re-grant consent) -> point out Photo 2 enters `"Up next"` without interrupting Photo 1 until its 10s timer completes.
   - Create/open Event B -> open **My photos**, point out `"Not shared here"` and `"Consent given at another event does not carry over"`, then share Photo 1 to Event B with fresh consent. Withdraw consent in Event A -> show Photo 1 immediately stops displaying on Event A's slideshow while staying eligible on Event B.
6. **Admin Moderation, Global Deletion Request & Audit Log (`admin/event_photos.php`, `admin/deletion_requests.php`, `admin/action_log.php`):**
   - Submit a deletion request from **My photos** -> show it immediately hides from **all** slideshows (`Hidden – deletion pending`) and appears in **Deletion requests**.
   - Approve the deletion request -> show audit history (`photo_action_logs`) is preserved while private file access returns `404`.
   - Briefly show `/tests/db_connection_test.php` and `/config/db.local.php` returning **HTTP `403 Forbidden`**.

---

## 2. Final Academic Submission Checklist

### Source Code & Repository Hygiene
- [x] Core PHP 8.1+, MySQL/PDO, HTML5, CSS3, vanilla JS implementation (no frameworks or build steps).
- [x] Separate Visitor and Admin authentication (`visitor/*`, `admin/*`, CLI admin provisioning `bin/provision_admin.php`).
- [x] Private uploads stored outside `DOCUMENT_ROOT` and served via controlled PHP endpoints (`visitor/media.php`, `admin/media.php`, `slideshow/media.php`).
- [x] Direct HTTP access blocked (`403`) on `/config/`, `/includes/`, `/database/`, `/bin/`, `/tests/`, `.env*`, `composer.*`, and `*.sql`.
- [x] Zero real credentials, private keys, or user photos tracked in Git (`git ls-files` verified).
- [x] Public GitHub repository accessible without login (`https://github.com/ChiragPatelK/temp1`).

### Documentation & Testing Evidence
- [x] `README.md` with setup, prerequisites, DB import, config, and CLI test commands.
- [x] `ASSUMPTIONS.md` with runtime assumptions, scope boundaries, and design rationale.
- [x] `ARCHITECTURE.md` with Mermaid system/ER diagrams and all core workflows.
- [x] `AI_LOG.md` with real session prompts, mistakes identified, and verified corrections.
- [x] `.env.example` and `.gitignore` verified complete and secret-free.
- [x] `docs/MANUAL_TESTING.md` updated with all 9 automated test suites passing locally and remaining manual device checks clearly distinguished.
- [x] `deploy/apache-memorywall.conf.example` and `docs/DEPLOYMENT.md` prepared for Linux VPS Apache + PHP 8.2 + MySQL + HTTPS deployment.

### Live Production Deployment & Physical Device Sign-Off (Pending Host/Device Access)
- [ ] Deploy code and import `database/schema.sql` on target Linux VPS / production server (`docs/DEPLOYMENT.md`).
- [ ] Enable HTTPS TLS (`https://...`), production environment variables (`MEMORYWALL_APP_ENV=production`), and `Secure` cookies on live domain.
- [ ] Execute live production E2E verification and confirm `/tests/`, `/config/db.local.php`, and private storage are unreachable over public HTTPS URLs.
- [ ] Complete physical phone QR camera scan (`MT-01`) and non-Chromium/Smart TV visual check (`MT-02`).

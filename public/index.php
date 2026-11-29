<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

// Content-Security-Policy: only our own scripts and styles, no inline code.
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

Security::start();

/* Server-rendered fallback list for the <noscript> block. Every value that came
   from a user is passed through Http::e() (htmlspecialchars) before it is echoed. */
$fallback = [];
$dbError = false;
try {
    $repo = new OutageRepository(Database::connect());
    [$filters] = Validator::listFilters(['status' => 'active'], [], []);
    $fallback = $repo->list($filters, Security::ownerToken());
} catch (Throwable $e) {
    error_log('[outage-board] index: ' . $e->getMessage());
    $dbError = true;
}
$e = [Http::class, 'e'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="description" content="Report, verify and track power outages by zone, with an update timeline, affected-service checklist and recovery estimates.">
  <meta name="csrf-token" content="<?= Http::e(Security::csrfToken()) ?>">
  <title>Power Outage Update Board</title>
  <link rel="stylesheet" href="css/styles.css">
</head>
<body>
  <a class="skip-link" href="#board">Skip to outage reports</a>

  <header class="site-header">
    <div class="wrap header-inner">
      <div>
        <h1>Power Outage Update Board</h1>
        <p class="tagline">Report an outage in your zone, confirm what neighbours see, and follow recovery updates.</p>
      </div>
      <div class="header-tools">
        <p class="clock"><span class="visually-hidden">Current time: </span><time id="clock" datetime="">--</time></p>
        <p id="role-badge" class="role-badge" hidden>Signed in: utility desk</p>
        <button type="button" class="btn btn-ghost btn-header" id="desk-btn">Utility desk sign-in</button>
      </div>
    </div>
  </header>

  <main class="wrap">
    <noscript>
      <section class="noscript-box">
        <h2>Active outages (JavaScript is off)</h2>
        <p>Turn on JavaScript to report outages, confirm them or see timelines. Current active reports:</p>
        <?php if ($dbError): ?>
          <p>The outage database is not available. Run <code>php db/seed.php</code> and reload.</p>
        <?php elseif (!$fallback): ?>
          <p>No active outages.</p>
        <?php else: ?>
          <ul>
            <?php foreach ($fallback as $r): ?>
              <li>
                <strong><?= $e($r['zone_name']) ?></strong>
                (<?= $e($r['status']) ?>) &ndash; <?= $e($r['description']) ?>
                <em>Reported by <?= $e($r['reporter_name']) ?>, started <?= $e($r['started_at']) ?> UTC.</em>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>
    </noscript>

    <section id="summary" aria-labelledby="summary-title">
      <h2 id="summary-title" class="visually-hidden">Situation summary</h2>
      <dl class="stats" aria-busy="true" id="stats">
        <div class="stat"><dt>Active outages</dt><dd id="stat-active">&ndash;</dd></div>
        <div class="stat"><dt>Awaiting verification</dt><dd id="stat-unverified">&ndash;</dd></div>
        <div class="stat"><dt>Avg. restoration time</dt><dd id="stat-avg">&ndash;</dd></div>
        <div class="stat"><dt>Most affected zone</dt><dd id="stat-zone">&ndash;</dd></div>
      </dl>
    </section>

    <div class="layout">
      <section id="board" class="board" aria-labelledby="board-title" tabindex="-1">
        <h2 id="board-title">Outage reports</h2>

        <form id="filter-form" class="filters" role="search" aria-label="Filter outage reports">
          <div class="field">
            <label for="f-search">Search</label>
            <input type="search" id="f-search" name="q" placeholder="Name or description" maxlength="60">
          </div>
          <div class="field">
            <label for="f-zone">Zone</label>
            <select id="f-zone" name="zone"><option value="">All zones</option></select>
          </div>
          <div class="field">
            <label for="f-status">Status</label>
            <select id="f-status" name="status">
              <option value="">All statuses</option>
              <option value="active">Active (not restored)</option>
              <option value="reported">Reported</option>
              <option value="verified">Verified</option>
              <option value="crew">Crew on site</option>
              <option value="restored">Restored</option>
            </select>
          </div>
          <div class="field">
            <label for="f-service">Affected service</label>
            <select id="f-service" name="service"><option value="">Any service</option></select>
          </div>
          <div class="field">
            <label for="f-sort">Sort by</label>
            <select id="f-sort" name="sort">
              <option value="newest">Newest first</option>
              <option value="longest">Longest outage</option>
              <option value="confirmed">Most confirmations</option>
            </select>
          </div>
          <div class="field field-action">
            <button type="reset" class="btn btn-ghost" id="f-reset">Clear filters</button>
          </div>
        </form>

        <p id="result-count" class="result-count" role="status" aria-live="polite"></p>

        <!-- Four mutually exclusive states: loading, error, empty, list -->
        <div id="state-loading" class="loading" role="status" hidden>
          <span class="spinner" aria-hidden="true"></span> Loading outage reports&hellip;
        </div>
        <div id="state-error" class="error-panel" role="alert" hidden>
          <h3>Could not load reports</h3>
          <p id="state-error-text"></p>
          <button type="button" class="btn" id="retry-btn">Try again</button>
        </div>
        <div id="empty-state" class="empty" hidden>
          <h3>No reports match these filters</h3>
          <p>Try clearing a filter, or use the form to report a new outage.</p>
        </div>
        <ul id="outage-list" class="outage-list" aria-label="Outage reports" hidden></ul>
      </section>

      <section id="report" class="report" aria-labelledby="report-title">
        <h2 id="report-title">Report an outage</h2>
        <p class="hint">Fields marked <span aria-hidden="true">*</span><span class="visually-hidden">with an asterisk</span> are required. Times use your device time zone (<span id="tz-name"></span>).</p>

        <form id="report-form" autocomplete="off">
          <div class="field">
            <label for="r-zone">Zone <span aria-hidden="true">*</span></label>
            <select id="r-zone" name="zone" required>
              <option value="">Choose your zone</option>
            </select>
            <p class="field-error" id="err-zone" hidden></p>
          </div>

          <div class="field">
            <label for="r-name">Your name <span aria-hidden="true">*</span></label>
            <input type="text" id="r-name" name="reporter_name" required minlength="2" maxlength="60" autocomplete="name">
            <p class="field-error" id="err-reporter_name" hidden></p>
          </div>

          <div class="field">
            <label for="r-email">Email for updates (optional)</label>
            <input type="email" id="r-email" name="email" maxlength="80" autocomplete="email" placeholder="name@example.com">
            <p class="field-error" id="err-email" hidden></p>
          </div>

          <div class="field">
            <label for="r-started">When did the power go out? <span aria-hidden="true">*</span></label>
            <input type="datetime-local" id="r-started" name="started_at" required>
            <p class="hint" id="r-started-hint">Cannot be in the future.</p>
            <p class="field-error" id="err-started_at" hidden></p>
          </div>

          <fieldset class="field">
            <legend>How widespread is it? <span aria-hidden="true">*</span></legend>
            <label class="choice"><input type="radio" name="severity" value="partial" required> Partial (some buildings)</label>
            <label class="choice"><input type="radio" name="severity" value="full"> Full (whole zone)</label>
            <p class="field-error" id="err-severity" hidden></p>
          </fieldset>

          <fieldset class="field">
            <legend>Affected services (checklist)</legend>
            <div id="service-checks" class="checks"></div>
            <p class="field-error" id="err-services" hidden></p>
          </fieldset>

          <div class="field">
            <label for="r-desc">What are you seeing? <span aria-hidden="true">*</span></label>
            <textarea id="r-desc" name="description" rows="3" required minlength="10" maxlength="280" aria-describedby="r-desc-count"></textarea>
            <p class="hint" id="r-desc-count">0 / 280 characters</p>
            <p class="field-error" id="err-description" hidden></p>
          </div>

          <div id="form-errors" class="form-errors" role="alert" hidden></div>

          <div id="duplicate-notice" class="notice" role="alert" hidden>
            <p id="duplicate-text"></p>
            <div class="notice-actions">
              <button type="button" class="btn" id="dup-confirm">Confirm the existing report</button>
              <button type="button" class="btn btn-ghost" id="dup-new">Submit as a new report</button>
            </div>
          </div>

          <div class="form-actions">
            <button type="submit" class="btn btn-primary" id="submit-btn">Submit report</button>
            <button type="reset" class="btn btn-ghost" id="r-reset">Clear form</button>
            <button type="button" class="btn btn-ghost" id="cancel-edit" hidden>Cancel editing</button>
          </div>
        </form>
      </section>
    </div>
  </main>

  <div id="toast" class="toast" role="status" aria-live="polite" hidden></div>

  <dialog id="detail" aria-labelledby="detail-title">
    <div class="dialog-head">
      <h2 id="detail-title">Outage details</h2>
      <button type="button" class="btn btn-ghost" id="detail-close" aria-label="Close details">Close</button>
    </div>
    <div id="detail-body"></div>
  </dialog>

  <dialog id="login-dialog" aria-labelledby="login-title">
    <div class="dialog-head">
      <h2 id="login-title">Utility desk sign-in</h2>
      <button type="button" class="btn btn-ghost" id="login-close" aria-label="Close sign-in">Close</button>
    </div>
    <form id="login-form" autocomplete="off">
      <div class="field">
        <label for="l-pass">Desk passcode</label>
        <input type="password" id="l-pass" name="passcode" required maxlength="200" autocomplete="current-password">
        <p class="hint">Staff only. The passcode is set on the server (<code>DESK_PASSCODE</code>).</p>
      </div>
      <div id="login-errors" class="form-errors" role="alert" hidden></div>
      <button type="submit" class="btn btn-primary" id="login-submit">Sign in</button>
    </form>
  </dialog>

  <footer class="site-footer">
    <div class="wrap">
      <p>CS344 Web Engineering &ndash; Assignment 2 (PHP, PDO and Fetch). Data is stored in SQLite on the server. Verification threshold: <span id="threshold">3</span> neighbour confirmations.</p>
    </div>
  </footer>

  <script src="js/app.js"></script>
</body>
</html>

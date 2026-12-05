<?php
declare(strict_types=1);
require dirname(__DIR__) . '/core.php';
voucher_headers();
header('Content-Type: text/html; charset=UTF-8');

function admin_redirect(string $code = ''): never {
    header('Location: ./'.($code === '' ? '' : '?code=' . rawurlencode($code)), true, 303);
    exit;
}

function admin_attempt(PDO $db): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $key = hash('sha256', $ip);
    $allowed = voucher_tx($db, static function () use ($db, $key): bool {
        $now = time();
        $db->prepare('DELETE FROM login_limits WHERE expires <= ?')->execute([$now]);
        $db->prepare('INSERT INTO login_limits(bucket,attempts,expires) VALUES (?,1,?)
          ON CONFLICT(bucket) DO UPDATE SET attempts=attempts+1')->execute([$key,$now+900]);
        $statement = $db->prepare('SELECT attempts FROM login_limits WHERE bucket=?');
        $statement->execute([$key]);
        return (int) $statement->fetchColumn() <= 10;
    });
    if (!$allowed) throw new DomainException('Too many sign-in attempts. Try again in 15 minutes.', 429);
}

function csrf_input(): string {
    return '<input type="hidden" name="csrf" value="' . voucher_escape($_SESSION['csrf']) . '">';
}

$problem = '';
$flash = '';
$operator = null;
$available = false;
$row = null;
$recent = [];
$events = [];
$needle = '';
try {
    $secure = isset($_SERVER['HTTPS']) && in_array(strtolower((string) $_SERVER['HTTPS']), ['on','1'], true);
    $local = PHP_SAPI === 'cli-server' && getenv('AQ_VOUCHER_DEV') === '1'
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true);
    if (!$secure && !$local) throw new RuntimeException('HTTPS required.');
    $config = voucher_config();
    $accounts = $config['staff'] ?? [];
    if (!is_array($accounts) || !$accounts) throw new RuntimeException('Staff sign-in is not configured.');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('AQVoucherStaff');
    session_set_cookie_params(['lifetime'=>0, 'path'=>'/voucher/admin/', 'secure'=>$secure, 'httponly'=>true, 'samesite'=>'Strict']);
    if (!session_start()) throw new RuntimeException('Staff session unavailable.');
    $now = time();
    if (isset($_SESSION['operator']) && (!isset($accounts[$_SESSION['operator']]) ||
        $now - ($_SESSION['last_seen'] ?? 0) > 1800 || $now - ($_SESSION['signed_in'] ?? 0) > 28800)) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $operator = $_SESSION['operator'] ?? null;
    if ($operator !== null) $_SESSION['last_seen'] = $now;
    $flash = $_SESSION['voucher_flash'] ?? '';
    unset($_SESSION['voucher_flash']);
    $db = voucher_db();
    $available = true;

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = $_POST['action'] ?? '';
        $csrf = $_POST['csrf'] ?? null;
        if (!is_string($csrf) || !hash_equals($_SESSION['csrf'], $csrf)) {
            throw new DomainException('This form expired. Refresh and try again.', 403);
        }
        if ($action === 'sign-in') {
            admin_attempt($db);
            $username = $_POST['username'] ?? '';
            $password = $_POST['password'] ?? '';
            $hash = is_string($username) && strlen($username) <= 80 ? ($accounts[$username] ?? null) : null;
            // A dummy hash makes unknown-account checks take approximately the same time.
            $probe = is_string($hash) ? $hash : '$2y$10$B3TflcSywXd.C8PN9rz/9ufHZr5BwYhpdCsfF/.XfMc0tPNIVrIYy';
            $valid = is_string($password) && strlen($password) <= 1024 && password_verify($password, $probe);
            if (!$valid || !is_string($hash)) throw new DomainException('Sign-in details are incorrect.', 401);
            if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed.');
            $_SESSION = ['operator'=>$username, 'last_seen'=>$now, 'signed_in'=>$now, 'csrf'=>bin2hex(random_bytes(32))];
            admin_redirect();
        }
        if ($operator === null) throw new DomainException('Please sign in first.', 403);
        if ($action === 'sign-out') {
            $_SESSION = [];
            setcookie(session_name(), '', ['expires'=>time()-3600, 'path'=>'/voucher/admin/', 'secure'=>$secure, 'httponly'=>true, 'samesite'=>'Strict']);
            session_destroy();
            admin_redirect();
        }
        if ($action === 'create') {
            $record = voucher_create($db, $_POST, $operator);
            $_SESSION['voucher_flash'] = 'Created. Waiting for payment confirmation.';
            admin_redirect($record['code']);
        }
        $code = $_POST['code'] ?? '';
        if (!is_string($code) || !preg_match('/\AAQ-[0-9]{8}-[A-F0-9]{12}\z/', $code) || !is_string($action)) {
            throw new InvalidArgumentException('Invalid voucher reference.');
        }
        voucher_transition($db, $code, $action, $operator, ($_POST['payment_received'] ?? '') === 'yes');
        $_SESSION['voucher_flash'] = match ($action) {
            'activate' => 'Payment recorded. Voucher activated.',
            'redeem' => 'Voucher successfully redeemed.',
            default => 'Voucher voided.',
        };
        admin_redirect($code);
    }
    if ($operator !== null) {
        $needle = is_string($_GET['code'] ?? null) ? strtoupper(trim(substr($_GET['code'], 0, 40))) : '';
        if ($needle !== '') {
            $row = voucher_find($db, 'code', $needle);
            if ($row) {
                $statement = $db->prepare('SELECT action,operator,at FROM voucher_events WHERE code=? ORDER BY id');
                $statement->execute([$needle]);
                $events = $statement->fetchAll();
            }
        }
        $recent = $db->query('SELECT code,service,status,value_cents FROM vouchers ORDER BY rowid DESC LIMIT 25')->fetchAll();
    }
} catch (InvalidArgumentException | DomainException $e) {
    $problem = $e->getMessage();
    http_response_code($e->getCode() ?: ($e instanceof DomainException ? 409 : 422));
} catch (Throwable $e) {
    error_log('AQUAMARINE voucher admin unavailable: ' . get_class($e));
    http_response_code(503);
    $available = false;
    $problem = 'Voucher administration is temporarily unavailable.';
}
$labels = ['pending'=>'Pending payment', 'active'=>'Active', 'redeemed'=>'Successfully Redeemed', 'void'=>'Void'];
?>
<!doctype html>
<html lang="en-SG"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Staff Vouchers | Aquamarine</title><link rel="stylesheet" href="../voucher.css?v=1">
</head><body><main class="admin">
<header class="admin-header"><a href="/"><img src="/assets/Aquamarine-logo.svg" alt="Aquamarine" width="184"></a>
<?php if ($operator !== null && $available): ?>
<form method="post"><?= csrf_input() ?><button class="secondary" name="action" value="sign-out">Sign out</button></form>
<?php endif; ?></header>
<h1>Voucher administration</h1>
<?php if ($problem !== ''): ?><p class="notice problem" role="alert"><?= voucher_escape($problem) ?></p><?php endif; ?>
<?php if ($flash !== ''): ?><p class="notice" role="status"><?= voucher_escape($flash) ?></p><?php endif; ?>
<?php if ($available && $operator === null): ?>
<form class="panel login" method="post">
  <?= csrf_input() ?><input type="hidden" name="action" value="sign-in">
  <label>Staff username<input name="username" autocomplete="username" required maxlength="80"></label>
  <label>Password<input name="password" type="password" autocomplete="current-password" required></label>
  <button>Sign in</button>
</form>
<?php elseif ($available && $operator !== null): ?>
<p>Signed in as <?= voucher_escape($operator) ?>.</p>
<div class="admin-grid">
  <section class="panel"><h2>Create a voucher</h2>
    <form method="post">
      <?= csrf_input() ?><input type="hidden" name="action" value="create">
      <label>Category<select name="category"><?php foreach (voucher_categories() as $key => $label): ?>
        <option value="<?= voucher_escape($key) ?>"><?= voucher_escape($label) ?></option>
      <?php endforeach; ?></select></label>
      <label>Service <small>Optional for Gift Credit</small><input name="service" maxlength="72" placeholder="Head Spa Trial"></label>
      <label>Amount (SGD)<input name="amount" inputmode="decimal" required maxlength="9" placeholder="58.00"></label>
      <label>Planned visit <small>Optional</small><input type="date" name="planned_visit"></label>
      <label>From <small>Optional</small><input name="sender" maxlength="48"></label>
      <label>To <small>Optional</small><input name="recipient" maxlength="48"></label>
      <label>Gift message <small>Optional</small><textarea name="message" rows="3" maxlength="120"></textarea></label>
      <button>Create pending voucher</button>
    </form>
  </section>
  <div>
    <section class="panel"><h2>Find a voucher</h2>
      <form method="get" class="search">
        <label>Voucher number<input name="code" value="<?= voucher_escape($needle) ?>" maxlength="40" required></label>
        <button>Find</button>
      </form>
      <?php if ($needle !== '' && !$row): ?><p>No matching voucher.</p><?php endif; ?>
      <?php if ($row): ?>
      <h3><?= voucher_escape($row['service']) ?></h3>
      <p class="ref"><?= voucher_escape($row['code']) ?></p>
      <dl class="details">
        <dt>Status</dt><dd><?= voucher_escape($labels[$row['status']]) ?></dd>
        <dt>Value</dt><dd>S$<?= number_format($row['value_cents'] / 100, 2) ?></dd>
        <dt>Payment</dt><dd><?= $row['paid_at'] ? 'Received · ' . voucher_escape(voucher_local_time($row['paid_at'])) : 'Not confirmed' ?></dd>
        <dt>Created</dt><dd><?= voucher_escape(voucher_local_time($row['created_at'])) ?></dd>
        <dt>Planned visit</dt><dd><?= voucher_escape($row['planned_visit'] ?: '—') ?></dd>
        <dt>Redeemed</dt><dd><?= voucher_escape(voucher_local_time($row['redeemed_at'])) ?><?= $row['redeemed_by'] ? ' · ' . voucher_escape($row['redeemed_by']) : '' ?></dd>
        <dt>From / To</dt><dd><?= voucher_escape(($row['sender'] ?: '—') . ' / ' . ($row['recipient'] ?: '—')) ?></dd>
        <dt>Gift message</dt><dd><?= voucher_escape($row['message'] ?: '—') ?></dd>
      </dl>
      <p><a class="button secondary" href="../#<?= voucher_escape($row['token']) ?>" target="_blank" rel="noopener noreferrer">Open customer voucher and PNG</a></p>
      <?php if (in_array($row['status'], ['pending','active'], true)): ?>
      <form class="voucher-actions" method="post">
        <?= csrf_input() ?><input type="hidden" name="code" value="<?= voucher_escape($row['code']) ?>">
        <?php if ($row['status'] === 'pending'): ?>
          <label class="checkbox"><input type="checkbox" name="payment_received" value="yes">I confirm payment has been received.</label>
          <button name="action" value="activate">Record payment and activate</button>
        <?php else: ?>
          <button name="action" value="redeem">Redeem this voucher</button>
        <?php endif; ?>
        <details class="void-action"><summary>Void voucher</summary><p>Voiding is permanent and does not record a refund.</p><button class="secondary" name="action" value="void">Confirm void</button></details>
      </form>
      <?php endif; ?>
      <h3>Activity</h3>
      <ul class="activity"><?php foreach ($events as $event): ?><li><?= voucher_escape(voucher_local_time($event['at']) . ' · ' . ucfirst($event['action']) . ' · ' . $event['operator']) ?></li><?php endforeach; ?></ul>
      <?php endif; ?>
    </section>
    <section class="panel"><h2>Recent vouchers</h2>
      <ul class="recent"><?php foreach ($recent as $item): ?>
        <li><a href="?code=<?= rawurlencode($item['code']) ?>"><?= voucher_escape($item['service']) ?></a>
        <small><?= voucher_escape($item['code'] . ' · ' . $labels[$item['status']]) ?></small></li>
      <?php endforeach; ?></ul>
    </section>
  </div>
</div>
<?php endif; ?>
</main></body></html>

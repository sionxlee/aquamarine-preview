<?php
declare(strict_types=1);

function voucher_headers(): void {
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' blob:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
}

function voucher_config(): array {
    static $config;
    if ($config !== null) return $config;
    $path = getenv('AQ_VOUCHER_CONFIG') ?: dirname(__DIR__, 2) . '/voucher-config.php';
    $web = realpath(dirname(__DIR__));
    $configPath = realpath($path);
    if (!$configPath || $configPath === $web || str_starts_with($configPath, $web . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Private voucher configuration required.');
    }
    $candidate = require $configPath;
    $storage = $candidate['storage_dir'] ?? '';
    $dir = is_string($storage) && $storage !== '' ? realpath($storage) : false;
    $origin = $candidate['public_origin'] ?? '';
    if (!$dir || !is_dir($dir) || $dir === $web || str_starts_with($dir, $web . DIRECTORY_SEPARATOR) ||
        !preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]+)?\z~i', $origin)) {
        throw new RuntimeException('Private voucher storage and HTTPS origin required.');
    }
    $candidate['storage_dir'] = $dir;
    return $config = $candidate;
}

function voucher_db(): PDO {
    $file = voucher_config()['storage_dir'] . '/vouchers.sqlite3';
    if (is_link($file)) throw new RuntimeException('Invalid database path.');
    umask(0077);
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON;');
    $db->exec(<<<'SQL'
      CREATE TABLE IF NOT EXISTS vouchers (
        code TEXT PRIMARY KEY, token TEXT NOT NULL UNIQUE, seed_key TEXT UNIQUE,
        category TEXT NOT NULL, service TEXT NOT NULL, value_cents INTEGER NOT NULL CHECK(value_cents > 0),
        planned_visit TEXT, sender TEXT NOT NULL, recipient TEXT NOT NULL, message TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','active','redeemed','void')),
        created_at TEXT NOT NULL, created_by TEXT NOT NULL, paid_at TEXT, paid_by TEXT,
        redeemed_at TEXT, redeemed_by TEXT, void_at TEXT, void_by TEXT
      );
      CREATE TABLE IF NOT EXISTS voucher_events (
        id INTEGER PRIMARY KEY, code TEXT NOT NULL REFERENCES vouchers(code),
        action TEXT NOT NULL, operator TEXT NOT NULL, at TEXT NOT NULL
      );
      CREATE TABLE IF NOT EXISTS login_limits (
        bucket TEXT PRIMARY KEY, attempts INTEGER NOT NULL, expires INTEGER NOT NULL
      );
    SQL);
    return $db;
}

function voucher_tx(PDO $db, callable $action): mixed {
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $action();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function voucher_categories(): array {
    return ['head-spa' => 'Head Spa', 'facial' => 'Facial', 'hair' => 'Hair Service', 'credit' => 'Gift Credit'];
}

function voucher_text(mixed $value, int $max, bool $required = false): string {
    if (!is_string($value)) throw new InvalidArgumentException('Invalid text field.');
    $value = trim($value);
    if (strlen($value) > $max * 4 || preg_match('//u', $value) !== 1 ||
        preg_match_all('/./us', $value) > $max || ($required && $value === '') ||
        preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
        throw new InvalidArgumentException('Check the length and content of each field.');
    }
    return $value;
}

function voucher_amount(mixed $value): int {
    if (!is_string($value) || !preg_match('/\A([0-9]{1,6})(?:\.([0-9]{1,2}))?\z/', trim($value), $parts)) {
        throw new InvalidArgumentException('Enter a valid SGD amount.');
    }
    return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
}

function voucher_create(PDO $db, array $input, string $actor, ?string $seedKey = null): array {
    $category = $input['category'] ?? '';
    if (!is_string($category) || !isset(voucher_categories()[$category])) throw new InvalidArgumentException('Select a voucher category.');
    $service = $category === 'credit' ? 'Aquamarine Gift Credit' : voucher_text($input['service'] ?? '', 72, true);
    $value = voucher_amount($input['amount'] ?? '');
    if ($value < 1) throw new InvalidArgumentException('Amount must be greater than zero.');
    $date = trim(voucher_text($input['planned_visit'] ?? '', 10));
    if ($date !== '') {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('Invalid planned visit date.');
    }
    $sender = voucher_text($input['sender'] ?? '', 48);
    $recipient = voucher_text($input['recipient'] ?? '', 48);
    $message = voucher_text($input['message'] ?? '', 120);
    return voucher_tx($db, function () use ($db, $category, $service, $value, $date, $sender, $recipient, $message, $actor, $seedKey): array {
        if ($seedKey !== null) {
            $lookup = $db->prepare('SELECT * FROM vouchers WHERE seed_key = ?');
            $lookup->execute([$seedKey]);
            if ($existing = $lookup->fetch()) return $existing;
        }
        $now = gmdate('c');
        $code = 'AQ-' . (new DateTimeImmutable('now', new DateTimeZone('Asia/Singapore')))->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $db->prepare('INSERT INTO vouchers (code,token,seed_key,category,service,value_cents,planned_visit,sender,recipient,message,created_at,created_by)
          VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$code,$token,$seedKey,$category,$service,$value,$date ?: null,$sender,$recipient,$message,$now,$actor]);
        voucher_event($db, $code, 'created', $actor, $now);
        return voucher_find($db, 'code', $code);
    });
}

function voucher_find(PDO $db, string $field, string $value): ?array {
    $sql = $field === 'token' ? 'SELECT * FROM vouchers WHERE token = ?' : 'SELECT * FROM vouchers WHERE code = ?';
    $statement = $db->prepare($sql);
    $statement->execute([$value]);
    return $statement->fetch() ?: null;
}

function voucher_event(PDO $db, string $code, string $action, string $actor, string $at): void {
    $db->prepare('INSERT INTO voucher_events (code,action,operator,at) VALUES (?,?,?,?)')->execute([$code,$action,$actor,$at]);
}

function voucher_transition(PDO $db, string $code, string $action, string $actor, bool $confirmed = false): void {
    $sql = match ($action) {
        'activate' => $confirmed
            ? "UPDATE vouchers SET status='active',paid_at=?,paid_by=? WHERE code=? AND status='pending' AND paid_at IS NULL"
            : throw new InvalidArgumentException('Confirm that payment has been received.'),
        'redeem' => "UPDATE vouchers SET status='redeemed',redeemed_at=?,redeemed_by=? WHERE code=? AND status='active' AND paid_at IS NOT NULL AND redeemed_at IS NULL",
        'void' => "UPDATE vouchers SET status='void',void_at=?,void_by=? WHERE code=? AND status IN ('pending','active')",
        default => throw new InvalidArgumentException('Invalid action.'),
    };
    voucher_tx($db, function () use ($db, $sql, $code, $action, $actor): void {
        $now = gmdate('c');
        $statement = $db->prepare($sql);
        $statement->execute([$now,$actor,$code]);
        if ($statement->rowCount() !== 1) throw new DomainException('Voucher state has changed or does not allow this action.');
        voucher_event($db, $code, $action, $actor, $now);
    });
}

function voucher_public(array $row): array {
    $public = array_intersect_key($row, array_flip(['code','category','service','planned_visit','sender','recipient','message','status']));
    if ($row['category'] === 'credit') $public['credit'] = 'S$' . number_format($row['value_cents'] / 100, 2);
    $public['url'] = voucher_config()['public_origin'] . '/voucher/#' . $row['token'];
    return $public;
}

function voucher_escape(mixed $text): string {
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function voucher_local_time(?string $date): string {
    return $date ? (new DateTimeImmutable($date))->setTimezone(new DateTimeZone('Asia/Singapore'))->format('j M Y, H:i T') : '—';
}

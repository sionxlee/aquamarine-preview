<?php
declare(strict_types=1);
require dirname(__DIR__) . '/dist/voucher/core.php';

if (PHP_SAPI !== 'cli') exit(1);
if (($argv[1] ?? '') === '--worker') {
    try {
        voucher_transition(voucher_db(), $argv[2], 'redeem', $argv[3]);
        exit(0);
    } catch (DomainException) {
        exit(10);
    }
}
function check(bool $result, string $message): void {
    if (!$result) throw new RuntimeException($message);
}
function rejected(callable $attempt, string $class): void {
    try { $attempt(); } catch (Throwable $error) {
        if ($error instanceof $class) return;
        throw $error;
    }
    throw new RuntimeException("Expected rejection: $class");
}
$private = sys_get_temp_dir() . '/aquamarine-voucher-test-' . bin2hex(random_bytes(8));
mkdir($private, 0700);
$configPath = $private . '/config.php';
umask(0077);
file_put_contents($configPath, '<?php return ' . var_export(['public_origin'=>'https://aquamarine.com.sg','storage_dir'=>$private], true) . ';');
putenv('AQ_VOUCHER_CONFIG=' . $configPath);
try {
    $db = voucher_db();
    $input = ['category'=>'head-spa','service'=>'Head Spa Trial','amount'=>'58.00','planned_visit'=>'2026-12-06',
              'sender'=>'Alex','recipient'=>'明','message'=>'Enjoy your head spa!'];
    $v = voucher_create($db, $input, 'staff-one', 'smoke-first');
    check($v['status'] === 'pending' && $v['value_cents'] === 5800 && $v['paid_at'] === null, 'New voucher is pending.');
    check($v['code'] === voucher_create($db, $input, 'staff-one', 'smoke-first')['code'], 'Seed issue is idempotent.');
    check($v['code'] !== voucher_create($db, $input, 'staff-one')['code'], 'Ordinary issues are unique.');
    check(!array_key_exists('value_cents', voucher_public($v)) && !array_key_exists('created_by', voucher_public($v)), 'No amount or staff ID in service voucher.');
    check(voucher_find($db, 'token', str_repeat('z',43)) === null, 'An unrelated token does not match.');
    rejected(fn() => voucher_transition($db, $v['code'], 'activate', 'staff-one'), InvalidArgumentException::class);
    rejected(fn() => voucher_transition($db, $v['code'], 'redeem', 'staff-one'), DomainException::class);
    rejected(fn() => voucher_create($db, array_replace($input, ['planned_visit'=>'2026-02-31']), 'staff-one'), InvalidArgumentException::class);
    voucher_transition($db, $v['code'], 'activate', 'staff-one', true);
    $active = voucher_find($db, 'token', $v['token']);
    check($active['status'] === 'active' && $active['paid_at'] && $active['paid_by'] === 'staff-one', 'Payment and staff are recorded.');
    rejected(fn() => voucher_transition($db, $v['code'], 'activate', 'staff-one', true), DomainException::class);

    $processes = [];
    foreach (['redeemer-a','redeemer-b'] as $actor) {
        $proc = proc_open([PHP_BINARY, __FILE__, '--worker', $v['code'], $actor], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
        if (!is_resource($proc)) throw new RuntimeException('Cannot launch race worker.');
        fclose($pipes[0]);
        $processes[] = [$proc, $pipes];
    }
    $exits = [];
    foreach ($processes as [$proc, $pipes]) {
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(!$errors, $errors);
        $exits[] = proc_close($proc);
    }
    sort($exits);
    check($exits === [0,10], 'Only one concurrent redemption succeeds.');
    $redeemed = voucher_find($db, 'code', $v['code']);
    check($redeemed['status'] === 'redeemed' && $redeemed['redeemed_at'] &&
          in_array($redeemed['redeemed_by'], ['redeemer-a','redeemer-b'], true), 'Audit records the actual redeeming staff member.');
    rejected(fn() => voucher_transition($db, $v['code'], 'void', 'staff-one'), DomainException::class);
    $events = $db->prepare('SELECT action FROM voucher_events WHERE code=? ORDER BY id');
    $events->execute([$v['code']]);
    check($events->fetchAll(PDO::FETCH_COLUMN) === ['created','activate','redeem'], 'Audit has exactly one record per successful action.');
    $credit = voucher_create($db, ['category'=>'credit', 'amount'=>'150.50'], 'staff-two');
    check(voucher_public($credit)['credit'] === 'S$150.50', 'Stored value shown as gift credit.');
    voucher_transition($db, $credit['code'], 'void', 'staff-two');
    check(voucher_find($db, 'code', $credit['code'])['status'] === 'void', 'Pending voucher can be voided.');
    rejected(fn() => voucher_transition($db, $credit['code'], 'activate', 'staff-two', true), DomainException::class);
    foreach (['hair','facial'] as $category) {
        check(voucher_create($db, ['category'=>$category,'service'=>'Test service','amount'=>'22.50'],'staff-two')['category'] === $category, 'Category support.');
    }
    echo "PASS: unique issue, seed idempotency, private fields, payment confirmation, voiding, audit, future categories and concurrent redemption.\n";
} finally {
    unset($db, $events);
    foreach ([$configPath, $private.'/vouchers.sqlite3', $private.'/vouchers.sqlite3-journal'] as $file) {
        if (is_file($file)) unlink($file);
    }
    rmdir($private);
}

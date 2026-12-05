// Test a disposable staff account and database by talking to the actual PHP routes.
const assert = require('node:assert/strict');
const { spawn, spawnSync } = require('node:child_process');
const { mkdtempSync, writeFileSync, rmSync } = require('node:fs');
const { join, resolve } = require('node:path');
const { tmpdir } = require('node:os');
const { createServer } = require('node:net');
const { randomBytes } = require('node:crypto');

async function smoke() {
  const php = process.env.PHP_BIN || 'php';
  const fixture = mkdtempSync(join(tmpdir(), 'aquamarine-http-test-'));
  const password = randomBytes(18).toString('hex');
  const hash = spawnSync(php, ['-r', 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);'], { input: password, encoding: 'utf8' });
  assert.equal(hash.status, 0);
  const config = join(fixture, 'config.php');
  writeFileSync(config, `<?php return ['public_origin'=>'https://aquamarine.com.sg','storage_dir'=>__DIR__,'staff'=>['qa-staff'=>'${hash.stdout}']];`, { mode: 0o600 });
  const temporaryPort = createServer();
  await new Promise(resolve => temporaryPort.listen(0, '127.0.0.1', resolve));
  const port = temporaryPort.address().port;
  await new Promise(resolve => temporaryPort.close(resolve));
  const base = `http://127.0.0.1:${port}/voucher/`;
  const server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', resolve(__dirname, '../dist')], {
    env: { ...process.env, AQ_VOUCHER_DEV: '1', AQ_VOUCHER_CONFIG: config }, stdio: 'ignore',
  });
  try {
    let ready = false;
    for (let i = 0; i < 50 && !ready; i++) {
      try { ready = (await fetch(base)).ok; } catch { await new Promise(r => setTimeout(r, 35)); }
    }
    assert.ok(ready);
    let cookie = '';
    async function admin(data, path = 'admin/') {
      const headers = cookie ? { Cookie: cookie } : {};
      const response = await fetch(base + path, { method: data ? 'POST':'GET', headers,
        body: data ? new URLSearchParams(data) : undefined, redirect:'manual' });
      const set = response.headers.get('set-cookie');
      if (set) cookie = set.split(';')[0];
      return { response, html: await response.text() };
    }
    const csrfOf = html => html.match(/name="csrf" value="([a-f0-9]+)"/)?.[1];
    const signIn = await admin();
    const loginCsrf = csrfOf(signIn.html);
    assert.ok(loginCsrf);
    assert.match(signIn.html, /Staff username/);
    assert.doesNotMatch(signIn.html, /Create a voucher/);
    assert.match(signIn.response.headers.get('set-cookie'), /HttpOnly; SameSite=Strict/i);
    assert.match(signIn.response.headers.get('content-security-policy'), /frame-ancestors 'none'/);
    assert.equal((await admin({csrf:loginCsrf,action:'create'})).response.status,403);
    const previousCookie = cookie;
    assert.equal((await admin({csrf:loginCsrf,action:'sign-in',username:'qa-staff',password})).response.status,303);
    assert.notEqual(cookie, previousCookie);
    const dashboard = await admin();
    const csrf = csrfOf(dashboard.html);
    assert.match(dashboard.html, /Create a voucher/);
    assert.equal((await admin({csrf:'bad',action:'create'})).response.status,403);
    const created = await admin({csrf,action:'create',category:'head-spa',service:'Test head spa',amount:'58',
      planned_visit:'2026-12-06',recipient:'<script>alert(1)</script>'});
    assert.equal(created.response.status,303);
    const targetPath = 'admin/' + created.response.headers.get('location').slice(2);
    const code = new URL(targetPath,base).searchParams.get('code');
    const details = await admin(null,targetPath);
    assert.match(details.html, /Pending payment/);
    assert.doesNotMatch(details.html, /<script>alert\(1\)<\/script>/);
    const token = details.html.match(/href="\.\.\/#([A-Za-z0-9_-]{43})"/)[1];
    async function customer(value) {
      const r = await fetch(base + 'details.php', {method:'POST',body:new URLSearchParams({token:value})});
      return [r,await r.json()];
    }
    assert.equal((await fetch(base + 'details.php')).status,405);
    assert.equal((await customer('x'.repeat(43)))[0].status,404);
    const [customerResponse,pending] = await customer(token);
    assert.equal(customerResponse.status,200);
    assert.match(customerResponse.headers.get('cache-control'),/no-store/);
    assert.equal(pending.status,'pending');
    assert.equal(pending.value_cents,undefined);
    assert.equal(pending.created_by,undefined);
    assert.equal((await admin({csrf,action:'redeem',code})).response.status,409);
    assert.equal((await admin({csrf,action:'activate',code})).response.status,422);
    assert.equal((await admin({csrf,action:'activate',code,payment_received:'yes'})).response.status,303);
    assert.equal((await customer(token))[1].status,'active');
    assert.equal((await admin({csrf,action:'redeem',code})).response.status,303);
    assert.equal((await customer(token))[1].status,'redeemed');
    assert.equal((await admin({csrf,action:'redeem',code})).response.status,409);
    assert.match((await admin(null,targetPath)).html,/Successfully Redeemed/);
    assert.equal((await admin({csrf,action:'sign-out'})).response.status,303);
    assert.doesNotMatch((await admin()).html,/Create a voucher/);
    const privateRequest = await fetch(new URL('../voucher-private/vouchers.sqlite3',base));
    assert.doesNotMatch(await privateRequest.text(), /SQLite format 3|CREATE TABLE IF NOT EXISTS vouchers/);
    let blocked = false;
    for (let i = 0; i < 12 && !blocked; i++) {
      const login = await admin();
      const response = await admin({csrf:csrfOf(login.html),action:'sign-in',username:'qa-staff',password:'incorrect'});
      blocked = response.response.status === 429;
    }
    assert.ok(blocked);
    console.log('PASS: staff login/logout, session renewal, rate limiting, CSRF, private read-only API, safe output, payment activation and one-time redemption over HTTP.');
  } finally {
    const exit = new Promise(resolve => server.once('close',resolve));
    server.kill();
    await exit;
    rmSync(fixture, { recursive: true });
  }
}
smoke().catch(error => { console.error(error); process.exitCode = 1; });

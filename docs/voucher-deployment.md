# Aquamarine voucher module for Plesk

The module has two entry points: `/voucher/` for customers and `/voucher/admin/` for staff. It does not change the existing website or consultation system. The customer token is the URL fragment, then sent in a same-origin HTTPS POST. It is a private viewing link and carries no staff or redemption authority.

## Install

1. Verify PHP 8.2+ and PDO SQLite on the domain. Use HTTPS and PHP with `index.php` recognised as a directory index.
2. Back up the website. Extract the **web module ZIP** into `httpdocs`, so it adds only the new `voucher/` subtree. The existing `assets/Aquamarine-logo.svg` is reused.
3. Beside `httpdocs`, create `voucher-private/` with mode 0700 and ownership that permits the domain's PHP process to write. Copy `server/voucher-config.example.php` to `voucher-config.php` in this same parent directory with mode 0600. If the absolute location is different, update the example's storage path. PHP must be allowed to access both paths.
4. On this **first** installation, upload the supplied **private** `vouchers.sqlite3` to `voucher-private/` with mode 0600. Preserve its file name and do not replace an existing database. This preserves the exact ID and QR link. Running the issuing script against an empty database creates a different viewing token.
5. Add an individual entry under `staff` for each employee. Generate the hash using PHP's `password_hash` with `PASSWORD_DEFAULT` in a private terminal, supplying the password via standard input. For example in Bash: `read -rs AQ_VOUCHER_PW; printf '%s' "$AQ_VOUCHER_PW" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT), PHP_EOL;'; unset AQ_VOUCHER_PW`. Keep the clear password and hash out of chats, repos, and the web root.
6. Verify that the staff page requires sign-in and that the supplied QR opens the pending voucher over HTTPS. Check that the private config and SQLite file are outside the public document root. Use a throwaway voucher for any live activation/redemption check. Back up the database privately with SQLite's backup command or a quiescent copy.

Customer PNGs are snapshots. The live voucher verified by staff is the source of truth. An existing downloaded image does not automatically change after activation, redemption, or voiding. The amount field is recorded privately for service vouchers. For a value-based voucher the public card shows the gift credit.

## Local validation

`AQ_VOUCHER_CONFIG` can point to a private config outside `dist/`. For loopback-only PHP CLI preview, set `AQ_VOUCHER_DEV=1` and run `php -S 127.0.0.1:4174 -t dist`. Production always requires HTTPS for staff. Run `php scripts/test-voucher.php` for the database smoke and race tests.

The QR implementation is vendored from Kazuhiko Arase's qrcode-generator 2.0.4 (MIT). The browser does not request third-party QR or image-generation services. The optional offline PNG renderer takes the exact same customer data and artwork as the browser and uses `@napi-rs/canvas` locally.

# Fresh-install verification — developer fixtures only

These tests are destructive to their explicitly named disposable databases. Never point them at production or reuse production keys, credentials, SMS accounts or payment tokens. Python, Playwright, a SQL CLI, sudo and shell access are development tools only; they are NOT deployment requirements.

## Environment actually tested

PHP 8.4.24 (64-bit, pdo_mysql/mbstring/curl/fileinfo/openssl/session, no SQLite modules), MariaDB 11.8.6, Apache 2.4.68 with mod_php/mod_rewrite/SSL and project `.htaccess` files, Chromium through Playwright. Local self-signed TLS is ignored only by test clients. Production provider TLS verification remains enabled. MySQL 8 and the user's actual cPanel account were not available for an independent run.

## Disposable fresh fixtures

Create a separate home directory containing `public_html/`, plus independent copies under `public_html/booking/` and `public_html/recovery/`. Do not use the original project/storage. Copy runtime source and assets but exclude original storage state, legacy SQLite and migration archives. Keep directory `.htaccess` files and `.gitkeep` placeholders.

Provision each fixture's `storage/.setup-access.json` with a SHA-256 hash of one RANDOM TEST-ONLY installation code. Keep its plaintext in a separate local mode-0600 file. Do not reuse the release's private installation code in published evidence. No APP_CONFIG_FILE or DB_* environment overrides, config pointer or installed marker may exist in these fresh fixtures.

Use Apache HTTP port 8081 and native HTTPS port 8443, DocumentRoot set to the fixture public_html. Apache/PHP must run as the fixture owner so it can create a private directory in the parent home. AllowOverride All, mod_rewrite, the PHP handler and SSL must be enabled. Use only a local self-signed certificate. Do not configure a proxy trust bypass in production.

Create these isolated schemas with utf8mb4_unicode_ci:

- booking_test_fresh_root — EMPTY
- booking_test_fresh_sub — EMPTY
- booking_test_fresh_recover — EMPTY
- booking_test_fresh_collision — contains only preserve_me(id INT PRIMARY KEY), with one row 42

Synthetic local account booking_test_user / TestOnlySql8! needs ALL privileges on those four schemas only. Synthetic booking_test_ro / TestOnlyRead8! needs SELECT on booking_test_fresh_root only. No real account may use these publicly documented test passwords.

Set FRESH_TEST_HOME to the separate home, FRESH_TEST_KEY_FILE to the test code file, then run:

```sh
python tests/fresh_setup_regression.py
php tests/fresh_setup_guards.php
```

The integration script expects 57 PASS checks. It deliberately installs real MySQL tables over HTTPS, verifies private files, checks errors and rates, holds an independent MySQL advisory lock, races separate sessions, and simulates interruption of the final publication step ONLY in the disposable recovery fixture. It temporarily makes the fixture home read-only to test secure failure; the mode is restored in finally. It can reset a synthetic rate counter. None of these bypasses or fixture operations exists in production routes.

The state-guard script expects 26 checks, creates its own temporary directory, and removes it in finally. It does not connect to a database or touch production files.

## Real browser installation

Create another clean copy at public_html/browser and an empty booking_test_fresh_browser schema, with the same limited synthetic test account. Provision a test gate as above. Install Chromium on the developer machine and set FRESH_TEST_ARTIFACTS to a local output directory:

```sh
python tests/fresh_setup_browser.py
```

Expect 12 checks: entry through /zpanel/, mobile overflow, actual setup submit, new owner login, SMS/database forms, no secret echo, connection test/save through the owner form, logout after save, public rendering and JavaScript errors. Screenshots are taken BEFORE typing secrets. The final release ZIP was also extracted into this clean fixture and installed through this browser test; no config file or SQL was manually imported for it.

## Regression matrix

Run http_regression.py with HTTP_TEST_URL at http://127.0.0.1:8081 and then /booking, HTTP_TEST_USER=test_owner, HTTP_TEST_PASSWORD=TestOwnerPassword8!. Each run expects 63 checks and changes only fixture data.

Run the five database PHP suites with separate empty booking_test_* schemas and the limited synthetic account, as described by their test bootstraps: schedule 25; bale_payment 19; platform_enhancements 28; mysql_safety 21; sms_queue 33. Run sms_provider_regression.php (82) and sms_http_transport_regression.php (31) with no production account. SMS/payment network outcomes are simulated, not live delivery or financial transactions.

The existing database-settings integration/guards/browser suites were also rerun (59/9/10), using an independent manual-config fixture as documented in DATABASE-SETTINGS-TESTING.md. To avoid port collision with the fresh sites, only the copied TEST scripts' literal local HTTPS port was changed from 8443 to 9443; the production source was not modified for tests. The manual fixture's HTTP port remained 8080. Role records use the real schema field `must_change_password=0`.

Total: **538 PASS** across the 15 test runs, counting each suite once. Repeated artifact checks are not counted a second time. Additionally: 109 PHP files linted and 14 JavaScript files syntax-checked. Exact logs are under docs/fresh-install-evidence; historical evidence belongs to earlier releases and is not counted here.

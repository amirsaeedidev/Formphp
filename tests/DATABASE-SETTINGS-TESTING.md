# Database settings tests — developer fixture only

Never run these against a real site. Production does not require Python, Playwright, a shell, sudo, a database CLI client, or a proxy. Those are optional developer test tools only.

## Disposable fixture

Create a directory OUTSIDE the real project containing:

- `site/`: a disposable copy of the project;
- `private/booking-config.php`: private PHP config, mode 0600, outside `site/`;
- an isolated local MySQL/MariaDB instance.

The three new Python tests refuse to use their own project directory as the fixture site. The integration test additionally requires the known synthetic database name. Do not weaken these guards.

Seed these synthetic, non-production databases (InnoDB/utf8mb4_unicode_ci):

- `booking_test_db_admin`: fresh application installation, schema 17;
- `booking_test_db_clone`: initially empty, disposable target;
- `booking_test_db_empty`: empty connection-only probe target.

The integration fixture uses synthetic accounts `db_owner_a`, `db_owner_b`, and `db_readonly`, with respective fake passwords `SyntheticA-Pass8!`, `SyntheticB-Pass8!`, and `SyntheticRO-Pass8!`. Grant the first two ALL privileges on the application and clone schemas, the first also on the empty schema, and the last SELECT only on the application schema. Use only local test accounts; never real credentials.

Initial private config: localhost:3306, database `booking_test_db_admin`, user `db_owner_a`, UTF-8; include `PRESERVED_SETTING` equal to `['a'=>"quote' and \\ slash"]` to verify unrelated values survive serialization. Leave SETUP_TOKEN blank after fresh installation. No DB_* environment overrides may remain; APP_CONFIG_FILE must point to this private file.

Use the existing fresh installer in the fixture with synthetic owner `test_owner` / `TestOwnerPassword8!`. Add active manager/operator accounts named `test_manager` and `test_operator`, with synthetic password `SyntheticRolePass8!`, forced password change off. Automatic SMS remains off. The existing broad HTTP test also needs a seven-day active 09:00–22:00 weekly schedule, 60-minute interval and 60-day advance window.

## HTTP and HTTPS fixture

The tests use loopback HTTP at port 8080 and HTTPS at port 8443. The HTTPS endpoint must forward to the fixture PHP application with HTTPS detection working. A local TLS gateway with a self-signed test certificate was used for this delivery; only the test clients ignored validation of that local certificate. Production code still requires HTTPS. If using a proxy fixture, enable TRUST_PROXY_HEADERS only in that isolated trusted-proxy environment; never globally trust client-supplied forwarded headers on a public deployment.

Run the PHP fixture with multiple workers to allow concurrency tests. No live credentials or provider calls are needed.

## Execute

Set `DB_SETTINGS_TEST_RUNTIME` to the absolute path of the disposable directory described above:

```sh
python tests/database_settings_regression.py
python tests/database_settings_guards.py
python tests/database_settings_browser.py
```

The first needs Python requests and local developer privileges for `sudo mariadb` to create/fill only the hard-coded test clone. It checks real HTTPS APIs, role restrictions, CSRF, password reauthentication, plaintext HTTP rejection, safe validation, no credential echoes, hard rate limits, empty/read-only targets, proof binding, concurrent config edits, differing clone rejection, credential rotation, complete-clone switching, backups and unchanged table fingerprints. Expect **59 PASS checks**.

The guards test needs the resulting fixture and independent PHP processes. It tests environment overrides, permissions, symlink/document-root rejection, blocking while a config swap holds the lock, fresh credentials after waiting, and rejection of a stale exclusive callback. It restores the temporary test edits. Expect **9 PASS checks**.

The browser test needs Playwright + Chromium. It uses the resulting `booking_test_db_clone` fixture and exercises the actual form, test/confirm/save flow, invalidation when inputs change, login after save, desktop/mobile layouts and JS errors. Expect **10 PASS checks**. Use DB_SETTINGS_TEST_ARTIFACTS to choose an output directory for screenshots.

The integration test is not idempotent: it switches the fixture to the clone and invalidates sessions. Recreate a fresh disposable fixture before running it again. Only these developer scripts may reset synthetic rate-limit files; no such bypass exists in the production API.

## Existing regressions

The four original PHP suites plus `sms_queue_regression.php` each need a separate EMPTY `booking_test_*` schema and limited test account, as documented in the existing MySQL/SMS test guides. SMS provider/transport tests remain non-network. `http_regression.py` was run against the disposable fixture after the three tests above with HTTP_TEST_URL/USER/PASSWORD pointing to that local installation.

The final delivery passed 380 checks in total, plus PHP/JS syntax checks. Logs are in `docs/db-settings-evidence/`. Do not copy the fixture's config, databases, sessions, logs, private backups, certificates or proxy into a deployment package.

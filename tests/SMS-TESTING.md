# SMS developer tests — isolated environments only

These tests are optional developer tools. PHP production has no Python, Playwright, Node, Composer, SDK or test-fixture dependency. Never execute these tests against a live booking database or a real SMS account.

## Provider and HTTP transport

```sh
php tests/sms_provider_regression.php
php tests/sms_http_transport_regression.php
```

The first injects `HttpTransport` into the real Melipayamak provider. The second overrides namespaced DNS/cURL functions in the test process, exercising the real HttpClient implementation without opening network connections. It also checks normal sending and uncertain timeout handling in the three other providers. Expect 82 and 31 passing checks respectively. Check the final `All ... passed` line and absence of `FAIL`/`ERROR`; the application also has a global error handler.

## Real MySQL queue and concurrency

Create an EMPTY disposable database named `booking_test_sms_queue` using utf8mb4/unicode_ci. Give a dedicated test account permissions only on that test database. Supply `DB_USER`, `DB_PASS`, and optionally `DB_HOST`/`DB_PORT` securely through your developer environment. Then:

```sh
DB_TEST_NAME=booking_test_sms_queue php tests/sms_queue_regression.php
```

The bootstrap refuses database names outside `booking_test_*` and the installer refuses a non-empty schema. Use a fresh database for each run. The CLI-only factory fixture is loaded before autoloading the production Factory. It cannot make network calls. The race check launches two independent PHP CLI processes against the same test database and counts simulated side effects in a temporary counter file, removed afterwards. Expect 33 passing checks.

No production Factory test hook was introduced. Do not copy a fake factory into the deployed application.

The four existing PHP suites also each need their OWN fresh `booking_test_*` database. They remain unchanged and were rerun for this delivery.

## Browser/API checks

Requirements on the developer machine only: Python, Playwright + Chromium, and requests for the pre-existing HTTP suite.

1. Copy the project to a new DISPOSABLE directory. Do not run the browser fixture on the real project directory or any real host installation.
2. In that copy only, replace `app/Sms/ProviderFactory.php` with `tests/fixtures/http_simulated_provider.php`. Keep the real project Factory unchanged.
3. Create a fresh `booking_test_sms_browser` database and grant a dedicated test account access only to it. Set `DB_NAME` to this name and `APP_ENV=sms-test`. The HTTP fixture refuses other environments and cannot send network traffic.
4. Run `scripts/install.php` in the disposable copy with a synthetic `ADMIN_INITIAL_USERNAME` and `ADMIN_INITIAL_PASSWORD`. Configure these synthetic settings using `App\Settings::setMany` from a CLI bootstrap:
   - provider `melipayamak`; sender `50001234`; admin recipient `09120000001`;
   - username `PRIVATE_TEST_USERNAME`, APIKey `PRIVATE_TEST_API_KEY`, legacy password `PRIVATE_TEST_LOGIN_PASSWORD` (type `secret`);
   - JSON extra `{"secret":"PRIVATE_EXTRA_SECRET"}`;
   - SMS master switch off and optional security rate limits off.
5. For the existing broader HTTP suite, seed a weekly schedule with all seven days active, 09:00–22:00, 60-minute interval and 60-day advance window through `ScheduleService::saveWeekly`.
6. Optionally create a synthetic active operator with no forced password change. Its credentials are passed separately to the browser test to exercise both 403 permission checks.
7. Run the disposable server with `APP_ENV=sms-test`, its test-only DB environment, and:

```sh
PHP_CLI_SERVER_WORKERS=4 php -S 0.0.0.0:8080 router.php
```

8. From the actual developer project, set `SMS_TEST_SIMULATED=1`, `SMS_TEST_URL=http://127.0.0.1:8080`, `SMS_TEST_USER`, `SMS_TEST_PASSWORD`, and optionally `SMS_TEST_OPERATOR`/`SMS_TEST_OPERATOR_PASSWORD`. Then:

```sh
python tests/sms_browser_regression.py
```

Expect 30 checks with the operator or 28 without it. A fresh setup is needed: the test intentionally exhausts the hard five-minute send-test quota. It must not be blindly rerun against a previously used rate-limit window. All delivery results are simulated by the disposable server. Screenshots hide the sticky header only while capturing the tall form element.

The original `http_regression.py` runs after the SMS browser test against this same otherwise fresh runtime. Set its `HTTP_TEST_URL`, `HTTP_TEST_USER`, and `HTTP_TEST_PASSWORD` variables. It creates synthetic booking/customer/payment records and must never target production.

Destroy/stop the disposable runtime after testing. Do not copy its Factory, sessions, config, logs, backups, or test account records back into the real project or into a deployment ZIP.

## Optional DOM absence checks

In a separate PHP CLI process with XML extensions disabled (`php -n`, enabling mbstring as needed), inject a non-network `HttpTransport` fixture:

- REST pattern send with a valid simulated receipt succeeds without DOM/SoapClient.
- SOAP2 returns `configuration` before calling the transport if `DOMDocument` is unavailable.

Two such smoke checks were run; see `docs/sms-evidence/optional-xml-tests.log`. This is not a live provider connectivity check.

## Evidence and limits

`docs/SMS-TEST-REPORT.fa.md` records counts, environment and limitations. `docs/sms-evidence/` contains sanitized PASS logs. This verifies application behavior, not the approval of a real account/template or final SMS delivery. Real acceptance requires an explicitly authorized, charged test from the deployed admin panel using your own recipient and approved Body ID.

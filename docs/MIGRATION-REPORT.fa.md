# گزارش مهاجرت پروژه PHP از SQLite به MySQL/MariaDB

**تاریخ:** ۲۰۲۶-۰۹-۰۸  
**مبنای کار:** `moein-booking-final-updated.zip` دریافت‌شده از لینک Filemail شما  
**نتیجه:** کد موجود با backend جدید آماده نصب است؛ انتقال داده در محیط آزمایش و از مسیر نصب وب انجام و بررسی شده است. **هنوز روی حساب واقعی cPanel شما نصب یا به دیتابیس میهن‌وب‌هاست متصل نشده است.**

## ۱. حفاظت از نسخه اصلی و دامنه تغییر

- ZIP اصلی پیش از تغییر دانلود و بدون دستکاری نگهداری شد. SHA-256 آن:

```text
f1b5177e1a3eab2b02f16d91ebb69c97f2580c88b2064505c2ad3db02b95247f
```

- ابتدا فهرست فایل‌ها، وابستگی‌های SQLite، SQLهای runtime، schema، migrationهای قدیمی، backup/restore، نصب، Cron، تست و metadata دیتابیس بررسی شد.
- SQLite اصلی `integrity_check=ok` داشت؛ Foreign Key violation صفر بود؛ schema version برابر **16** بود.
- snapshot سازگار مستقل نیز تهیه شد و در بسته جدید در `migration/pre-mysql-consistent.sqlite` با SHA-256 نگهداری می‌شود.
- محتوای `storage/app.sqlite` و `storage/.app-key` در تحویل با اصل فایل‌های داخل ZIP **بایت‌به‌بایت یکسان است**. هیچ رکورد منبع پاک یا ویرایش نشد.
- هیچ صفحه، API، service، فایل JavaScript/CSS یا asset اصلی حذف نشد. تغییرات روی backend دیتابیس، سازگاری SQL، خطاهای PDO، backup و نصب متمرکز است.
- فایل‌های نشست موقت مرورگر از بسته اجرایی کنار گذاشته شدند تا نشست فعال قدیمی مستقر نشود؛ تمام آنها همچنان در ZIP اولیه محفوظ‌اند. خروجی‌های ساختگی تست و backupهای آزمایش داخل بسته عملیاتی قرار نگرفتند.

## ۲. چه فایل‌هایی تغییر کردند؟

فهرست کامل و مسیر دقیق در [CHANGES.md](CHANGES.md) و diff در `source-to-mysql.patch` است. گروه‌های اصلی:

- **اتصال/تنظیمات:** `app/Database.php`، `app/bootstrap.php`؛ فایل‌های جدید `Config.php`، `MysqlPDO.php` و `NativeStatement.php`.
- **Schema:** `database/schema.sql` و metadata جدید `database/archive-schema.json`.
- **Queryها:** `api/submit.php`، `BalePayService.php`، `ScheduleService.php`، `SmsService.php`، `Settings.php`، `RateLimiter.php`، `DashboardService.php`، `admin/customers.php` و ترتیب پایدار `admin/appointments.php`.
- **پشتیبان:** `BackupService.php`، فایل جدید `DataArchive.php`، نوع فایل دانلود و input آپلود پنل.
- **نصب:** `scripts/install.php`، فایل‌های جدید `Installer.php`، `scripts/mysql-bootstrap.php`، `scripts/migrate-mysql.php` و `setup-mysql.php`.
- **امنیت:** `Auth.php` برای ابطال همه نشست‌ها، `ErrorHandler.php` و catchهای API/پنل برای جلوگیری از انتشار خطای PDO؛ `.htaccess`ها و router برای محافظت مسیرها.
- **تست/audit:** سه تست قبلی به MySQL منتقل شدند؛ تست ایمنی MySQL و تست HTTP اضافه شد؛ `scripts/audit.php` از information_schema استفاده می‌کند.
- **مستندات:** راهنمای نصب فعلی جایگزین راهنمای SQLite شده؛ نسخه قدیمی مستندات با برچسب تاریخی محفوظ است.

## ۳. چه Queryهایی تغییر کردند؟

جزئیات قبل/بعد در [SQL-CHANGES.md](SQL-CHANGES.md):

- `ON CONFLICT ... excluded.column` → `ON DUPLICATE KEY UPDATE ... VALUES(column)` در مشتری، تنظیمات، rate limit و استثناهای برنامه.
- `INSERT OR IGNORE` → insert با **duplicate-only no-op**؛ از INSERT IGNORE عمومی استفاده نشد تا خطاهای داده مخفی نشوند.
- الحاق تاریخ/ساعت `||` در یادآوری پیامک → CONCAT؛ این ناسازگاری در تست واقعی کشف و اصلاح شد.
- پارامترهای نام‌دار تکراری، با حفظ کد فراخواننده، به native placeholderهای یکتا bind می‌شوند؛ emulate_prepares خاموش است.
- GROUP BY کامل برای گزارش مشتریان/Dashboard؛ tie-breaker شناسه برای sorting و pagination پایدار.
- `BEGIN IMMEDIATE` → تراکنش PDO و قفل محدود به DB برای حفظ رفتار رزرو تک‌منبعی.
- sqlite_master و PRAGMAهای metadata → information_schema و SHOW؛ تشخیص duplicate → کد 1062.
- DATE/COALESCE و queryهای سازگار بی‌دلیل بازنویسی نشده‌اند؛ `lastInsertId()` حفظ شده است.

## ۴. Schema چگونه تبدیل شد؟

- **۱۹ جدول اصلی و ۳۸ ایندکس صریح** حفظ شدند؛ نام هیچ ایندکس صریح منبع از مقصد حذف نشده است.
- تمام جدول‌ها InnoDB، utf8mb4 و پیش‌فرض utf8mb4_unicode_ci هستند. کلیدهای ماشینی حساس به حروف، collation دودویی دارند.
- ID/FKهای مربوطه BIGINT UNSIGNED، اعداد عمومی/مبالغ صحیح BIGINT و booleanهای صریح TINYINT(1) شدند؛ کاهش ظرفیت یا تبدیل پول به float انجام نشد.
- متن کوتاه/ایندکس‌پذیر VARCHAR و متن‌های آزاد/JSON/تنظیمات LONGTEXT شدند. تاریخ/ساعت متنی برای حفظ HH:MM و قرارداد موجود API عمداً متنی باقی ماند.
- CHECKها و ON DELETEها حفظ شدند.
- سه ستون محاسباتی `_mysql_active_slot` معادل partial unique indexهای SQLite را فراهم می‌کنند. چند نوبت تاریخی cancelled/rejected مجاز می‌ماند ولی active slot تکراری رد می‌شود.
- مهاجرت‌های تاریخی که جدول بازسازی/حذف می‌کردند، دیگر هنگام هر request اجرا نمی‌شوند. اجرای جدید با schema16 آماده آغاز می‌شود؛ installer اجازه بازنویسی دیتابیس موجود نمی‌دهد.

## ۵. مهاجرت داده و نتیجه واقعی

مسیر انتقال:

```text
ZIP اصلی محفوظ
→ snapshot سازگار SQLite
→ integrity/FK/schema inventory
→ آرشیو داده‌ای source-v16.mbbackup
→ ۱۹ جدول MySQL/InnoDB خالی
→ ورود با حفظ ID، NULL، رشته‌ها و hash رمز
→ تنظیم AUTO_INCREMENT با درنظرگرفتن sqlite_sequence
→ count + SHA-256 تمام ستون‌های هر جدول + کنترل Foreign Key
→ COMMIT
```

ابتدا داده‌ها به MariaDB آزمایشی منتقل شدند. همین انتقال بار دیگر از **فرم HTTPS بدون SSH** روی Apache و زیرپوشه اجرا شد و fingerprintهای دو مسیر برابر بود.

| جدول | SQLite منبع | MariaDB آزمایشی | مقایسه داده |
|---|---:|---:|---|
| activity_logs | 2 | 2 | SHA-256 برابر |
| admins | 1 | 1 | SHA-256 برابر |
| appointments | 0 | 0 | برابر |
| bale_payment_intents | 0 | 0 | برابر |
| blocked_times | 0 | 0 | برابر |
| booking_guards | 0 | 0 | برابر |
| business_hours | 0 | 0 | برابر |
| customers | 0 | 0 | برابر |
| notifications | 0 | 0 | برابر |
| payment_receipts | 0 | 0 | برابر |
| payments | 0 | 0 | برابر |
| rate_limits | 0 | 0 | برابر |
| schedule_overrides | 0 | 0 | برابر |
| schema_migrations | 16 | 16 | SHA-256 برابر |
| security_events | 2 | 2 | SHA-256 برابر |
| services | 1 | 1 | SHA-256 برابر |
| settings | 55 | 55 | SHA-256 برابر |
| sms_logs | 0 | 0 | برابر |
| waiting_list | 0 | 0 | برابر |
| **مجموع** | **77** | **77** | **۱۹ جدول تأیید شد** |

**آیا داده‌ای منتقل نشده؟** از دیتابیس تحویلی شما هیچ رکورد یا ستون اصلی جا نماند. sqlite_sequence به شمارنده‌های مقصد ترجمه شد، نه جدول کاری جدید. داده‌های جدیدتر احتمالی سایت زنده در این ZIP نیستند و نمی‌توان انتقال آنها را ادعا کرد. جدول کوپن/تخفیف یا staff در schema دریافتی وجود نداشت؛ هیچ‌یک توسط این مهاجرت حذف نشده‌اند.

همچنین در پوشه backup اولیه، دو فایل `.sha256` و manifest تاریخی وجود داشت ولی فایل‌های SQLite متناظر با نام‌های ذکرشده داخل ZIP نبودند. آنها حذف نشده‌اند؛ نمی‌توان سلامت فایل‌های غایب را تأیید کرد. SQLite زنده موجود و snapshot جدید مستقل محفوظ‌اند.

**ایمنی import:** فقط schema16 شناخته‌شده، بدون جدول/ستون ناشناخته و بدون view/trigger بررسی‌نشده؛ ورودی دیگر صریحاً رد می‌شود. foreign_key_checks فقط داخل import/restore خاموش، پیش از commit FKها بررسی و در finally روشن می‌شود. شکست DML rollback می‌شود. DDL خود MySQL rollback ندارد؛ جدول خالی یا شمارنده بالاتر ممکن است پس از خطای نصب باقی بماند، اما داده قدیمی حذف نمی‌شود.

## ۶. Backup/Restore چگونه تغییر کرد؟

- VACUUM INTO، کپی فایل دیتابیس زنده و SQLite3::backup در Production حذف شدند.
- PHP-based export جریان‌محور با snapshot سازگار InnoDB انتخاب شد؛ shell/mysqldump اختیاری هم لازم نیست. این انتخاب برای هاست اشتراکی و جلوگیری از اجرای SQL بارگذاری‌شده است، نه حذف قابلیت backup.
- فرمت `.mbbackup`: metadata ثابت نسخه/ستون، مقدارهای lossless، تعداد ردیف‌ها، sequence و SHA-256. backup هم جدول خالی و هم NULL/UTF-8/مقادیر لازم تنظیمات را حفظ می‌کند.
- ساخت، catalog، دانلود، حذف، آپلود و restore برقرار است. rotation برای ۲۰ فایل عادی جدید حفظ و قابل تنظیم است؛ pre-restore و فایل‌های SQLite قدیمی خودکار حذف نمی‌شوند.
- قبل از جایگزینی، فایل منبع stage و snapshot «پیش از بازیابی» ساخته می‌شود. هیچ DDL یا SQL از فایل آپلودی اجرا نمی‌شود؛ داده با prepared INSERT به همان schema شناخته‌شده وارد می‌شود.
- Restore داخل transaction، با قفل درخواست‌های همین نصب و تأیید count/hash/FK اجرا می‌شود. سناریوی فایل دارای checksum معتبر ولی Foreign Key خراب واقعاً تست شد: حذف/ورود در همان تراکنش **کامل rollback** شد و hash دیتابیس قبلی ثابت ماند.
- رمز MySQL و کلید برنامه به backup دیتابیس اضافه نمی‌شوند؛ hash رمز مدیر و secretهای لازم تنظیمات چون جزو داده واقعی‌اند حفظ می‌شوند. backup را عمومی نکنید.
- فایل تصاویر/رسید و `.app-key` باید جداگانه backup شوند. فایل فیزیکی قبلاً پاک‌شده با Restore دیتابیس برنمی‌گردد؛ این محدودیت backup دیتابیس در نسخه قبلی هم وجود داشت.

## ۷. امنیت بررسی‌شده

- prepared statement واقعی و bind نوع صحیح؛ نبود credential دیتابیس در frontend و نبود hard-code اطلاعات واقعی هاست.
- محافظت فایل تنظیمات خارج webroot؛ فایل backup خصوصی، allowlist نام و رد symlink/path traversal.
- PDOException زیرمجموعه RuntimeException است؛ catchهای قبلی اصلاح شدند تا جزئیات خام SQL در پاسخ عمومی نشت نکند.
- خطای authentication MySQL عمومی و بدون رمز نمایش داده می‌شود؛ debug پیش‌فرض خاموش است.
- session cookie flags و CSRF قبلی حفظ شدند. Restore یک generation جدید می‌نویسد و **همه نشست‌های قبلی** را نامعتبر می‌کند، نه فقط نشست مالک restoreکننده.
- آزمون واقعی: SQL injection در login، CSRF ناقص، دانلود بی‌نشست، رمز اشتباه restore، منع operator از settings/services و منع manager از backup.
- Apache `.htaccess`، پوشه‌های خصوصی و نصب زیرپوشه آزمون شدند. دستور قدیمی `Deny from all` کنار Require در storage/BACKUP به دستور مستقل Apache2.4 تبدیل شد تا به mod_access_compat وابسته نباشد.
- صرف تغییر backend، ممیزی نفوذ جامع یا تضمین امنیت تمام قابلیت‌های قبلی نیست. سرویس‌دهنده‌های بیرونی، پیکربندی خود هاست و بار سنگین جداگانه نیاز به بررسی دارند.

## ۸. چه تست‌هایی واقعاً اجرا شد؟

**محیط:** PHP 8.4.24، MariaDB 11.8.6، Apache 2.4.68. تست‌های PHP و وب‌سرور توسعه با pdo_sqlite/sqlite3 غیرفعال اجرا شدند. خروجی `php -m` در evidence موجود است.

- ۹۰ فایل PHP: syntax lint موفق.
- زمان‌بندی: **۲۵** assertion موفق.
- بله‌پی و پنجره رزرو: **۱۹** assertion موفق، با داده ساختگی و بدون پرداخت واقعی.
- امکانات تکمیلی/رسید/پیامک/backup: **۲۸** assertion موفق.
- ایمنی MySQL: **۲۱** assertion موفق.
- HTTP اصلی: **۶۳** بررسی موفق؛ HTTP تکمیلی: **۹** بررسی موفق.
- نصب HTTPS و Apache/زیرپوشه: **۱۷** بررسی موفق.
- rotation پشتیبان: **۱** بررسی مستقل موفق؛ حفاظت از فایل جدید، pre-restore و آرشیو SQLite.
- جمع: **۱۸۳ بررسی موفق**، جدا از lint و audit/fingerprint. این عدد شمارش assertionهاست، نه ادعای پوشش تمام branchهای برنامه.

| مورد درخواستی | وضعیت و دامنه تست |
|---|---|
| اتصال MySQL | اجرای واقعی، native prepares، utf8mb4 و strict SQL |
| Login / Logout | HTTP با رمز درست/غلط و session واقعی |
| ثبت کاربر | ایجاد اولین مالک با installer آزمایش شد؛ فرم ثبت‌نام مستقل کاربران در پروژه اصلی وجود ندارد |
| ثبت مشتری | HTTP؛ داده فارسی/emoji؛ خطای شماره تکراری |
| ایجاد نوبت | POST واقعی فرم عمومی؛ رزرو هم‌زمان دو درخواست برای یک ساعت |
| ویرایش نوبت | جابه‌جایی زمان از API واقعی |
| حذف/لغو نوبت | لغو با علت از API؛ حذف فیزیکی تست فقط برای FK در دیتابیس آزمایشی |
| فهرست نوبت‌ها | HTML و جستجوی tracking code |
| جستجو/فیلتر | فارسی، پارامتر status/sort و ورودی شبه SQL injection |
| تنظیمات | ذخیره/خواندن فارسی از API و بازیابی مقدار قبلی |
| پنل مدیریت | GET صفحه‌های اصلی، شامل گزارش، انتظار، پیامک، پرداخت و زمان‌بندی |
| APIها | config، slots، submit، catalog، settings، calendar، dashboard، action، backup؛ مسیرهای اصلی |
| Backup | ساخت و دانلود HTTP، snapshot و checksum در PHP |
| Restore | فایل موجود و آپلود معتبر؛ فایل ناقص؛ FK خراب؛ رمز غلط؛ rollback |
| Pagination | LIMIT/OFFSET و صفحه دوم داده‌دار؛ عدم هم‌پوشانی با زمان ثبت یکسان |
| Sorting | allowlist و tie-breaker؛ نمایش روی داده واقعی آزمایشی |
| گزارش‌ها | SQL واقعی روی دیتابیس خالی و داده‌دار با ONLY_FULL_GROUP_BY |
| تاریخ/ساعت | جلالی رفت‌وبرگشت، نیمه‌شب تهران، پنجره رزرو، یادآوری ۳۰/۹۰ دقیقه |
| فارسی/UTF-8 | round-trip منبع، تنظیمات، نام، جستجو و emoji |
| فرم‌ها/validation | login، مشتری، رزرو، خدمات/تنظیمات و backup؛ داده نامعتبر رد شد |
| Permissions | owner/manager/operator در کد و HTTP |
| احراز هویت پس از Restore | نشست مالک دوم و manager هم منقضی شدند |
| پرداخت بله‌پی | state machine، نگهداری charge ID و webhook تکراری در regression؛ نه اتصال واقعی سرویس |
| پیامک و رسید | صف/idempotency/زمان یادآوری و retention با fixture؛ نه ارسال واقعی SMS |

**چیزهایی که تست‌شده ادعا نمی‌شوند:** حساب واقعی cPanel شما، اجرای مستقل روی MySQL8، تراکنش/پیامک واقعی، وبهوک روی دامنه نهایی، همه فرم‌های فرعی و همه ترکیب‌های گزارش، تست بار حجیم، یا بازبینی تصویری کامل مرورگر. صفحه لیست انتظار باز شد، اما تمام POSTهای آن به شکل end-to-end جداگانه پوشش داده نشده‌اند. تست PHP منطق بخش‌های مرتبط را پوشش می‌دهد؛ این گزارش آن را معادل تست کل سامانه نمی‌نامد.

سه خطا در بررسی اولیه آزمایش پیدا و اصلاح شدند: CONCAT یادآوری، group-by/placeholderهای native و نیاز به حذف دستور قدیمی Apache در پوشه خصوصی. تست‌های نهایی پس از اصلاح موفق‌اند؛ تصاویر تاریخی داخل پروژه مدرک تست تازه نیستند.

## ۹. آیا SQLite باقی مانده؟

- **وابستگی اجرایی Production: خیر.** اتصال، CRUD، Cron، backup، restore، installer و audit MySQL هستند.
- **آرشیو و ابزار آفلاین: بله، عمداً.** `storage/app.sqlite`، snapshot اصلی، اسناد تاریخی، نام پسوندهای محافظت‌شده و `tools/export_sqlite.py` باقی‌اند. این به معنی نیاز هاست به SQLite نیست.
- تطبیق کلمه sqlite/sqlite3 در allowlist فایل backup یا قواعد مسدودسازی فقط برای نگهداری/دانلود امن فایل قدیمی است؛ هیچ SQLite connection در runtime باز نمی‌شود.
- حذف فایل دیتابیس اصلی بر عهده مهاجرت گذاشته نشده و برای اجرا لازم نیست.

## ۱۰. نصب روی cPanel

راهنمای مرحله‌به‌مرحله: [../CPANEL-DEPLOY.md](../CPANEL-DEPLOY.md).

خلاصه: DB خالی + user در cPanel → config بیرون public_html → استخراج پروژه با فایل‌های مخفی → فرم HTTPS `setup-mysql.php` و کلید تصادفی → بررسی گزارش ۱۹ جدول → حذف setup/خالی‌کردن token → ورود با همان حساب قبلی.

نیاز به root، SSH، Composer، Node، Python یا mysqldump در هاست وجود ندارد. حداقل هدف MariaDB10.6 یا MySQL8.0.16 و PHP8.2 است. نسخه و محدودیت واقعی میهن‌وب‌هاست را تأیید کنید. نصب اصلی و زیرپوشه از نظر مسیر Apache آزمون شده‌اند.

## ۱۱. فایل‌های جدید مهم

- `app/Config.php`، `MysqlPDO.php`، `NativeStatement.php`
- `app/DataArchive.php`، `Installer.php`
- `database/archive-schema.json`
- `config-example/booking-config.example.php` ــ فقط placeholder، بدون رمز واقعی
- `setup-mysql.php`
- `scripts/mysql-bootstrap.php`، `scripts/migrate-mysql.php`
- `tools/export_sqlite.py` ــ فقط محیط توسعه
- `migration/source-v16.mbbackup` و manifest آن
- `migration/pre-mysql-consistent.sqlite` و SHA-256
- `tests/mysql-test-bootstrap.php`، `mysql_safety_regression.php`، `http_regression.py`
- `.htaccess`های محافظت پوشه‌های جدید
- گزارش‌ها و evidenceهای این پوشه؛ فهرست کامل در CHANGES.

## ۱۲. کارهای دستی باقی‌مانده و محدودیت‌ها

1. ساخت DB/user واقعی و واردکردن credentials در فایل خصوصی؛ این مشخصات در اختیار ما نبود.
2. اگر منبع زنده جدیدتر است، توقف نوشتن نسخه SQLite و تهیه snapshot نهایی؛ هیچ delta بعد از snapshot خودکار منتقل نمی‌شود.
3. استقرار و اجرای setup روی هاست واقعی، کنترل count/hash گزارش، تست staging و سپس فعال‌کردن سایت و Cron/webhook.
4. خالی‌کردن SETUP_TOKEN و حذف setup؛ خارج‌کردن ZIP آپلودی و آرشیوهای خصوصی از دسترس عمومی.
5. تنظیم HTTPS، مجوز پوشه‌ها، محدودیت آپلود/timeout و Cron با مسیر PHP واقعی هاست.
6. backup مستقل فایل‌های رسید، asset و کلید؛ خود دیتابیس این فایل‌ها را شامل نمی‌شود.
7. بررسی عملی بله‌پی/SMS در سرویس‌دهنده خودتان. هیچ پرداخت/ارسال واقعی در این کار انجام نشد.
8. نسخه‌های قدیمی‌تر از schema16، جدول/ستون سفارشی یا آرشیو غایب نیاز به بررسی جدا دارد؛ importer به جای حذف/حدس، متوقف می‌شود.
9. Restore فقط درخواست‌های همین نصب را قفل می‌کند؛ نصب دیگر، phpMyAdmin و نویسنده‌های بیرونی باید متوقف باشند. restore/importهای بزرگ ممکن است با محدودیت shared hosting برخورد کنند و تست ظرفیت حجیم انجام نشده است.
10. MySQL8 از نظر syntax هدف سازگاری است ولی اینجا مستقلاً اجرا نشده؛ نتیجه تست اجرایی مربوط به MariaDB مشخص‌شده است. برای Production بدون staging، ضمانت بی‌خطایی مطلق داده نمی‌شود.

**جمع‌بندی:** از ۷۷ رکورد منبع موجود، هیچ داده‌ای از دست نرفته و fingerprint تمام ۱۹ جدول مقصد آزمایشی برابر است. نسخه اصلی و کلید حفظ شده‌اند؛ برنامه با backend MySQL/MariaDB و بدون افزونه SQLite اجرا و مسیر نصب بدون SSH عملاً آزمون شده است.

# تغییرات SQL و قراردادهای سازگاری

## اتصال و transaction

- `sqlite:`، DB_PATH، PRAGMA foreign_keys/busy_timeout/journal_mode/synchronous و مهاجرت خودکار روی هر request از `app/Database.php` خارج شدند.
- اتصال مرکزی `mysql:host=...;port=...;dbname=...;charset=utf8mb4` با exception mode، FETCH_ASSOC و **emulate_prepares=false** است.
- SQL mode سخت‌گیرانه با `ONLY_FULL_GROUP_BY` حفظ می‌شود؛ برای پنهان‌کردن ناسازگاری، strict mode خاموش نشده است.
- `BEGIN IMMEDIATE` به تراکنش واقعی PDO و قفل نام‌دار محدود به همین DB تبدیل شد. عملیات رزرو/تغییر زمان‌بندی با همان callback فعلی سری می‌شوند. قفل در finally آزاد و rollback با PDO انجام می‌شود.
- READ COMMITTED برای تراکنش‌های برنامه؛ snapshot پشتیبان به طور موقت REPEATABLE READ است.
- قفل مشترک طول درخواست و قفل انحصاری Restore مانع نوشتن هم‌زمان مسیرهای خود برنامه/Cron هنگام restore است. قفل session قبل از قفل دیتابیس گرفته می‌شود تا restore با درخواست هم‌زمان یک نشست deadlock نسازد.
- `PDO::lastInsertId()` حفظ شد؛ شناسه‌ها دوباره تولید نمی‌شوند.

## native prepared statements و پارامتر تکراری

پروژه موجود در تعداد زیادی query از `:now`، `:q` و دیگر پارامترها چندبار استفاده می‌کند. PDO MySQL با prepare واقعی این الگو را مستقیم نمی‌پذیرد. دو کلاس کوچک `MysqlPDO` و `NativeStatement` اضافه شد تا نام‌های تکراری در SQL به placeholderهای یکتا تبدیل و **همان مقادیر bind** شوند؛ هیچ مقدار داده داخل SQL interpolate نمی‌شود.

```sql
-- کد فراخواننده همچنان همین قرارداد را دارد:
VALUES(:name,:phone,:now,:now)
-- PDO به صورت داخلی دریافت می‌کند:
VALUES(:name,:phone,:now,:_mysql_repeat_now_2)
```

lexer رشته‌های quoted، identifier و comment را تغییر نمی‌دهد. execute، bindValue و bindParam پوشش داده شده‌اند؛ عدد/null/bool با نوع صحیح bind می‌شوند و LIMIT پارامتری از خطای رشته‌ای native MySQL مصون است.

## UPSERT و idempotency

| محل | قبل | بعد و دلیل |
|---|---|---|
| `api/submit.php` و `app/BalePayService.php` | `ON CONFLICT(phone) DO UPDATE ... excluded.name` | `ON DUPLICATE KEY UPDATE name=VALUES(name),updated_at=VALUES(updated_at)`؛ ID و created_at مشتری قبلی حفظ می‌شوند |
| `app/Settings.php` | `ON CONFLICT(setting_key)` | ON DUPLICATE KEY UPDATE؛ مقدار، نوع و ثبت ویرایش حفظ شده |
| `app/RateLimiter.php` | `ON CONFLICT(action,subject_hash)` | UPSERT روی همان کلید مرکب؛ پنجره، تعداد و زمان مسدودی حفظ شده |
| `app/ScheduleService.php` | `INSERT OR IGNORE` برای بستن slot | `INSERT ... ON DUPLICATE KEY UPDATE id=id`؛ فقط duplicate بی‌اثر می‌شود، داده نامعتبر خطا می‌دهد |
| `app/ScheduleService.php` | `ON CONFLICT(override_date)` | UPSERT برای close-day و shift موقت، روی همان unique key |
| `app/SmsService.php` | `INSERT OR IGNORE` برای idempotency key | duplicate-only no-op؛ rowCount صفر در تکرار مانع صف‌سازی دوباره است |

`INSERT IGNORE` عمومی و `REPLACE` مخرب استفاده نشده‌اند؛ FK، truncation و CHECK error نباید پنهان شوند. `VALUES(column)` برای سازگاری مشترک MariaDB/MySQL استفاده شده؛ MySQL 8 آن را پشتیبانی می‌کند ولی در نسخه‌های جدید deprecated است و هنگام ارتقای بعدی باید بازبینی شود.

## تاریخ، گزارش و sorting

- `appointment_date || ' ' || start_time` در query یادآوری پیامک → `CONCAT(appointment_date,' ',start_time)`؛ روی MySQL، `||` بدون این اصلاح عملگر OR است و یادآوری اشتباه ایجاد می‌کند. تست ۳۰/۹۰ دقیقه خطا را آشکار کرد و پس از اصلاح گذشت.
- `DATE(created_at)` و `DATE(COALESCE(...))`، `COALESCE` و SUM/COUNT موجود با MySQL سازگارند و بی‌دلیل تغییر نکردند.
- `GROUP BY c.id` همراه ستون‌های غیرتجمیعی در Dashboard و مشتریان، به group-by کامل ستون‌های انتخاب‌شده تبدیل شد تا روی MariaDB و MySQL با ONLY_FULL_GROUP_BY معتبر باشد.
- ترتیب مشتریان و نوبت‌ها یک tie-breaker شناسه دارد تا timestampهای برابر، pagination را بی‌ثبات نکنند.
- LIMIT/OFFSET موجود یا از عدد اعتبارسنجی‌شده ساخته می‌شوند یا native bind عددی دارند؛ sort از allowlist می‌آید.
- تاریخ جلالی و محاسبات PHP دست‌نخورده‌اند. زمان جلسه MySQL `+03:30` است و نیاز به نصب timezone tables سرور نیست. فیلدهای UTC بله‌پی همچنان با gmdate تولید می‌شوند؛ به تهران تبدیل نشده‌اند.

## Schema: ۱۹ جدول و ۳۸ ایندکس صریح

- تمام جدول‌ها InnoDB، utf8mb4 و collation پیش‌فرض utf8mb4_unicode_ci هستند.
- IDهای auto و FKهای متناظر `BIGINT UNSIGNED` شدند؛ به جای کوچک‌کردن بی‌دلیل به INT، ظرفیت شناسه‌های SQLite 64-bit حفظ شد.
- integerهای عمومی و مبالغ صحیح تومان/ریال BIGINT ماندند تا گردکردن float و overflow محدود INT رخ ندهد. REAL در schema این پروژه وجود نداشت.
- booleanهای CHECK 0/1 به TINYINT(1) تبدیل شدند؛ سایر محدودیت‌های دامنه CHECK حفظ شده‌اند.
- نام/username/شناسه‌های متنی و ستون‌های قابل ایندکس VARCHAR با طول متناسب شدند؛ توضیحات/JSON/لاگ/secretهای متنی LONGTEXT ماندند. طول بیش از ظرفیت به خطا و rollback منجر می‌شود، نه truncate خاموش.
- username از NOCASE به collation غیرحساس به حروف جدول منتقل شد. کلیدهای ماشینی مثل setting_key، token/hash، شماره تلفن، tracking_code، idempotency_key و storage_path collation دودویی دارند تا ادغام case-insensitive ناخواسته رخ ندهد. تفاوت Unicode collation با SQLite برای مقایسه نام‌های انسانی طبیعی است؛ داده فعلی بدون collision منتقل شده است.
- تاریخ‌ها VARCHAR با طول مشخص مانده‌اند: YYYY-MM-DD، HH:MM و YYYY-MM-DD HH:MM:SS. **تبدیل به TIME/DATETIME عمداً انجام نشد** چون قرارداد HH:MM در API و مقایسه‌های رشته‌ای باید حفظ شود؛ TIME رشته HH:MM:SS برمی‌گرداند. مقادیر nullable/رشته خالی قبلی نیز نباید عوض شوند.
- JSON متن باقی ماند، نه JSON native؛ این کار whitespace، encoding، نوع برگشتی PDO و JSONهای تاریخی را بی‌دلیل تغییر نمی‌دهد. MySQL و MariaDB پیاده‌سازی JSON متفاوت دارند.
- نام جدول و ستون موجود تغییر نکرد؛ فقط ۳ ستون تولیدشده داخلی `_mysql_active_slot` اضافه شد. importer/exporter این ستون‌های محاسباتی را داده اصلی حساب نمی‌کند.
- FKها و ON DELETE RESTRICT/CASCADE/SET NULL مطابق schema فعلی حفظ شده‌اند. schema اولیه فقط روی دیتابیس خالی اجرا می‌شود؛ CREATE INDEX IF NOT EXISTS به CREATE INDEX سازگار مشترک تبدیل شده است.

### ایندکس‌های شرطی

MySQL WHERE در CREATE INDEX ندارد. برای حفظ رفتار دقیق:

```sql
-- appointments
_mysql_active_slot TINYINT GENERATED ALWAYS AS (
  CASE WHEN status NOT IN ('rejected','cancelled','expired') THEN 1 ELSE NULL END
) STORED
CREATE UNIQUE INDEX uq_appointments_exact_slot
  ON appointments(appointment_date,start_time,_mysql_active_slot);
```

- `blocked_times`: پرچم فقط وقتی block_type='slot' است ۱ می‌شود؛ UNIQUE(start,end,type,flag).
- `bale_payment_intents`: پرچم فقط برای created/sending/sent برابر ۱ است؛ UNIQUE(date,time,flag).
- `charge_id IS NOT NULL`: unique عادی MySQL همان رفتار چند NULL را دارد.
- NULL در unique اجازه چند رکورد تاریخی لغوشده/ردشده را می‌دهد، اما active slot فقط یک‌بار ثبت می‌شود. رزرو هم‌زمان HTTP نیز آزمون شد.

## متادیتا، خطا و scripts

- sqlite_master و PRAGMA table_info/index_list در ابزار audit و تست‌ها → information_schema و SHOW COLUMNS/SHOW INDEX.
- sqlite integrity/FK check در Production → checksum/count در archive، کنترل FK با joinهای متادیتایی و تأیید engine/schema.
- تشخیص duplicate مبتنی بر متن `unique` → کد MySQL **1062** در PDOException.
- PDOException زیرکلاس RuntimeException است؛ catchهای پنل/API اصلاح شدند تا exception خام SQL به کاربر بازگردانده نشود.
- migrationهای تاریخی بازسازی‌کننده/حذف‌کننده جدول‌ها دیگر روی هر درخواست اجرا نمی‌شوند. فایل اصلی آنها در ZIP اولیه حفظ است. نسخه تحویلی فقط schema فعلی 16 را با انتقال دقیق می‌پذیرد، نه ارتقای حدسی نسخه‌های قدیمی.

## اسکن وابستگی باقی‌مانده

runtime فراخوانی SQLite/PDO SQLite/PRAGMA/VACUUM ندارد. نام پسوندهای sqlite/sqlite3/db فقط در محافظت مسیر، نمایش/دانلود آرشیو قدیمی و تست‌های تشخیص عدم وجود افزونه دیده می‌شود؛ هیچ فایل قدیمی به عنوان دیتابیس Production باز نمی‌شود. Python exporter آفلاین تنها ابزار فعال وابسته به SQLite است.

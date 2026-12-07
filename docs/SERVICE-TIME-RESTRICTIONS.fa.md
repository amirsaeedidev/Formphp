# محدودیت ساعتی خدمت و مدت‌زمان انعطاف‌پذیر (نسخه ساختار ۱۷)

این سند قابلیت‌های اضافه‌شده به بخش «خدمات» را توضیح می‌دهد:

1. **محدودیت ساعتی برای هر خدمت** — هر خدمت می‌تواند یک یا چند بازه ساعتی مجاز داشته باشد (مثلاً «ماساژ تخصصی» فقط ۱۰:۰۰ تا ۱۴:۰۰).
2. **مدت‌زمان انعطاف‌پذیر** — `duration_minutes` با گزینه‌های آماده ۳۰/۶۰/۹۰/۱۲۰ دقیقه و ورود دستی؛ خدمت نیم‌ساعته با گام نیم‌ساعت و خدمت دوساعته با گام دوساعت نمایش داده می‌شود.
3. **منطق یکپارچه ساخت اسلات** — ساعات کاری روز × محدودیت ساعتی خدمت × (مدت + بافر).

---

## ۱) تغییر دیتابیس

یک ستون جدید به جدول `services` اضافه شد:

```sql
ALTER TABLE `services`
    ADD COLUMN `allowed_time_ranges` LONGTEXT NULL;
```

مقدار این ستون یک فهرست JSON از بازه‌های ساعتی **روزانه** است:

```json
[
  {"start": "10:00", "end": "14:00"},
  {"start": "16:00", "end": "18:00"}
]
```

| مقدار ستون | معنی |
|---|---|
| `NULL` یا فهرست خالی | خدمت **محدودیت ساعتی ندارد** و مثل قبل از تمام ساعات کاری استفاده می‌کند |
| فهرست یک یا چند بازه | خدمت فقط داخل اشتراک این بازه‌ها با ساعات کاری آن روز قابل رزرو است |

قواعد ذخیره‌شده:

- فرمت هر ساعت `HH:MM` و معتبر (`00:00` تا `23:59`)؛ رقم فارسی/عربی به رقم لاتین تبدیل می‌شود.
- `start < end`؛ بازه‌ای که از نیمه‌شب عبور کند پشتیبانی نمی‌شود (مثل خود شیفت‌های کاری که `shift_start < shift_end` دارند). چنین خدمتی را به دو بازه در دو روز کاری تقسیم کنید.
- بازه‌های هم‌پوشان یا چسبیده **merge** می‌شوند (`10–12` و `11–14` → `10–14`) تا اسلات تکراری ساخته نشود.
- حداکثر ۶ بازه برای هر خدمت (`ScheduleRules::MAX_TIME_RANGES`).
- پایان بازه **انحصاری** است: در بازه `10:00–14:00` آخرین شروع ممکن `13:00` است (برای خدمت ۶۰ دقیقه‌ای)، چون نوبت باید کامل داخل بازه تمام شود.

`database/schema.sql` (نصب تازه) و `database/archive-schema.json` (قالب پشتیبان/بازیابی) هم‌زمان به‌روز شدند؛ نسخه ساختار از **۱۶ به ۱۷** تغییر کرد.

---

## ۲) راه‌های ارتقا

### الف) خودکار (پیشنهادی)
بعد از جایگزینی کد، **اولین درخواست** به سایت ارتقا را انجام می‌دهد: `app/bootstrap.php` قبل از `Database::assertReady()` متد `App\SchemaUpgrades::ensure()` را صدا می‌زند. این ارتقا:

- فقط **اضافی** است (ADD COLUMN + ثبت نسخه ۱۷)؛ هیچ جدول، ستون یا رکوردی حذف یا بازنویسی نمی‌شود.
- **idempotent** است؛ اجرای دوم هیچ کاری نمی‌کند.
- داخل `Database::exclusive()` اجرا می‌شود تا با بازیابی/نگهداری هم‌زمان تداخل نکند.

برای غیرفعال‌کردن ارتقای خودکار (مثلاً وقتی کاربر MySQL حق `ALTER` ندارد) متغیر محیطی `DB_AUTO_UPGRADE=0` را تنظیم کنید؛ در این حالت سایت با پیام روشن «دستور `php scripts/upgrade-schema.php` را اجرا کنید» متوقف می‌شود و جزئیات در `storage/logs/app-*.log` ثبت می‌گردد.

### ب) اسکریپت CLI

```bash
php scripts/upgrade-schema.php
```

خروجی نمونه (اجرای واقعی):

```json
{
    "ok": true,
    "version_before": 16,
    "version_after": 17,
    "applied": ["services.allowed_time_ranges", "schema_migrations:17"],
    "services_columns": ["id","name","price_toman","pricing_mode","deposit_percent","duration_minutes","buffer_minutes","description","image_path","active","deleted_at","created_at","updated_at","allowed_time_ranges"]
}
```

### ج) SQL دستی
فایل `migration/2026-10-10-service-time-restrictions-v17.sql` همان دو دستور را به‌صورت idempotent دارد (برای phpMyAdmin/MySQL CLI).

### د) پشتیبان‌های نسخه ۱۶
فایل‌های `*.mbbackup` که با نسخه ۱۶ ساخته شده‌اند ستون جدید را ندارند، بنابراین مستقیم قابل بازیابی نیستند و با پیام راهنما رد می‌شوند:

> این پشتیبان با نسخه ۱۶ ساخته شده است؛ برای نسخه ۱۷ با دستور `php scripts/upgrade-archive.php` تبدیلش کنید.

تبدیل آفلاین (بدون دیتابیس):

```bash
php scripts/upgrade-archive.php migration/source-v16.mbbackup migration/source-v17.mbbackup
```

- مقدارها دست‌نخورده می‌مانند؛ ستون جدید برای همه خدمت‌ها `NULL` (= بدون محدودیت ساعتی) پر می‌شود.
- `schema_migrations` یک ردیف نسخه ۱۷ می‌گیرد (چون `DataArchive::load()` بعد از import نسخه را دوباره بررسی می‌کند).
- هر دو checksum (کل فایل و هر جدول) دوباره محاسبه می‌شوند؛ نتیجه `DataArchive::inspect()` را پاس می‌کند و با `php scripts/migrate-mysql.php <file>` یا از پنل قابل بازیابی است.
- اثر انگشت جدول `services` (تعداد + SHA-256) قبل و بعد از تبدیل یکسان می‌ماند، چون `allowed_time_ranges` در انتهای فهرست ستون‌ها قرار گرفته است.

> نکته عملیاتی: تا وقتی ارتقای ساختار انجام نشده، پشتیبان‌گیری جدید ممکن نیست (`DataArchive::assertSchema` ستون‌ها را با نسخه ۱۷ مقایسه می‌کند). پس ترتیب درست این است: **به‌روزرسانی کد → ارتقای ساختار → پشتیبان‌گیری تازه**.

---

## ۳) منطق ساخت اسلات

مسیر محاسبه در `app/AvailabilityService.php::getSlots()`:

1. خدمت فعال خوانده می‌شود (`assertBookable`) و `duration_minutes` + `buffer_minutes` → `occupiedMinutes`.
2. `ScheduleRules::normalizeTimeRanges()` مقدار `allowed_time_ranges` را اعتبارسنجی، مرتب و merge می‌کند.
3. `workingShifts($date)` ساعات کاری روز را می‌دهد (override تاریخ > برنامه هفتگی؛ روز تعطیل → بدون اسلات).
4. `ScheduleRules::intersectWindows($shifts, $allowed)` **اشتراک** ساعات کاری با بازه‌های خدمت را حساب می‌کند. اگر خدمت محدودیت نداشته باشد، همان شیفت‌ها بدون تغییر برمی‌گردند.
5. برای هر پنجره، `ScheduleRules::slotInterval()` گام شروع‌ها را تعیین می‌کند و `ScheduleRules::startTimes()` شروع‌ها را می‌سازد؛ شرط پایان مثل قبل `start + duration + buffer ≤ end` است.
6. گذشته‌بودن، تداخل با نوبت/بلاک/فاکتور بله و `pricing_mode = call` دقیقاً با منطق قبلی بررسی می‌شوند.

### گام اسلات‌ها (`slotInterval`)

```php
ScheduleRules::slotInterval(?int $shiftInterval, int $durationMinutes, bool $restricted): int
```

| حالت | گام | دلیل |
|---|---|---|
| بدون محدودیت ساعتی | `slot_interval_minutes` همان شیفت | رفتار فعلی دست‌نخورده می‌ماند؛ شبکه اسلات پنل مدیریت و فرم عمومی یکسان می‌ماند |
| با محدودیت ساعتی | برابر `duration_minutes` خدمت | پنجره متعلق به خود خدمت است؛ خدمت ۳۰ دقیقه‌ای نیم‌ساعتی و خدمت ۱۲۰ دقیقه‌ای دوساعته نمایش داده می‌شود |

### مثال‌های واقعی (ساعات کاری ۰۹:۰۰–۱۸:۰۰ با گام ۶۰ دقیقه)

| خدمت | مدت | بافر | محدودیت ساعتی | اسلات‌های تولیدشده |
|---|---|---|---|---|
| اصلاح سر | ۶۰ | ۰ | ندارد | ۰۹:۰۰ … ۱۷:۰۰ (۹ اسلات ساعتی، مثل قبل) |
| ماساژ تخصصی | ۶۰ | ۰ | ۱۰–۱۴ | ۱۰:۰۰، ۱۱:۰۰، ۱۲:۰۰، ۱۳:۰۰ |
| اپیلاسیون نیم‌ساعته | ۳۰ | ۰ | ۱۰–۱۲ و ۱۶–۱۸ | ۱۰:۰۰، ۱۰:۳۰، ۱۱:۰۰، ۱۱:۳۰ ‖ ۱۶:۰۰، ۱۶:۳۰، ۱۷:۰۰، ۱۷:۳۰ |
| کراتینه دوساعته | ۱۲۰ | ۱۵ | ۱۰–۱۶ | ۱۰:۰۰–۱۲:۰۰ و ۱۲:۰۰–۱۴:۰۰ (۱۴:۰۰ رد می‌شود چون ۱۴:۰۰+۲:۱۵ از ۱۶:۰۰ بیرون می‌زند) |
| با بافر | ۶۰ | ۳۰ | ۱۰–۱۳ | ۱۰:۰۰، ۱۱:۰۰ (۱۲:۰۰ رد می‌شود: ۱۲:۰۰+۱:۳۰ > ۱۳:۰۰) |
| خارج از ساعات کاری | ۶۰ | ۰ | ۱۹–۲۱ | هیچ اسلاتی ساخته نمی‌شود و `capacityStatus` برابر `closed` است |

---

## ۴) پنل مدیریت خدمات (`/zpanel/catalog.php`)

### فرم افزودن/ویرایش خدمت
- **مدت خدمت**: انتخاب از گزینه‌های آماده `۳۰ دقیقه (نیم‌ساعت)`، `۶۰ دقیقه (یک ساعت)`، `۹۰ دقیقه (یک و نیم ساعت)`، `۱۲۰ دقیقه (دو ساعت)` و `مدت دلخواه…`. با انتخاب «مدت دلخواه» فیلد عددی ۵ تا ۷۲۰ دقیقه (گام ۵) باز می‌شود؛ تایپ عدد دلخواه، انتخابگر را به‌صورت خودکار روی «مدت دلخواه» می‌گذارد.
- زیر فیلد مدت، یک توضیح زنده فارسی نمایش داده می‌شود که اثر مدت و بافر بر گام ساعت‌های آزاد را توضیح می‌دهد.
- **محدودیت ساعتی**: چک‌باکس «این خدمت محدود به ساعات خاصی است». با فعال‌شدن، یک بازه پیش‌فرض (۱۰:۰۰ تا ۱۴:۰۰) اضافه می‌شود و می‌توان تا ۶ بازه افزود یا حذف کرد. هر ردیف دو ورودی `type="time"` (با `step="900"`) دارد و یک پیش‌نمایش زنده فارسی زیر آن نوشته می‌شود.
- اعتبارسنجی سمت کلید: خالی‌بودن هر دو ساعت، فرمت نامعتبر `HH:MM`، و `start ≥ end` قبل از ارسال جلوی فرم را می‌گیرند و پیام فارسی در toast نمایش داده می‌شود.
- **اعتبارسنجی سمت سرور** (`admin/api/catalog.php::normalizeAllowedTimeRanges`) مستقل از مرورگر اجرا می‌شود و همان موارد را با کد `422` رد می‌کند؛ مقدار نهایی به‌صورت JSON نرمال‌شده (مرتب + merge شده) ذخیره می‌شود.
- ثبت تغییرات در `Audit::log` با کلید `allowed_time_ranges` هم اضافه شد.

### جدول خدمات
ستون جدید «ساعت‌های مجاز» اضافه شد: بازه‌ها با برچسب سبز و رقم فارسی (مثلاً `۱۰:۰۰ تا ۱۲:۰۰ و ۱۶:۰۰ تا ۱۸:۰۰`) و برای خدمت بدون محدودیت عبارت «تمام ساعات کاری».

---

## ۵) فرم رزرو عمومی

- روی هر کارت خدمت، علاوه بر مدت (با برچسب خوانا مثل «۲ ساعت» یا «۳۰ دقیقه»)، یک خط «ساعت مجاز: …» یا «در تمام ساعات کاری» نمایش داده می‌شود.
- زیر بخش انتخاب خدمت، یک یادداشت زنده (`#serviceNote`) مدت، بافر، بازه‌های مجاز و گام ساعت‌های آزاد را توضیح می‌دهد.
- اسلات‌ها **گروه‌بندی‌شده بر اساس بازه** رندر می‌شوند: قبل از هر پنجره یک نوار «بازه ۱۰:۰۰ تا ۱۲:۰۰» با برچسب «محدود به ساعات خدمت» و «هر نوبت ۳۰ دقیقه» قرار می‌گیرد. برای خدمت بدون محدودیت و تک‌پنجره، هیچ نوار اضافی نمایش داده نمی‌شود تا ظاهر قبلی حفظ شود.
- هر کارت ساعت، ساعت پایان نوبت را هم نشان می‌دهد (`10:00 تا 10:30`).
- حالت‌های خالی تفکیک شدند: «بازه ساعتی این خدمت با ساعات کاری هم‌پوشانی ندارد»، «ساعت‌های این روز گذشته است»، «ظرفیت این روز تکمیل است» و خطای دریافت ساعت‌ها.
- اسلات‌های گذشته و رزروشده مثل قبل غیرفعال/خاکستری می‌مانند؛ `pricing_mode = call` هم بدون تغییر کار می‌کند.
- همه متن‌ها فارسی و چیدمان کل صفحات `dir="rtl"` است.

---

## ۶) قرارداد API

### `GET /api/config.php`
به هر خدمت این کلیدها اضافه شد:

```json
{
  "id": 3,
  "name": "اپیلاسیون نیم‌ساعته",
  "duration_minutes": 30,
  "buffer_minutes": 0,
  "duration_label": "۳۰ دقیقه",
  "allowed_time_ranges": [{"start": "10:00", "end": "12:00"}, {"start": "16:00", "end": "18:00"}],
  "allowed_time_ranges_label": "۱۰:۰۰ تا ۱۲:۰۰ و ۱۶:۰۰ تا ۱۸:۰۰",
  "time_note": "هر نوبت ۳۰ دقیقه؛ فقط بین ۱۰:۰۰ تا ۱۲:۰۰ و ۱۶:۰۰ تا ۱۸:۰۰ قابل رزرو است.",
  "pricing_mode": "fixed",
  "price_toman": 180000,
  "deposit_toman": 0
}
```

### `GET /api/slots.php?date=YYYY-MM-DD&service_id=N`
علاوه بر `slots`، این کلیدها اضافه شدند (خروجی واقعی):

```json
{
  "success": true,
  "date": "2026-10-11",
  "slot_interval_minutes": 30,
  "has_time_restriction": true,
  "allowed_time_ranges_label": "۱۰:۰۰ تا ۱۲:۰۰ و ۱۶:۰۰ تا ۱۸:۰۰",
  "windows": [
    {"start": "10:00", "end": "12:00", "label": "۱۰:۰۰ تا ۱۲:۰۰"},
    {"start": "16:00", "end": "18:00", "label": "۱۶:۰۰ تا ۱۸:۰۰"}
  ],
  "service": {"id": 3, "name": "اپیلاسیون نیم‌ساعته", "duration_minutes": 30, "buffer_minutes": 0, "slot_interval_minutes": 30, "has_time_restriction": true, "allowed_time_ranges": [{"start": "10:00", "end": "12:00"}, {"start": "16:00", "end": "18:00"}], "allowed_time_ranges_label": "۱۰:۰۰ تا ۱۲:۰۰ و ۱۶:۰۰ تا ۱۸:۰۰"},
  "slots": [
    {"time": "10:00", "end_time": "10:30", "available": true, "state": "available", "is_past": false,
     "service_id": 3, "service": "اپیلاسیون نیم‌ساعته", "pricing_mode": "fixed",
     "price_toman": 180000, "deposit_toman": 0,
     "duration_minutes": 30, "buffer_minutes": 0, "slot_interval_minutes": 30,
     "window_start": "10:00", "window_end": "12:00", "window_label": "۱۰:۰۰ تا ۱۲:۰۰",
     "has_time_restriction": true,
     "allowed_time_ranges": [{"start": "10:00", "end": "12:00"}, {"start": "16:00", "end": "18:00"}],
     "allowed_time_ranges_label": "۱۰:۰۰ تا ۱۲:۰۰ و ۱۶:۰۰ تا ۱۸:۰۰"}
  ]
}
```

کلیدهای قبلی (`time`, `end_time`, `available`, `state`, `is_past`, `service_id`, `service`, `pricing_mode`, `price_label`, `price_toman`, `deposit_toman`) بدون تغییر باقی مانده‌اند، بنابراین هر مصرف‌کننده قدیمی هم کار می‌کند.

### `POST /zpanel/api/catalog.php`
فیلدهای جدید درخواست `action=save`:

| فیلد | نوع | توضیح |
|---|---|---|
| `time_restriction_enabled` | `0/1` | فعال‌بودن محدودیت ساعتی |
| `allowed_time_ranges` | آرایه `{start,end}` | بازه‌ها؛ برای حذف محدودیت، چک‌باکس را بردارید (یا `[]` با `time_restriction_enabled=0`) |

پاسخ موفق، مقدار نرمال‌شده ذخیره‌شده را برمی‌گرداند: `{"success":true,"message":"خدمت ذخیره شد.","allowed_time_ranges":[{"start":"10:00","end":"14:00"}]}`.

---

## ۷) تضمین‌های سازگاری

- خدمت بدون `allowed_time_ranges` **دقیقاً** مثل قبل اسلات می‌گیرد (همان گام شیفت، همان ساعت‌ها)؛ این موضوع با آزمون‌های قدیمی `schedule_regression` و `platform_enhancements_regression` بدون هیچ تغییری در انتظارهایشان تأیید شده است.
- بافر، تداخل نوبت‌ها، `blocked_times`، فاکتورهای باز بله‌پی، اسلات‌های گذشته، `pricing_mode = call`، سقف روزهای رزرو عمومی و advance booking بدون تغییر باقی مانده‌اند.
- `assertSlotAvailable()` (که `api/submit.php`، تغییر زمان در پنل و `BalePayService` از آن استفاده می‌کنند) اکنون محدودیت ساعتی را هم **الزام** می‌کند؛ یعنی ساعت خارج از بازه در سمت سرور هم رد می‌شود، نه فقط در UI. پیام‌های خطای فارسی تفکیک شده‌اند:
  - «در این روز، بازه ساعتی مجاز این خدمت با ساعات کاری هم‌پوشانی ندارد.»
  - «این ساعت خارج از بازه مجاز این خدمت است؛ ساعت دیگری انتخاب کنید.»
  - «این ساعت با الگوی نوبت‌دهی این خدمت نمی‌سازد؛ ساعت دیگری انتخاب کنید.»
  - «این ساعت دیگر در دسترس نیست؛ ساعت دیگری انتخاب کنید.»
- مقدار نامعتبر در ستون (مثلاً JSON خراب) به‌جای «بازکردن همه ساعات»، با خطای روشن فارسی متوقف می‌شود: «محدودیت ساعتی خدمت «…» نامعتبر است؛ …».
- تقویم ادمین (`capacityStatus`) و صفحه زمان‌بندی بدون تغییر کار می‌کنند؛ ظرفیت روزانه حالا بر اساس اسلات‌های واقعی همان خدمت (با احتساب محدودیت) حساب می‌شود.

---

## ۸) آزمون‌ها

فایل جدید: `tests/service_time_restriction_regression.php` (۷۴ بررسی).

```bash
# فقط روی دیتابیس دورریختنی booking_test_*
export DB_HOST=127.0.0.1 DB_PORT=3306 DB_USER=<user> DB_PASS=<pass>
DB_TEST_NAME=booking_test_time php tests/service_time_restriction_regression.php
```

پوشش: نسخه ۱۷ و ارتقای خودکار/CLI از ۱۶ و idempotent بودن آن، نرمال‌سازی و merge بازه‌ها، رقم فارسی، رد بازه معکوس/نیمه‌پر/نامعتبر/بیش از حد، اسلات‌های نیم‌ساعته و دوساعته، اثر بافر، پنجره خارج از ساعات کاری، بستن روز و override موقت، رد سمت سرور ساعت خارج از بازه، تداخل نوبت موجود، اسلات گذشته، `pricing_mode = call`، payload عمومی `getActiveServices`، ستون جدید در جدول ادمین و قالب پشتیبان نسخه ۱۷.

نتیجه اجرای واقعی در محیط آزمون (PHP 8.4 + MariaDB 11.8):

| مجموعه | نتیجه |
|---|---|
| `tests/schedule_regression.php` | ۲۵ PASS — All schedule regression checks passed |
| `tests/platform_enhancements_regression.php` | ۲۸ PASS — All platform enhancement regression checks passed |
| `tests/bale_payment_regression.php` | ۱۹ PASS — All Bale Pay and configurable-day regression checks passed |
| `tests/mysql_safety_regression.php` | ۲۱ PASS — All MySQL safety regression checks passed |
| `tests/sms_http_transport_regression.php` | ۳۱ PASS |
| `tests/service_time_restriction_regression.php` | ۷۴ PASS — All service time-restriction regression checks passed |

علاوه بر آزمون‌های CLI، مسیر واقعی HTTP هم راستی‌آزمایی شد: ورود به `/zpanel/`، ساخت/ویرایش خدمت محدود از طریق همان فرم و `admin/api/catalog.php`، و رندر فرم عمومی (کارت خدمت، گروه‌بندی بازه‌ها و اسلات‌های نیم‌ساعته) روی سرور `php -S`.

> `tests/sms_provider_regression.php` و `tests/sms_queue_regression.php` در برخی بررسی‌های SOAP2 در این محیط sandbox رد می‌شوند؛ همان ردشدن‌ها روی **کد دست‌نخورده اولیه** هم دقیقاً یکسان است و به این تغییر ربطی ندارد.

---

## ۹) فهرست فایل‌ها

### فایل‌های جدید
| فایل | نقش |
|---|---|
| `app/SchemaUpgrades.php` | ارتقای ساختاری اضافه‌ای و idempotent (۱۶ → ۱۷) و نگهبان نسخه |
| `scripts/upgrade-schema.php` | ارتقای دیتابیس زنده از CLI |
| `scripts/upgrade-archive.php` | تبدیل پشتیبان `*.mbbackup` نسخه ۱۶ به ۱۷ (آفلاین) |
| `migration/2026-10-10-service-time-restrictions-v17.sql` | معادل SQL دستی ارتقا |
| `tests/service_time_restriction_regression.php` | آزمون رگرسیون قابلیت جدید |
| `docs/SERVICE-TIME-RESTRICTIONS.fa.md` | همین سند |

### فایل‌های تغییرکرده
| فایل | تغییر |
|---|---|
| `database/schema.sql` | ستون `allowed_time_ranges` در جدول `services` |
| `database/archive-schema.json` | افزودن ستون جدید به فهرست ستون‌های `services` |
| `app/ScheduleRules.php` | `normalizeTimeRanges`, `intersectWindows`, `slotInterval`, `minutes`, `fromMinutes`, `formatTimeRanges`, `MAX_TIME_RANGES` |
| `app/AvailabilityService.php` | ساخت اسلات بر اساس اشتراک پنجره‌ها، متادیتای اسلات، `allowedServiceWindows`، پیام‌های دقیق‌تر `assertSlotAvailable` |
| `app/bootstrap.php` | اجرای `SchemaUpgrades::ensure()` پیش از `assertReady()` |
| `app/Database.php` | `assertReady()` بر پایه `SchemaUpgrades` |
| `app/DataArchive.php` | نسخه ۱۷، پیام روشن برای پشتیبان قدیمی |
| `app/Installer.php` | ثبت نسخه‌های مهاجرت تا `SchemaUpgrades::VERSION` |
| `app/DatabaseSettings.php`، `app/BackupService.php` | ارجاع به نسخه ۱۷ به‌جای عدد سخت‌کدشده |
| `admin/api/catalog.php` | دریافت/اعتبارسنجی/ذخیره `allowed_time_ranges` + ثبت در Audit |
| `admin/catalog.php` | ستون «ساعت‌های مجاز» و ارسال بازه‌های نرمال‌شده به ویرایشگر |
| `admin/assets/catalog.js` | گزینه‌های آماده مدت + ورودی دستی، چک‌باکس و ردیف‌های بازه ساعتی، اعتبارسنجی و پیش‌نمایش فارسی |
| `admin/assets/admin-enhancements.css` | استایل جعبه محدودیت ساعتی و ردیف‌های بازه (RTL) |
| `api/config.php` | `duration_label`, `allowed_time_ranges`, `allowed_time_ranges_label`, `time_note` |
| `api/slots.php` | `windows`, `service`, `slot_interval_minutes`, `has_time_restriction` |
| `assets/app.js` | کارت خدمت با ساعت مجاز، یادداشت زنده، گروه‌بندی اسلات‌ها بر اساس بازه، ساعت پایان، حالت‌های خالی تفکیک‌شده |
| `assets/styles.css` | استایل `.service-note`, `.service-hours`, `.slot-window`, `.slot-until` |
| `index.php` | افزودن `#serviceNote`، به‌روزرسانی متن بخش ساعت و نسخه assetها |

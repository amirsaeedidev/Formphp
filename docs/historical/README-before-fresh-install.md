# سامانه رزرو — نسخه MySQL / MariaDB

نسخه موجود PHP با حفظ ساختار پنل، APIها و منطق رزرو به PDO MySQL منتقل شده است. پروژه از صفر بازنویسی نشده؛ طراحی، فایل‌های تصویری و مسیرهای اصلی حفظ شده‌اند. تغییرات تکمیلی SMS در سرویس و فرم‌های مربوط اعمال شده است.

> **به‌روزرسانی SMS:** برای نصب روی نسخه MySQL موجود، [SMS-UPDATE.fa.md](SMS-UPDATE.fa.md) را بخوانید. این تغییر SQL/import جدید ندارد. نصب‌کننده را دوباره اجرا نکنید. حالت عادی پیش‌فرض است و پترن اختیاری است.

> **جدید — تنظیم اتصال از پنل مالک:** [DATABASE-SETTINGS.fa.md](DATABASE-SETTINGS.fa.md). فقط برای سایت نصب‌شده؛ با تست اتصال، رمز مالک، بکاپ و ذخیره فایل خصوصی. نصب اولیه همچنان طبق راهنمای cPanel است.

## از اینجا شروع کنید

1. **راهنمای نصب بدون SSH:** [CPANEL-DEPLOY.md](CPANEL-DEPLOY.md)
2. **گزارش مهاجرت، داده‌ها و تست‌ها:** [docs/MIGRATION-REPORT.fa.md](docs/MIGRATION-REPORT.fa.md)
3. **فهرست فایل‌های تغییرکرده:** [docs/CHANGES.md](docs/CHANGES.md)
4. **تغییرات SQL و schema:** [docs/SQL-CHANGES.md](docs/SQL-CHANGES.md)
5. **خروجی واقعی تست‌ها:** پوشه `docs/evidence/`

## وضعیت داده تحویلی

- SQLite داخل ZIP اصلی، schema 16، شامل ۱۹ جدول و ۷۷ رکورد است؛ ۱ مدیر، ۱ خدمت، ۵۵ تنظیم، ۲ activity log، ۲ security event و ۱۶ رکورد migration.
- مشتری، نوبت، پرداخت، رسید و سایر جدول‌های عملیاتی در **فایل دریافتی** خالی‌اند. داده‌ای برای آنها ساخته یا حدس زده نشده است.
- تمام داده موجود در محیط آزمایش MariaDB وارد و تعداد و SHA-256 هر جدول برابر شد.
- `migration/source-v16.mbbackup` خروجی همان دیتابیس اصلی برای نصب شماست، نه داده تست.
- `storage/app.sqlite` و کلید اصلی حفظ شده‌اند؛ SQLite دیگر در اتصال، رزرو، Cron، backup یا restore Production استفاده نمی‌شود.
- اگر نسخه واقعی سایت شما داده جدیدتری دارد، قبل از نصب باید از همان نسخه snapshot/خروجی تازه تهیه کنید.

## نیازمندی‌ها

PHP 8.2+ (64-bit)، PDO MySQL، mbstring، curl، fileinfo، openssl و session؛ MariaDB 10.6+ یا MySQL 8.0.16+؛ HTTPS و Apache/LiteSpeed با `.htaccess`.

Production به SQLite، Python، Node، Composer، SSH یا mysqldump نیاز ندارد. Python تنها برای ابزار **اختیاری تبدیل آفلاین SQLite** و تست HTTP روی رایانه توسعه استفاده می‌شود.

## نصب کوتاه

- دیتابیس جدید و خالی و کاربر آن را در cPanel بسازید.
- فایل `booking-config.php` را از نمونه، **خارج از public_html** ایجاد کنید؛ DB_HOST/DB_NAME/DB_USER/DB_PASS/DB_CHARSET و SETUP_TOKEN را تنظیم کنید.
- پروژه را با تمام `.htaccess`ها و کلید قبلی آپلود کنید.
- `setup-mysql.php` را با HTTPS باز کنید و کلید نصب را در فرم وارد کنید.
- پس از موفقیت، کلید نصب را خالی و فایل setup را حذف کنید؛ با همان حساب قبلی وارد `/zpanel/login.php` شوید.

**برای مهاجرت، ابتدا `scripts/install.php` را اجرا نکنید و schema را جداگانه import نکنید.** آن اسکریپت مخصوص نصب خالی است. راهنمای کامل بالا تفاوت این مسیرها و بازیابی از خطا را توضیح می‌دهد.

## پشتیبان جدید

فرمت `.mbbackup` یک آرشیو داده‌ای خط‌به‌خط با checksum و اطلاعات ستون‌ها/شمارنده‌هاست. قالب SQL/PHP بارگذاری‌شده اجرا نمی‌شود. ساخت، فهرست، دانلود، حذف، اعتبارسنجی و بازیابی از پنل مالک برقرار است. Restore پیش از تغییر داده snapshot می‌گیرد و خطاهای شمارش، hash یا Foreign Key باعث rollback می‌شوند. backup فایل‌های رسید/تصویر و `.app-key` را جداگانه با cPanel انجام دهید.

## اجرای تست‌ها

هر تست PHP یک **دیتابیس خالی و جداگانه** با نام `booking_test_*` می‌خواهد؛ روی دیتابیس Production اجرا نکنید. کاربر تست فقط به دیتابیس آزمایشی دسترسی داشته باشد.

```sh
DB_TEST_NAME=booking_test_schedule DB_USER=TEST_USER DB_PASS=TEST_PASSWORD php tests/schedule_regression.php
DB_TEST_NAME=booking_test_bale DB_USER=TEST_USER DB_PASS=TEST_PASSWORD php tests/bale_payment_regression.php
DB_TEST_NAME=booking_test_platform DB_USER=TEST_USER DB_PASS=TEST_PASSWORD php tests/platform_enhancements_regression.php
DB_TEST_NAME=booking_test_safety DB_USER=TEST_USER DB_PASS=TEST_PASSWORD php tests/mysql_safety_regression.php
```

تست ایمنی عمداً نبود افزونه‌های SQLite را نیز بررسی می‌کند. تنظیمات PHP تست را بدون `pdo_sqlite/sqlite3` اجرا کنید. این تست‌ها فقط دیتابیس مشخص‌شده را مقداردهی می‌کنند و خروجی را برای بررسی باقی می‌گذارند؛ پاک‌سازی دیتابیس آزمایشی با خود شماست. فایل‌های ساخته‌شده توسط تست‌های PHP پاک‌سازی می‌شوند؛ تست HTTP داده و backup آزمایشی باقی می‌گذارد.

برای تست HTTP روی نصب دورریختنی، `tests/http_regression.py` با متغیرهای `HTTP_TEST_URL`، `HTTP_TEST_USER`، `HTTP_TEST_PASSWORD` اجرا می‌شود. بسته `requests` فقط روی رایانه توسعه لازم است. این تست داده می‌سازد و restore انجام می‌دهد؛ هرگز به آدرس سایت اصلی اشاره ندهید.

## محدودیت‌های آزمون

تست واقعی با PHP 8.4.24، MariaDB 11.8.6 و Apache 2.4.68 انجام شد، بدون SQLite در runtime. مسیر HTTPS نصب و زیرپوشه نیز اجرا شد. MySQL 8 و حساب واقعی میهن‌وب‌هاست در دسترس نبودند و اجرای روی آنها ادعا نمی‌شود. ارسال پیامک، پرداخت واقعی و وبهوک دامنه نهایی نیازمند آزمون staging شماست. مستندات قدیمی SQLite در `docs/historical/` فقط جهت سابقه‌اند؛ دستورهای نصب/حذف داده در آنها منسوخ است.

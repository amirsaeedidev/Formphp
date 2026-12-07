# گزارش تکمیل SMS مطابق فایل مشخصات

تاریخ اجرا: ۲۰۲۶/۰۹/۰۸ — مبنا: `SMS_PATTERN_NORMAL_SPEC.md` دریافتی کاربر و نسخه MySQL تحویلی قبلی.

## نتیجه

حالت عادی متن کامل را حفظ می‌کند؛ حالت پترن اختیاری، دارای پنج Body ID مستقل و متغیرهای مرکزی است. REST/cURL روش پیش‌فرض و SOAP `SendByBaseNumber2` روش انتخابی است. هیچ schema migration یا import جدیدی برای این تغییر وجود ندارد. Factory واقعی به Mock، محیط تست یا کلید جعلی وابسته نشده است.

**۳۳۲ assertion خودکار + ۲ smoke check اختیاری XML موفق شدند (جمع ۳۳۴).** همچنین ۱۰۳ فایل PHP lint و ۱۳ فایل JS بررسی نحوی شدند. این عدد با شمارش خطوط `PASS:` شواهد محاسبه شده و به معنی ۳۳۴ پیامک واقعی نیست.

## شواهد اجرا

| مجموعه | تعداد بررسی موفق | آنچه واقعاً تست شد |
|---|---:|---|
| `sms_provider_regression.php` | ۸۲ | Provider واقعی با HttpTransport شبیه‌سازی‌شده؛ payload عادی/پترن، credential، گیرنده، پنج ترتیب دقیق، فارسی، Body ID، خطاهای مثبت/منفی، receipt بزرگ، SOAP/XML/XXE، redaction و پیش‌فرض normal |
| `sms_http_transport_regression.php` | ۳۱ | کد واقعی HttpClient با double توابع DNS/cURL؛ تنظیم TLS، POST فرم/JSON/XML، timeout، DNS pinning، SSRF شامل CGNAT/metadata/multicast، سقف پاسخ، حفظ ارسال سه Provider دیگر و جلوگیری از retry timeout آنها |
| `sms_queue_regression.php` | ۳۳ | MySQL و SmsService واقعی، پاسخ شبکه جعلی؛ پنج رویداد و سه مدیر، مقدار واقعی دقیقه یادآوری، duplicate، تغییر تنظیمات پس از صف، legacy normal/cancellation، ID مفقود، retry امن/نامشخص، خاموشی، تست دستی، backup و race دو پردازش PHP |
| `sms_browser_regression.py` | ۳۰ | Chromium واقعی، PHP HTTP واقعی و MySQL واقعی در کپی جدا؛ فرم‌های تنظیمات، REST/Normal/SOAP2 تستی، CSRF، nonce، rate limit، نقش اپراتور، عدم نمایش credential، موبایل و مسیرهای خصوصی؛ Provider فقط در کپی آزمایشی شبیه‌سازی شد |
| `schedule_regression.php` | ۲۵ | زمان‌بندی، تقویم و ظرفیت نسخه MySQL |
| `bale_payment_regression.php` | ۱۹ | منطق پرداخت بله و روزهای قابل تنظیم؛ بدون پرداخت واقعی |
| `platform_enhancements_regression.php` | ۲۸ | قابلیت‌های قبلی و backup/restore واقعی MySQL آزمایشی |
| `mysql_safety_regression.php` | ۲۱ | ایمنی MySQL، داده و محدودیت‌ها |
| `http_regression.py` | ۶۳ | پنل‌ها، APIها، رزرو و ورودی فارسی، دسترسی و مسیرهای خصوصی روی نسخه آزمایشی HTTP |
| smoke checks بدون DOM/XML | ۲ | اجرای REST بدون DOM/SoapClient و رد SOAP2 فاقد DOM پیش از شبکه با `php -n` |

خروجی متنی در `docs/sms-evidence/` است. تصاویر دسکتاپ/موبایل از فرم واقعی گرفته شده‌اند؛ سربرگ sticky فقط هنگام گرفتن تصویر عنصر پنهان شده تا روی تصویر بلند فرم نیفتد. عدم overflow و خطای JS جداگانه بررسی شده‌اند.

محیط: PHP 8.4.24، MariaDB 11.8.6، Linux و Chromium/Playwright. همه نوشتن‌های تست در دیتابیس‌های تازه با پیشوند `booking_test_` انجام شد؛ داده اصلی، `storage/.app-key`، SQLite اصلی و archive مهاجرت تغییر نکردند. این تست‌ها تست روی حساب cPanel کاربر نیستند.

## تطبیق با مشخصات

| الزام | محل پیاده‌سازی / نتیجه |
|---|---|
| بررسی معماری و حفظ سیستم | inventory پیش از تغییر، backup نسخه پیشین، حفظ ProviderFactory/interface و سرویس مرکزی؛ diff تغییرات همراه بسته |
| `normal` و `pattern` | `PatternConfig::options` و `MelipayamakProvider::send`؛ `sendNormal` و `sendByPattern` مجزا |
| REST و SOAP2 | endpointهای ثابت HTTPS؛ فرم REST با پنج پارامتر دقیق؛ SOAP1.1 مستقیم و namespace/action صحیح، بدون SDK/WSDL runtime |
| نوع credential صحیح | پارامتر سیمی `password` حفظ شده؛ APIKey حساب در آن قرار می‌گیرد؛ رمز پنل fallback پیش‌فرض نیست |
| پنج Body ID مستقل | `PatternConfig::TYPES` و تنظیمات JSON/فرم؛ ID رویداد دیگر جایگزین نمی‌شود |
| مقادیر مرکزی و ترتیب | `SmsService::renderPatternValues` و `PatternConfig::values`؛ ترتیب ۴/۴/۲/۴/۶ و Helpers فعلی |
| حذف علت از SMS مشتری | رندر علت خالی؛ قالب لغو reason-bearing امن‌سازی؛ بازسازی لغو قدیمی صف؛ سابقه داخلی نوبت دست‌نخورده |
| validation قبل از شبکه | شماره، کلید، UTF-8، bodyId، تعداد، جداکننده و روش ارسال |
| تفسیر پاسخ واقعی | receipt به‌صورت رشته، رد success کاذب HTTP200/عدد مثبت کوتاه؛ تفکیک خطاها و عدم تأیید پاسخ ناشناخته |
| Queue/Retry/Cron | همان جدول و Worker؛ envelope نسخه‌دار در `message`، بدون ستون جدید؛ mode/ID/values/transport ثابت |
| جلوگیری از تکرار | idempotency و claim تراکنشی؛ تست race دو پردازش؛ عدم resend خودکار نتیجه نامعلوم؛ تأیید دستی در هر دو صفحه SMS/نوبت |
| timeout و امنیت شبکه | ۳–۳۰ ثانیه، پیش‌فرض ۱۲؛ TLS peer/host verification، بدون redirect یا proxy؛ public IPv4 و DNS pinning |
| عدم افشای اسرار | Settings سروری، ورودی‌های خالی/حفظ مقدار، redaction JSON قابل بازگردانی فقط روی سرور، گزارش پاسخ محدود و پالایش‌شده |
| UI و تست | فرم‌های موجود به‌علاوه بخش پترن و تست با تأیید هزینه؛ اجازه settings.manage و sms.manage، CSRF و دو rate limit اجباری |
| cPanel | همان PHP 8.2+ و MySQL؛ فقط SOAP2 به DOM/XML نیاز دارد، REST به آن نیاز ندارد؛ بدون پکیج اجباری یا CLI برای اجرای سایت |

## تصمیم‌های ایمنی و اصلاحات حاصل از تست

- Body ID مفقود در پیام پترنی، `invalid_body_id` ثبت می‌کند و درخواست شبکه ندارد. ID عددی اما تأییدنشده، خطای Provider است. پیام‌های جدید با ID اصلاح‌شده ساخته می‌شوند؛ snapshot پیام قبلی خودکار به شناسه تازه تغییر نمی‌کند.
- تنظیم حالت حذف‌شده عادی است؛ هیچ فلگ نامرتبط یا body_id عمومی پترن را به‌طور ضمنی فعال نمی‌کند.
- پیام عادی صف‌شده با فعال‌کردن پترن تغییر نوع نمی‌دهد. تغییر Provider تا بازگشت Provider اصلی و retry صریح، پیام را متوقف می‌کند.
- قطع پردازشِ `sending` با ارسال نشدن قابل تشخیص قطعی نیست؛ پیام برای بررسی علامت‌گذاری می‌شود و کورکورانه فرستاده نمی‌شود. تأیید نامشخص‌بودن در retry دستی ثبت Audit دارد.
- نتیجه ارسال به‌خاطر شکست نوشتن گزارش نباید retry شود؛ logging به صورت best-effort از نتیجه شبکه مستقل است.
- تست عملی HttpClient یک نام ثابت cURL ناسازگار با بعضی buildهای PHP را آشکار کرد و به کدهای استاندارد errno قابل‌حمل تبدیل شد؛ کنترل IP نیز برای CGNAT/metadata و multicast تکمیل شد.
- تست مرورگر نبود import کلاس Helpers در partial جدید را آشکار کرد و اصلاح شد؛ بررسی نهایی صفحه و JS موفق بود.
- retry صفحه نوبت‌ها هم مانند صفحه SMS، نتیجه نامشخص را نشان می‌دهد و تأیید صریح می‌گیرد؛ اپراتور دکمه مجاز برای ارسال مجدد ندارد.

## حدود آزمون و الزامات پیش از فعال‌سازی واقعی

هیچ SMS، تماس ارسال به حساب واقعی ملی‌پیامک، اعتبارسنجی Body ID روی حساب واقعی یا پرداخت واقعی انجام نشده است. تست SOAP موفق، اثبات سازگاری parser و درخواست ساخته‌شده با fixture است؛ تأیید اتصال واقعی endpoint و تنظیمات حساب نیست. دریافت WSDL/endpoint از محیط آزمایش با timeout مواجه شد؛ به HTTP یا TLS غیرفعال downgrade نشده است.

لازم است روی هاست مقصد، نسخه PHP، افزونه‌ها، CA، خروجی HTTPS، DNS، مجوز IP، موجودی و تأیید/تعداد متغیر الگوها بررسی و یک تست دارای رضایت انجام شود. مقدار «ارسال موفق» در سیستم، پذیرش توسط Provider است؛ رسید تحویل نهایی از پنل سرویس‌دهنده بررسی می‌شود. تحویل قطعی یا exactly-once سمت اپراتور ادعا نمی‌شود.

هیچ‌یک از تست‌های توسعه را علیه سایت زنده اجرا نکنید. راهنمای اجرای مجدد و fixtureها در `tests/SMS-TESTING.md` است. راهنمای نصب بدون دست‌کاری داده زنده در `SMS-UPDATE.fa.md` قرار دارد.

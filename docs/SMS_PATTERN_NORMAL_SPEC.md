# SMS Pattern / Normal – مشخصات تغییرات

## هدف
افزودن دو حالت ارسال SMS بدون خراب شدن سیستم فعلی:
- `normal`: ارسال متن کامل
- `pattern`: ارسال مقادیر متغیر با `;` + `bodyId` اختصاصی هر نوع پیام

## بررسی قبل از تغییر
ابتدا ساختار واقعی SMS را بررسی کن، مخصوصاً:
`app/SmsService.php`، `app/Sms/`، Provider، Interface، `SmsResult`، `HttpClient`، Settings، Templateها، API، Queue، Retry، Cron، Admin و تست‌ها.

معماری فعلی را حفظ کن و چیزی را بدون بررسی حذف یا از صفر بازنویسی نکن.

## ملی پیامک
مراجع:
- https://www.melipayamak.com/api/sendbybasenumber2/
- http://api.payamak-panel.com/post/send.asmx
- http://api.payamak-panel.com/post/send.asmx?wsdl

اولویت: **REST + PHP/cURL** برای سازگاری با cPanel/Shared Hosting.

Endpoint:
`https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber`

پارامترها:
`username`, `password`, `text`, `to`, `bodyId`

`text` در Pattern فقط مقادیر متغیرهاست و با `;` جدا می‌شود.

همچنین امکان `SendByBaseNumber2` از طریق SOAP حفظ/پشتیبانی شود؛ اگر پروژه SOAP فعلی دارد بی‌دلیل حذف نشود.

> نوع credential را دقیقاً مطابق مستندات و تنظیمات حساب ملی پیامک استفاده کن؛ `password` را بدون اطمینان به `api_key` تغییر نده.

## منطق ارسال

```text
SmsService
  ↓
MelipayamakProvider
  ├─ normal  → متن کامل
  └─ pattern → bodyId + values
                  ↓
             BaseServiceNumber
```

مثال:
```text
Pattern:
سلام {0}
نوبت شما در {1} ساعت {2} ثبت شد.

ارسال:
علی رضایی;1405/06/18;14:30
```

## تنظیمات
اگر `sms_extra_params` وجود دارد، با آن سازگار بمان:

```json
{
  "mode": "pattern",
  "body_id_customer": 15234,
  "body_id_admin": 15235,
  "body_id_cancel": 15236,
  "body_id_reschedule": 15237,
  "body_id_reminder": 15238
}
```

- `normal` → ارسال عادی
- `pattern` → ارسال Pattern

Body ID:
- تأیید مشتری → `body_id_customer`
- اطلاع مدیر → `body_id_admin`
- لغو → `body_id_cancel`
- تغییر زمان → `body_id_reschedule`
- یادآوری → `body_id_reminder`

اگر Pattern فعال است ولی Body ID آن نوع وجود ندارد، خطای مناسب بده و به Body ID دیگری fallback نکن.

## Pattern Values
یک متد مرکزی مانند:

```php
renderPatternValues(string $type, array $appointment): string
```

ایجاد/تکمیل کن و ترتیب متغیرها را مطابق Pattern واقعی و تأییدشده تنظیم کن.

انواع:
- `customer_confirmation`: نام، تاریخ، ساعت، اطلاعات موردنیاز
- `admin_new_booking`: مدیر، مشتری، تاریخ، ساعت
- `customer_cancelled`: نام، کد پیگیری
- `customer_rescheduled`: نام، کد پیگیری، تاریخ جدید، ساعت جدید
- `admin_reminder`: مدیر، مشتری، تاریخ، ساعت، زمان باقی‌مانده، کد پیگیری

**علت لغو در SMS مشتری ارسال نشود.**

Templateهای فعلی پروژه را قبل از تعیین ترتیب نهایی بررسی کن. Helperهای فعلی برای تاریخ/اعداد/encoding حفظ شوند.

## Provider
در `MelipayamakProvider`:
- `send()` حالت را تعیین کند.
- Pattern → `sendByPattern()`
- Normal → `sendNormal()`
- Pattern فقط `bodyId + values` را بفرستد.
- Normal متن کامل را بفرستد.
- از `SmsResult` و `HttpClient` فعلی استفاده شود.

## اعتبارسنجی و خطا
قبل از ارسال:
- recipient معتبر
- Body ID عدد مثبت
- credential تنظیم‌شده
- encoding صحیح
- جداکننده `;` صحیح

خطاها:
`configuration`, `invalid_recipient`, `invalid_body_id`, `transport`, `timeout`, `provider_normal`, `provider_pattern`

صرف HTTP 200 را موفقیت ندان؛ Response واقعی Provider را بررسی و message ID/نتیجه را در `SmsResult` ثبت کن.

## Queue / Retry / Logging
Queue، Retry، Cron و Logging فعلی حفظ شوند.

Retry نباید باعث SMS تکراری ناخواسته شود.

Timeout قابل تنظیم باشد؛ مثلاً:
`sms_timeout_seconds = 12`

Credential و Secret هرگز در Log ذخیره نشوند.

## امنیت
Credentialها نباید در Frontend، JavaScript، HTML، API response، Log یا Git قرار بگیرند.

در Production:
`CURLOPT_SSL_VERIFYHOST` و `CURLOPT_SSL_VERIFYPEER` فعال بمانند.

## پنل مدیریت
در صورت امکان، بدون تغییر اساسی UI:
- Normal / Pattern
- Body ID تأیید مشتری
- Body ID اطلاع مدیر
- Body ID لغو
- Body ID تغییر زمان
- Body ID یادآوری

اضافه شود. اگر `sms_extra_params` کافی است، از همان استفاده کن.

## تست
حداقل:
1. Normal → متن کامل
2. Pattern → Body ID صحیح
3. Pattern بدون Body ID → خطای مناسب
4. credential خالی → configuration
5. شماره نامعتبر → reject قبل از API
6. چند متغیر → ترتیب و `;` دقیق
7. فارسی → encoding صحیح
8. خطای API → بدون crash
9. Queue/Retry → بدون ارسال تکراری

## نتیجه نهایی
کد باید Production-ready، امن، سازگار با PHP/cPanel و بدون وابستگی اجباری به پکیج GitHub باشد.

مستندات کوتاه فعال‌سازی Pattern، گرفتن Body ID، ترتیب متغیرها و تست را نیز به‌روزرسانی کن.

**مهم:** ابتدا پروژه واقعی و بخش SMS را بررسی کن؛ سپس فقط تغییرات لازم و سازگار با معماری موجود را اعمال کن.

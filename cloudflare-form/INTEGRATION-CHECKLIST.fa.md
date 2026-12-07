# چک‌لیست یکپارچه‌سازی با Nobat PWA Solo

این سند قرارداد تکمیل اتصال فرم است؛ برای جلوگیری از دو منبع داده، فرم هیچ جدول رزرو مستقلی ایجاد نمی‌کند.

## داده‌های عمومی موردنیاز Catalog

پاسخ پیشنهادی:

```json
{
  "business": {
    "name": "نام آرایشگاه",
    "timezone": "Asia/Tehran",
    "logo_url": "https://...",
    "instagram_url": "https://instagram.com/...",
    "gallery": ["https://..."],
    "location": {
      "address": "آدرس",
      "latitude": 35.7,
      "longitude": 51.4
    },
    "payment": {
      "card_number": "0000000000000000",
      "card_holder": "نام صاحب کارت"
    },
    "form": {
      "title": "نوبت خود را ثبت کنید",
      "subtitle": "..."
    }
  },
  "services": [
    {
      "id": 1,
      "title": "اصلاح مو",
      "price_toman": 300000,
      "duration_minutes": 30,
      "deposit_toman": 100000,
      "image_url": "https://..."
    }
  ],
  "max_advance_days": 30
}
```

این فقط قرارداد نمونه است؛ داده واقعی باید از `business_settings`, `business_settings.booking_form`, `services` و Storage همان کسب‌وکار ساخته شود. مقدارها نباید در فرم hardcode شوند.

## اقدامات لازم در پروژه Supabase

1. تابع موجود `public-booking` را گسترش دهید تا Catalog فقط فیلدهای عمومی مجاز را برگرداند.
2. برای بیعانه، مقدار را از تنظیمات معتبر خدمت محاسبه کنید؛ مبلغ ارسالی مرورگر را هرگز مبنا قرار ندهید.
3. اگر خدمت بیعانه دارد، نبود رسید را سمت سرور رد کنید.
4. MIME و امضای واقعی JPEG/PNG/WebP را سمت سرور کنترل کنید.
5. آپلود رسید فقط در `appointment-receipts` خصوصی انجام شود.
6. عملیات ایجاد نوبت، snapshot خدمت و ثبت رسید باید اتمیک شود؛ در صورت شکست، همه تغییرات Rollback شوند.
7. Customer lookup فقط اطلاعات همان کد پیگیری را بدهد؛ شماره تلفن، شناسه مشتری، یادداشت خصوصی و اطلاعات مالی دیگران برنگردد.
8. نرخ درخواست را با storage پایدار (مثلاً جدول محدودیت با RPC اتمیک یا Durable Object در Cloudflare) کنترل کنید؛ Map در حافظه Edge Function کافی نیست.
9. Turnstile را در Edge Function نیز Verify کنید؛ بررسی در Worker به‌تنهایی کافی نیست.
10. CORS تابع را به Originهای واقعی یا مسیر Proxy محدود کنید؛ `*` برای نسخه نهایی توصیه نمی‌شود.
11. رزرو تداخل‌دار باید با constraint دیتابیس رد شود، نه فقط با بررسی قبلی اسلات.
12. آزمون end-to-end با دو درخواست هم‌زمان برای یک ساعت اجرا شود.

## Flutter

در صفحه تنظیمات لینک عمومی/فرم آنلاین باید این‌ها اضافه شوند:

- راهنمای اتصال دستی: Supabase Project URL، Publishable Key و slug.
- تست اتصال به Catalog و Slots.
- تنظیمات `booking_form`: رنگ، لوگو، گالری، عنوان/توضیح، نمایش مکان و اینستاگرام.
- نمایش وضعیت Deploy و لینک عمومی.
- راهنمای تنظیم متغیرهای Cloudflare بدون دریافت Service Role.
- اطلاعات اتصال حساس نباید در SharedPreferences یا خروجی Build عمومی ذخیره شوند.
- تغییر تنظیمات فرم از طریق نشست احراز هویت‌شده مالک و RPC مجاز انجام شود.

## فایل‌های محرمانه

هیچ‌یک از موارد زیر نباید Commit شوند:

- `.dev.vars`
- `.env`
- کلیدهای `sb_secret_*`
- کلیدهای قدیمی `service_role`
- Secret Key مربوط به Turnstile
- توکن‌های دسترسی Cloudflare یا Supabase

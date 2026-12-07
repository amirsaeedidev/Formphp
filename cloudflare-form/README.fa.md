# فرم رزرو Nobat PWA Solo — Cloudflare

این پوشه نسخه Cloudflare فرم رزرو است. ظاهر، فونت‌ها و Assetهای موردنیاز را هنگام Build مستقیماً از `../assets` شاخه F1 کپی می‌کند؛ فایل‌های PHP و دیتابیس MySQL در مسیر اجرایی Cloudflare استفاده نمی‌شوند.

## معماری

- Cloudflare Pages: میزبانی HTML/CSS/JS و دامنه.
- Pages Functions: واسط هم‌مبدأ برای API؛ کلید Supabase در مرورگر قرار نمی‌گیرد.
- Supabase Edge Function `public-booking`: منبع عملیات رزرو و دسترسی سروری به داده‌ها.
- Supabase Postgres: اطلاعات خدمات، مشتری، نوبت و کد پیگیری.
- Supabase Storage: تصاویر خدمات/گالری و رسید پرداخت.

**هیچ‌گاه Service Role / Secret key را در این پروژه Cloudflare، Flutter، `.dev.vars.example` یا GitHub قرار ندهید.** تابع Supabase خودش Secret مربوط به Service Role را از محیط امن Supabase می‌گیرد. Cloudflare فقط URL پروژه و Publishable Key را دریافت می‌کند.

## راه‌اندازی محلی

1. Node.js نسخه 20 یا جدیدتر نصب کنید.
2. از این پوشه اجرا کنید:

```bash
npm install
cp .dev.vars.example .dev.vars
# مقادیر پروژه آزمایشی را فقط در .dev.vars وارد کنید.
npm run dev
```

برای اجرای Pages Functions با Wrangler:

```bash
npx wrangler pages dev dist
```

## استقرار در حساب Cloudflare مشتری

1. مشتری وارد حساب Cloudflare خودش شود و یک Pages project از Git بسازد.
2. Repository را به `amirsaeedidev/Formphp` و Branch را به `cloudflare-supabase-form` وصل کند.
3. Root directory را `cloudflare-form` قرار دهد.
4. Build command: `npm run build`
5. Build output directory: `dist`
6. در Settings → Variables and Secrets این مقادیر را برای Production تنظیم کند:
   - `SUPABASE_URL`: مثل `https://PROJECT_REF.supabase.co`
   - `SUPABASE_PUBLISHABLE_KEY`: کلید Publishable همان پروژه
   - `PUBLIC_BOOKING_SLUG`: همان slug ذخیره‌شده در اپلیکیشن
   - `TURNSTILE_SITE_KEY`: Site Key ویجت Turnstile
   - `APP_ENV`: مقدار `production`
7. `TURNSTILE_SECRET_KEY` را فقط از بخش Secrets وارد کند؛ هرگز در Variables عمومی یا Git قرار ندهد.
8. دامنه رایگان `pages.dev` یا دامنه اختصاصی مشتری را در Custom domains اضافه کند.

برای هر آرایشگاه یک Pages project در حساب Cloudflare همان مشتری ساخته می‌شود. برای دامنه اختصاصی، DNS و SSL باید در Cloudflare همان مشتری تنظیم شود.

## نمونه تنظیمات

فایل `.dev.vars.example` فقط نمونه با مقادیر ساختگی است. مقادیر واقعی را در `.dev.vars` محلی یا Variables/Secrets داشبورد Cloudflare وارد کنید.

`wrangler.toml` نیز placeholder دارد و باید برای هر مشتری با Project URL، Publishable Key، slug و Turnstile Site Key خودش تنظیم شود. این سه مقدار اول محرمانه نیستند، اما متعلق به همان آرایشگاه‌اند. Secret مربوط به Turnstile فقط Secret واقعی است.

## APIهای همین دامنه

- `GET /api/config`
- `GET /api/catalog`
- `GET /api/slots?service_id=...&date=YYYY-MM-DD`
- `POST /api/book`
- `POST /api/lookup`

Pages Functions فقط درخواست‌ها را به Edge Function موجود Supabase هدایت می‌کند. API از Wildcard CORS استفاده نمی‌کند و Origin مرورگر را با Origin فرم تطبیق می‌دهد.

## پیش‌نیازهای اتصال Supabase

در پروژه Supabase مشتری باید تمام Migrationهای Nobat PWA Solo اعمال شده باشند و تابع `public-booking` Deploy شده باشد. این تابع در ریپازیتوری فعلی وجود دارد و ثبت نوبت، کد پیگیری، بارگذاری رسید در باکت خصوصی `appointment-receipts` و عدم امکان لغو/تغییر نوبت توسط مشتری را پیاده می‌کند.

برای فراخوانی عمومی این تابع، تنظیم JWT verification آن باید آگاهانه با سیاست پروژه تنظیم شود؛ چون فرم مشتری حساب Auth ندارد. اگر `verify_jwt=false` فعال شود، حفاظت باید در خود تابع (اعتبارسنجی ورودی، Turnstile، محدودیت نرخ پایدار، کنترل slug و محدودیت فایل) اجرا شود. صرف داشتن Publishable Key احراز هویت مشتری محسوب نمی‌شود.

## مواردی که پیش از انتشار عمومی باید در ریپازیتوری Nobat PWA Solo تکمیل شوند

نسخه فعلی تابع `public-booking` اطلاعات نام سالن و فهرست خدمات را برمی‌گرداند؛ اما هنوز همه داده‌های انتخاب‌شده برای فرم جدید را در پاسخ Catalog ارائه نمی‌کند. لازم است تابع به شکل کنترل‌شده این موارد را هم برگرداند:

- تنظیمات `business_settings.booking_form` برای رنگ، متن، ترتیب و نمایش بخش‌ها.
- لوگو، گالری، Instagram و اطلاعات مکان از تنظیمات پروفایل.
- تنظیمات کارت/اطلاعات بیعانه و مبلغ بیعانه هر خدمت.
- بررسی سمت سرور اجباری بودن رسید برای خدماتی که بیعانه دارند.
- محدودیت نرخ پایدار (نه Map حافظه‌ای) و اعتبارسنجی Turnstile سمت سرور.
- ثبت اتمیک Appointment، Appointment Service Snapshot و Receipt Record؛ در صورت شکست هر مرحله Rollback کامل.
- عدم افشای شماره تلفن یا داده مشتری در Lookup؛ فقط کد پیگیری تصادفی با entropy کافی.
- تست‌های integration برای رقابت رزرو، فایل جعلی، فایل بزرگ، درخواست تکراری و کد پیگیری نامعتبر.

تا تکمیل این موارد، UI می‌تواند با داده‌های فعلی Catalog کار کند، اما بخش‌های پرداخت/گالری/شخصی‌سازی در صورت نبود داده مخفی می‌مانند. این شاخه را قبل از تکمیل قرارداد API و تست روی پروژه آزمایشی به‌عنوان نسخه Production معرفی نکنید.

## امنیت فایل‌ها

- رسیدها باید در باکت خصوصی `appointment-receipts` بمانند؛ لینک عمومی دائمی تولید نشود.
- تصاویر گالری/لوگو فقط از باکت‌ها و URLهای مجاز HTTPS نمایش داده شوند.
- محدودیت حجم 5MB و MIME مجاز باید هم در مرورگر، هم در Edge Function و هم در Storage اعمال شود.
- هیچ‌وقت از `innerHTML` برای داده خام Supabase استفاده نشود؛ در UI داده‌های متنی Escape می‌شوند.
- کلید Service Role فقط در Supabase Edge Function environment نگهداری شود.

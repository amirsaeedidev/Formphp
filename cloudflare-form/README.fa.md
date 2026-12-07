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
7. Secret مربوط به Turnstile را در **Supabase Edge Function Secrets** ذخیره کن؛ در Cloudflare Pages نیازی به Secret Key نیست.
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

در پروژه Supabase مشتری باید Migrationهای مخزن Nobat PWA Solo اعمال شده باشند و تابع `public-booking` Deploy شده باشد. نسخه تکمیل‌شده این تابع در شاخه `cloudflare-form-integration` داده‌های عمومی سالن، گالری، مکان، اینستاگرام، اطلاعات پرداخت و بیعانه را برمی‌گرداند؛ ثبت رزرو و رسید نیز با RPC اتمیک انجام می‌شود.

برای endpoint عمومی، `verify_jwt=false` فقط پس از اعمال Migration امنیتی و تنظیم `TURNSTILE_SECRET_KEY` در Supabase مجاز است. Cloudflare Pages توکن یک‌بارمصرف Turnstile را فقط عبور می‌دهد؛ خود Supabase آن را یک‌بار با Secret اعتبارسنجی می‌کند. Secret در Cloudflare یا Git قرار نمی‌گیرد.

مراحل کامل در فایل `docs/CLOUDFLARE_BOOKING_INTEGRATION.fa.md` مخزن Nobat PWA Solo نوشته شده است.

## امنیت فایل‌ها

- رسیدها باید در باکت خصوصی `appointment-receipts` بمانند؛ لینک عمومی دائمی تولید نشود.
- تصاویر گالری/لوگو فقط از باکت‌ها و URLهای مجاز HTTPS نمایش داده شوند.
- محدودیت حجم 5MB و MIME مجاز باید هم در مرورگر، هم در Edge Function و هم در Storage اعمال شود.
- هیچ‌وقت از `innerHTML` برای داده خام Supabase استفاده نشود؛ در UI داده‌های متنی Escape می‌شوند.
- کلید Service Role فقط در Supabase Edge Function environment نگهداری شود.

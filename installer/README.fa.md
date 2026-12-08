# مرکز مدیریت و نصب DataDate

این بخش، Worker مرکزی مدیریت فرم‌های رزرو است. آن را روی حساب Cloudflare اصلی خودت Deploy می‌کنی؛ سپس برای هر مشتری، API Token محدود به همان حساب Cloudflare را ثبت می‌کنی.

## وضعیت این مرحله

- پنل وب مرکزی با ورود مدیر و راه‌اندازی اولیه امن
- ذخیره اطلاعات مشتری، زیردامنه، حساب Cloudflare، آدرس Supabase، booking slug و یادداشت
- اعتبارسنجی API Token و نمایش حساب‌های قابل دسترس
- دریافت Supabase Access Token و بررسی دسترسی واقعی به Project Ref از طریق Supabase Management API
- رمزنگاری AES-GCM توکن مدیریت Supabase و Turnstile Secret در D1
- رمزنگاری AES-GCM توکن‌های Cloudflare قبل از ذخیره در D1
- ساخت Pages project در حساب Cloudflare مشتری
- تزریق خودکار متغیرهای عمومی Supabase و Turnstile Site Key به تنظیمات Production پروژه Pages
- بررسی وضعیت پروژه و پاسخ زنده Catalog فرم
- ثبت نسخه و آپلود ZIP خروجی Build در R2 خصوصی (حداکثر ۲۵ مگابایت)

**هنوز نصب خودکار کامل نیست:** اجرای Migrationهای اصلی Nobat روی Supabase، ثبت Turnstile Secret در Supabase، Deploy تابع `public-booking`، ساخت Build قابل انتشار شامل Pages Functions، انتشار ZIP روی Pages، اتصال خودکار DNS/دامنه، تست End-to-End و Rollback واقعی هنوز تکمیل نشده‌اند. تا تکمیل این موارد، وضعیت مشتری نباید «متصل و آماده استفاده» تلقی شود.

## پیش‌نیازها

- یک حساب Cloudflare اصلی که Zone دامنه `datadate.ir` روی آن است.
- Node.js 20+ و Wrangler.
- D1 Database و R2 Bucket در حساب اصلی.
- برای هر مشتری: Cloudflare API Token اختصاصی با دسترسی‌های حداقلی:
  - Account Settings: Read (برای بررسی حساب)
  - Cloudflare Pages: Edit (برای ساخت و مدیریت Pages)
  - در مرحله اتوماسیون DNS، Zone DNS: Edit فقط برای Zone تحت مدیریت خودت اضافه می‌شود.
- Supabase Project URL، Publishable Key، booking slug و Turnstile Site Key عمومی همان مشتری.
- Supabase Personal Access Token با دسترسی به همان پروژه برای Management API. این توکن در D1 رمزنگاری می‌شود؛ برای مرحله‌های بعدی باید مجوزهای لازم برای Database Migrations، Edge Functions و Function Secrets داشته باشد.
- Turnstile Secret Key همان Widget؛ این مقدار محرمانه است و در D1 رمزنگاری می‌شود، اما هنوز به‌صورت خودکار در Supabase ثبت نمی‌شود.

از Global API Key استفاده نکن. توکن هر مشتری باید فقط به همان Account محدود باشد. هیچ Service Role / Secret Key سوپابیس در این پنل لازم نیست.

## نصب روی Cloudflare اصلی

از پوشه `installer/worker`:

```bash
npx wrangler@latest d1 create datadate-installer
```

شناسه دیتابیس برگشتی را در `wrangler.toml` جایگزین `REPLACE_WITH_D1_DATABASE_ID` کن.

ساخت R2:

```bash
npx wrangler@latest r2 bucket create datadate-installer-releases
```

اعمال ساختار D1:

```bash
npx wrangler@latest d1 migrations apply datadate-installer --remote
```

دو Secret بساز:

```bash
openssl rand -base64 32 | npx wrangler@latest secret put ENCRYPTION_KEY
openssl rand -hex 32 | npx wrangler@latest secret put SETUP_KEY
```

کلید دوم را موقتاً نگه دار؛ هنگام اولین ورود به پنل، آن را به همراه رمز اصلی وارد می‌کنی. رمز اصلی حداقل ۱۴ کاراکتر باشد. پس از راه‌اندازی اولیه می‌توانی Secret مربوط به SETUP_KEY را حذف کنی.

Deploy:

```bash
npx wrangler@latest deploy
```

سپس در Cloudflare Worker → Settings → Domains & Routes دامنه `install.datadate.ir` را اضافه کن. برای محافظت بیشتر، Cloudflare Access را نیز روی همین hostname محدود به ایمیل خودت فعال کن.

## نصب مشتری

1. در پنل «افزودن مشتری» را بزن.
2. API Token همان مشتری را وارد و «بررسی توکن» را اجرا کن.
3. Account ID همان مشتری را انتخاب/وارد کن.
4. Supabase URL، Publishable Key، booking slug و Turnstile Site Key عمومی را وارد کن.
6. مشتری ذخیره می‌شود؛ Cloudflare Token، Supabase PAT و Turnstile Secret در Worker با AES-GCM رمزنگاری و در D1 ذخیره می‌شوند.
7. در این نسخه، ساخت Pages Project و تزریق متغیرهای عمومی انجام می‌شود؛ این کار به‌تنهایی به معنی نصب فرم یا راه‌اندازی Supabase نیست.
8. تا وقتی Migrationها، Edge Function، فایل‌های فرم و دامنه به‌صورت خودکار نصب نشده‌اند، از این نسخه برای مشتری واقعی استفاده نکن.

## نکته‌های امنیتی

- کلید رمزنگاری را گم نکن؛ بدون آن توکن‌های ذخیره‌شده قابل بازیابی نیستند.
- در صورت افشای توکن مشتری، آن را از Cloudflare Revoke و توکن جدید ثبت کن.
- D1 و R2 را فقط در حساب مرکزی نگه دار؛ R2 عمومی نمی‌شود.
- از پنل مرکزی اسکرین‌شات یا خروجی شامل توکن محرمانه نمی‌سازیم.
- قبل از استفاده عملی، Cloudflare Access را فعال کن و یک بار فرآیند بازیابی رمز/توکن را تست کن.

## ادامه توسعه

مرحله بعدی موتور Release است: دریافت ZIP، اعتبارسنجی manifest، استخراج امن، آپلود فایل‌های Build از طریق Pages Direct Upload API، تزریق تنظیمات همان مشتری، اتصال hostname و نگهداری deployment id برای Rollback. Pages API از Direct Upload پشتیبانی می‌کند؛ پروژه Direct Upload و Git-integrated قابل تبدیل به یکدیگر نیستند، پس نوع پروژه باید از ابتدا یکسان انتخاب شود.

# مرکز مدیریت و نصب DataDate

این بخش، Worker مرکزی مدیریت فرم‌های رزرو است. آن را روی حساب Cloudflare اصلی خودت Deploy می‌کنی؛ سپس برای هر مشتری، API Token محدود به همان حساب Cloudflare را ثبت می‌کنی.

## وضعیت پیاده‌سازی

- پنل مرکزی با ورود مدیر، نشست امن و D1
- ذخیره Cloudflare API Token، Supabase PAT و Turnstile Secret به‌صورت AES-GCM رمزنگاری‌شده در D1
- اعتبارسنجی دسترسی Cloudflare و Supabase
- Workflow ساخت بسته انتشار کامل از Build فرم، Pages Worker، Migration و Edge Function
- آپلود بسته انتشار به R2 خصوصی
- نصب خودکار Migration رزرو عمومی از Supabase Management API
- ثبت `TURNSTILE_SECRET_KEY` در Secrets پروژه Supabase
- Deploy تابع `public-booking` با `verify_jwt=false`
- ساخت Pages Project، تنظیم متغیرهای عمومی و انتشار Direct Upload با Pages API
- تست `/api/config` و دریافت Catalog واقعی از Supabase قبل از اعلام اتصال موفق
- ثبت مرحله‌ها و خطاهای نصب برای هر مشتری

**مواردی که هنوز نیازمند تکمیل/تست هستند:** اتصال خودکار زیردامنه‌های `datadate.ir` به Pages مشتری (به‌دلیل تفاوت حساب Cloudflare و نیاز به معماری Proxy/DNS مرکزی)، Rollback نسخه فرم، و تست End-to-End روی یک پروژه آزمایشی واقعی. بنابراین این نسخه را تا انجام تست واقعی، Production-ready فرض نکن.

## پیش‌نیازها

- یک حساب Cloudflare اصلی که Zone دامنه `datadate.ir` روی آن است.
- Node.js 20+ و Wrangler.
- D1 Database و R2 Bucket در حساب اصلی.
- برای هر مشتری: Cloudflare API Token اختصاصی با دسترسی‌های حداقلی:
  - Account Settings: Read (برای بررسی حساب)
  - Cloudflare Pages: Edit (برای ساخت و مدیریت Pages)
  - در مرحله اتوماسیون DNS، Zone DNS: Edit فقط برای Zone تحت مدیریت خودت اضافه می‌شود.
- Supabase Project URL، Publishable Key، booking slug و Turnstile Site Key عمومی همان مشتری.
- Supabase Personal Access Token محدود به همان پروژه با مجوزهای Project Read، Database Migrations Write، Edge Functions Write و Edge Function Secrets Write. توکن در D1 رمزنگاری می‌شود.
- Turnstile Secret Key همان Widget؛ در D1 رمزنگاری و هنگام نصب فقط در Supabase ثبت می‌شود. هرگز به Pages یا مرورگر ارسال نمی‌شود.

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


## بسته انتشار خودکار

Workflow در `.github/workflows/cloudflare-form-ci.yml` علاوه بر typecheck، Build و Pages Functions را کامپایل می‌کند و ZIP استاندارد `form-release-bundle` را می‌سازد. اگر مخزن `nobat_pwa_solo` خصوصی باشد، Repository Secret با نام `NOBAT_REPO_TOKEN` در GitHub تعریف کن تا Workflow بتواند سورس Migration و تابع را دریافت کند.

ساختار ZIP مورد انتظار:
- `dist/index.html`
- `dist/_worker.js`
- `dist/functions-filepath-routing-config.json`
- `supabase/migrations/20261208100000_cloudflare_public_booking_hardening.sql`
- `supabase/functions/public-booking.zip`

بعد از اضافه‌شدن Migration جدید D1، روی Worker مرکزی این دستور را دوباره اجرا کن:
`npx wrangler d1 migrations apply datadate-installer --remote`

نکته: نصب خودکار از Supabase Management API استفاده می‌کند. PAT باید مجوزهای لازم برای Migration، Deploy تابع و Secrets را داشته باشد؛ اگر Supabase دسترسی Migration را برای آن پروژه/حساب محدود کرده باشد، نصب متوقف و خطای واقعی را ثبت می‌کند. هیچ‌گاه در این حالت وضعیت «متصل» نمایش داده نمی‌شود.

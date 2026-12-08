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

**مواردی که هنوز نیازمند تکمیل/تست هستند:** Rollback نسخه فرم و تست End-to-End واقعی روی یک پروژه آزمایشی. بنابراین این نسخه را تا انجام تست واقعی، Production-ready فرض نکن.

## پیش‌نیازها

- یک حساب Cloudflare اصلی که Zone دامنه `datadate.ir` روی آن است.
- API Token مرکزی با دسترسی‌های DNS Read + DNS Write و Workers Routes Read + Workers Routes Write فقط روی Zone `datadate.ir`؛ مقدار آن به‌عنوان Secret با نام `PRIMARY_ZONE_TOKEN` ثبت می‌شود.
- Node.js 20+ و Wrangler.
- D1 Database و R2 Bucket در حساب اصلی.
- برای هر مشتری: Cloudflare API Token اختصاصی با دسترسی‌های حداقلی:
  - Account Settings: Read (برای بررسی حساب)
  - Cloudflare Pages Read + Cloudflare Pages Edit (برای ساخت و مدیریت Pages)
  - Turnstile Edit (برای ساخت خودکار Widget مشتری)
- Supabase Project URL و booking slug همان مشتری؛ Publishable Key و Turnstile Site Key به‌صورت خودکار دریافت/ساخته می‌شوند.
- Supabase Personal Access Token محدود به همان پروژه با مجوزهای Project Read، Secrets Read، Database Write (برای SQL Query API)، Edge Functions Write و Edge Function Secrets Write. توکن در D1 رمزنگاری می‌شود.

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

سه Secret بساز:

```bash
openssl rand -base64 32 | npx wrangler@latest secret put ENCRYPTION_KEY
SETUP_KEY=$(openssl rand -hex 32)
printf "%s" "$SETUP_KEY" | npx wrangler@latest secret put SETUP_KEY
echo "کلید راه‌اندازی را برای ورود اول ذخیره کن: $SETUP_KEY"
npx wrangler@latest secret put PRIMARY_ZONE_TOKEN
```

قبل از Deploy، مقدار `PRIMARY_ZONE_ID` را در `wrangler.toml` با Zone ID دامنه `datadate.ir` جایگزین کن. Token مرکزی فقط برای خواندن/ساخت CNAME و خواندن/ساخت Worker Route زیردامنه‌های مشتری استفاده می‌شود.

کلید دوم را موقتاً نگه دار؛ هنگام اولین ورود به پنل، آن را به همراه رمز اصلی وارد می‌کنی. رمز اصلی حداقل ۱۴ کاراکتر باشد. پس از راه‌اندازی اولیه می‌توانی Secret مربوط به SETUP_KEY را حذف کنی.

Deploy:

```bash
npx wrangler@latest deploy
```

سپس در Cloudflare Worker → Settings → Domains & Routes دامنه `install.datadate.ir` را اضافه کن. برای محافظت بیشتر، Cloudflare Access را نیز روی همین hostname محدود به ایمیل خودت فعال کن.

## پیش‌نیاز مهم Supabase

این نصب‌کننده یک پروژه خالی Nobat را از صفر نمی‌سازد. پروژه Supabase مشتری باید از قبل به اپ Nobat متصل باشد و Migrationهای اصلی اپ (جداول کسب‌وکار، مشتریان، خدمات، ساعات کاری و مجوزها) روی آن اعمال شده باشند. نصب‌کننده فقط لایه رزرو عمومی Cloudflare، توابع SQL لازم، Edge Function، Secretها و Storage bucket رسید را اضافه و تست می‌کند. مقدار `booking_slug` باید با `settings.profile.public_slug` همان سالن در Supabase یکی باشد؛ وگرنه تست Catalog عمداً ناموفق می‌شود.

## نصب مشتری

1. در GitHub Actions، Workflow با نام `Cloudflare booking form CI and release package` را اجرا کن.
2. Artifact با نام `form-release-bundle` را دانلود کن.
3. در پنل مرکزی، تب «نسخه‌های فرم» را باز کن و ZIP را با شماره نسخه جدید بارگذاری کن.
4. «افزودن مشتری» را بزن و اطلاعات را وارد کن:
   - Cloudflare API Token محدود به Account مشتری با مجوز Account Read و Pages Write.
   - Supabase Project URL و PAT با مجوز Project Read، Secrets Read، Database Write، Edge Functions Write و Edge Function Secrets Write.
   - booking slug؛ Publishable Key با PAT خوانده می‌شود و Turnstile Widget به‌همراه Site Key و Secret به‌صورت خودکار در Cloudflare ساخته می‌شود.
5. «بررسی توکن» و «بررسی دسترسی Supabase» را اجرا کن، سپس مشتری را ذخیره کن.
6. روی «نصب و اتصال خودکار» بزن. پنل پروژه Pages را می‌سازد، Migration را اعمال می‌کند، Turnstile Secret را در Supabase ثبت می‌کند، تابع `public-booking` را Deploy می‌کند، فرم را منتشر می‌کند و Catalog واقعی را تست می‌کند.

**توجه:** تا وقتی Workflow و بسته انتشار را ایجاد و بارگذاری نکرده‌ای، دکمه نصب فعال نخواهد شد. هنگام نصب، پنل در Zone مرکزی CNAME زیردامنه مشتری را می‌سازد و Worker Route اختصاصی همان hostname را به `datadate-installer` متصل می‌کند؛ سپس درخواست‌ها را به Pages پروژه مشتری Proxy می‌کند.

## نکته‌های امنیتی

- کلید رمزنگاری را گم نکن؛ بدون آن توکن‌های ذخیره‌شده قابل بازیابی نیستند.
- در صورت افشای توکن مشتری، آن را از Cloudflare Revoke و توکن جدید ثبت کن.
- D1 و R2 را فقط در حساب مرکزی نگه دار؛ R2 عمومی نمی‌شود.
- از پنل مرکزی اسکرین‌شات یا خروجی شامل توکن محرمانه نمی‌سازیم.
- قبل از استفاده عملی، Cloudflare Access را فعال کن و یک بار فرآیند بازیابی رمز/توکن را تست کن.

## موارد باقی‌مانده

- Rollback نسخه‌های Pages از داخل پنل.
- تست End-to-End واقعی روی یک پروژه آزمایشی، شامل رزرو، Turnstile، رسید و رهگیری.

تا انجام این موارد، از نصب روی مشتری واقعی و عملیاتی خودداری کن.


در Cloudflare Workers Builds، Root Directory را `installer/worker`، Build command را `npm install` و Deploy command را `npx wrangler deploy` قرار بده. وابستگی `hash-wasm` برای محاسبه Hash صحیح Assetهای Pages لازم است.

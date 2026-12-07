# چک‌لیست اتصال فرم Cloudflare به Nobat PWA Solo

این سند وضعیت قرارداد فعلی را مشخص می‌کند. فرم هیچ جدول رزرو مستقلی ایجاد نمی‌کند و تمام داده‌ها از Supabase همان سالن دریافت می‌شوند.

## قرارداد Catalog

پاسخ Edge Function `public-booking?action=catalog` شامل این بخش‌هاست:

- `business.name`, `phone`, `address`, `city`
- `business.logo_url`, `business.instagram_url`
- `business.gallery[]` با URLهای HTTPS
- `business.location.address`, `latitude`, `longitude`, `image_url`
- `business.payment.enabled`, `bank_name`, `account_holder`, `card_holder`, `card_number`, `sheba`, `instructions`
- `business.form.theme_id` از ستون `business_settings.booking_form`
- `services[]` با شناسه، عنوان، قیمت مؤثر، مدت، تصویر و `deposit_toman`

گالری، اطلاعات پرداخت و شناسه عمومی از `business_settings.settings` خوانده می‌شوند. مبلغ بیعانه از ستون `services.deposit_toman` می‌آید؛ مبلغ ارسالی مرورگر مبنای تصمیم سرور نیست.

## وضعیت پیاده‌سازی

| بخش | وضعیت |
|---|---|
| Cloudflare Pages و Pages Functions هم‌مبدأ | پیاده‌سازی شده |
| کپی Assetهای شاخه F1 هنگام Build | پیاده‌سازی شده |
| دریافت Catalog و Slots از Supabase | پیاده‌سازی شده |
| اطلاعات عمومی سالن، مکان و Instagram | پیاده‌سازی شده |
| گالری تصاویر و آپلود از Flutter به Supabase Storage | پیاده‌سازی شده |
| تنظیم اطلاعات پرداخت عمومی سالن | پیاده‌سازی شده |
| تعیین بیعانه برای هر خدمت | پیاده‌سازی شده |
| ذخیره و اعمال تم فرم از تنظیمات Flutter | پیاده‌سازی شده |
| الزام رسید برای خدمات دارای بیعانه | پیاده‌سازی شده در Edge Function |
| ذخیره فایل رسید در Storage خصوصی | موجود در مسیر فعلی Edge Function |
| ثبت Appointment + Snapshot + Receipt در یک تراکنش | RPC افزوده شده |
| Rate limit پایدار با هش IP | RPC افزوده شده |
| اعتبارسنجی Turnstile سمت Supabase | پیاده‌سازی شده؛ نیازمند Secret در پروژه |
| لغو یا تغییر نوبت توسط مشتری | غیرفعال |
| تست واقعی روی پروژه آزمایشی مشتری | هنوز انجام نشده |

## تنظیمات Supabase لازم پیش از تست

1. اعمال Migration `20261208100000_cloudflare_public_booking_hardening.sql`.
2. ثبت `TURNSTILE_SECRET_KEY` در Supabase Function Secrets.
3. Deploy تابع `public-booking` با `--no-verify-jwt` فقط پس از اعمال کنترل‌های داخل تابع.
4. بررسی وجود bucketهای `business-logos` و `appointment-receipts` و سیاست‌های Storage.
5. اطمینان از اینکه برای هر سالن یک employee owner فعال و ساعات کاری معتبر وجود دارد؛ موتور زمان‌بندی فعلی از شناسه داخلی owner استفاده می‌کند، حتی اگر در UI مفهوم پرسنل نمایش داده نشود.

## نکته مهم Turnstile

توکن Turnstile یک‌بارمصرف است. Pages Function فقط وجود توکن را بررسی و آن را عبور می‌دهد؛ Supabase Edge Function تنها محل اعتبارسنجی واقعی با Secret است. توکن نباید در دو سمت جداگانه Verify شود.

## موارد باقی‌مانده قبل از Production

- امکان ویرایش عنوان/زیرعنوان، ترتیب بخش‌ها و نمایش/عدم نمایش هر بخش از `business_settings.booking_form`؛ در حال حاضر انتخاب سه تم رنگی از Flutter ذخیره و روی فرم اعمال می‌شود.
- تست end-to-end واقعی برای Catalog، Slots، رزرو بدون بیعانه، رزرو با بیعانه، رسید، رهگیری و رزروهای هم‌زمان.
- اجرای Deno type-check و Flutter analyze و رفع تمام خطاها.
- بررسی Supabase Security/Performance Advisors پس از اعمال Migration.
- آزمون بازیابی خطا در صورت موفقیت آپلود فایل و شکست تراکنش دیتابیس.
- بررسی سیاست‌های نگهداری و پاک‌سازی فایل‌های گالری حذف‌شده و رکوردهای قدیمی rate limit.

تا زمانی که Migration و Edge Function روی پروژه آزمایشی Deploy و سناریوهای بالا تست نشده‌اند، این نسخه را Production-ready تلقی نکنید.

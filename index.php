<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

use App\Branding;
use App\Helpers;
use App\Location;
use App\Settings;

$brandName = trim((string) Settings::get('brand_name', 'امیر')) ?: 'امیر';
$brandSubtitle = trim((string) Settings::get('brand_subtitle', ''));
$instagram = trim((string) Settings::get('instagram_url', ''));if(!filter_var($instagram,FILTER_VALIDATE_URL)||strtolower((string)parse_url($instagram,PHP_URL_SCHEME))!=='https')$instagram='';
$instagramHandle = $instagram !== '' ? '@' . trim((string) parse_url($instagram, PHP_URL_PATH), '/') : '';
$profileUrl = Branding::profileUrl();
$location = Location::publicData();
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#85837f">
  <meta name="description" content="رزرو آنلاین نوبت <?= Helpers::e($brandName) ?>">
  <meta name="csrf-token" content="<?= Helpers::e(Helpers::csrfToken()) ?>">
  <meta name="app-base" content="<?= Helpers::e(app_base_path()) ?>">
  <title>رزرو آنلاین | <?= Helpers::e($brandName) ?></title>
  <link rel="icon" href="<?= Helpers::e(Branding::faviconUrl()) ?>">
  <link rel="stylesheet" href="<?= app_url('/assets/styles.css?v=3.10.0') ?>">
  <link rel="stylesheet" href="<?= app_url('/assets/location-section.css?v=1.0.0') ?>">
</head>
<body>
  <header class="site-header" aria-label="سربرگ سایت">
    <nav class="header-inner" aria-label="دسترسی اصلی">
      <a class="brand" href="#top" aria-label="<?= Helpers::e($brandName) ?>">
        <span class="brand-mark" aria-hidden="true"><?php if($profileUrl!==''):?><img src="<?=Helpers::e($profileUrl)?>" width="54" height="54" alt=""><?php else:?><?= Helpers::e(mb_substr($brandName, 0, 1)) ?><?php endif;?></span>
        <span class="brand-copy">
          <span class="brand-name-line"><strong id="brandName"><?= Helpers::e($brandName) ?></strong><img class="verified-badge" src="<?=app_url('/assets/icons/verified-badge.svg')?>" width="19" height="19" alt="تأییدشده"></span>
          <?php if ($brandSubtitle !== ''): ?><small id="brandSubtitle"><?= Helpers::e($brandSubtitle) ?></small><?php endif; ?>
        </span>
      </a>
      <?php if ($instagram !== ''): ?>
        <a id="instagramLink" class="social-button" href="<?= Helpers::e($instagram) ?>" target="_blank" rel="noopener noreferrer" aria-label="اینستاگرام <?= Helpers::e($brandName) ?>">
          <img src="<?= app_url('/assets/icons/instagram.svg') ?>" width="20" height="20" alt="">
          <?php if ($instagramHandle !== '@'): ?><span><?= Helpers::e($instagramHandle) ?></span><?php endif; ?>
        </a>
      <?php else: ?>
        <span id="instagramLink" class="social-button is-disabled" aria-label="اینستاگرام هنوز تنظیم نشده است">
          <img src="<?= app_url('/assets/icons/instagram.svg') ?>" width="20" height="20" alt="">
        </span>
      <?php endif; ?>
    </nav>
  </header>

  <main id="top" class="page-shell">
    <section class="booking-intro" aria-labelledby="page-title">
      <p class="eyebrow">رزرو آنلاین</p>
      <h1 id="page-title">نوبت خود را ثبت کنید</h1>
      <p>همه مراحل رزرو در یک صفحه — اطلاعات، خدمت، تاریخ، ساعت و رسید پرداخت</p>
    </section>

    <form id="bookingForm" class="booking-card" action="<?= app_url('/api/submit.php') ?>" method="post" enctype="multipart/form-data" novalidate>
      <input class="honeypot-field" type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">
      <div id="formErrorSummary" class="form-error-summary" role="alert" tabindex="-1" hidden><h2>لطفاً موارد زیر را کامل کنید</h2><ul></ul></div>
      <div id="bookingUnavailable" class="inline-alert" hidden></div>

      <section class="form-section personal-section" aria-labelledby="personal-title">
        <div class="section-heading compact-heading"><h2 id="personal-title"><span>۱.</span> اطلاعات تماس</h2></div>
        <div class="field-group">
          <label for="fullName">نام و نام خانوادگی</label>
          <input id="fullName" name="name" type="text" autocomplete="name" maxlength="60" placeholder="نام کامل خود را وارد کنید" aria-describedby="nameError" required>
          <p class="field-error" id="nameError" role="alert"></p>
        </div>
        <div class="field-group">
          <label for="phone">شماره موبایل</label>
          <input id="phone" class="latin-input" name="phone" type="tel" inputmode="numeric" autocomplete="tel" maxlength="11" placeholder="شماره ۱۱ رقمی موبایل" aria-describedby="phoneError" required>
          <p class="field-error" id="phoneError" role="alert"></p>
        </div>
      </section>

      <section class="form-section service-section" aria-labelledby="service-title">
        <div class="section-heading">
          <h2 id="service-title"><span>۲.</span> انتخاب خدمت</h2>
          <p>خدمت مورد نظر را انتخاب کنید؛ ظرفیت‌ها به‌صورت لحظه‌ای بررسی می‌شوند.</p>
        </div>
        <h3 class="option-label">خدمات فعال</h3>
        <div id="serviceGrid" class="service-grid" role="group" aria-label="انتخاب خدمت">
          <div class="option-skeleton"></div><div class="option-skeleton"></div>
        </div>
        <p id="serviceNote" class="service-note" aria-live="polite" hidden></p>
        <p class="section-error" id="serviceError" role="alert"></p>
      </section>

      <section class="form-section date-section" aria-labelledby="date-title">
        <div class="section-heading">
          <h2 id="date-title"><span>۳.</span> انتخاب روز</h2>
          <p>روز مورد نظر را لمس کنید</p>
        </div>
        <div id="dateGrid" class="date-grid" role="group" aria-label="انتخاب تاریخ">
          <div class="date-skeleton"></div><div class="date-skeleton"></div><div class="date-skeleton"></div>
        </div>
        <p class="section-error" id="dateError" role="alert"></p>
      </section>

      <section class="form-section time-section" aria-labelledby="time-title">
        <div class="section-heading">
          <h2 id="time-title"><span>۴.</span> انتخاب ساعت</h2>
          <p>ساعت‌های آزاد بر پایه مدت خدمت و بازه ساعتی مجاز آن نمایش داده می‌شوند</p>
        </div>
        <div class="slots-header"><strong>ساعت‌های آزاد</strong><span id="selectedDateLabel">ابتدا خدمت و روز را انتخاب کنید</span></div>
        <div id="emptyState" class="empty-state" aria-live="polite">
          <img class="calendar-icon" src="<?= app_url('/assets/icons/calendar.webp') ?>" width="82" height="82" alt="" aria-hidden="true">
          <strong>ابتدا اطلاعات نوبت را انتخاب کنید</strong>
          <p>پس از انتخاب خدمت و تاریخ،<br>ساعت‌های آزاد واقعی نمایش داده می‌شوند</p>
        </div>
        <div id="slotsLoading" class="slots-loading" hidden><span></span><p>در حال بررسی ظرفیت واقعی…</p></div>
        <div id="timeGrid" class="time-grid" role="group" aria-label="انتخاب ساعت" hidden></div>
        <p class="section-error" id="timeError" role="alert"></p>
      </section>

      <section id="paymentSection" class="payment-section" aria-labelledby="payment-title">
        <h2 id="payment-title">۵. پرداخت و رسید</h2>
        <div id="paymentNotConfigured" class="payment-config-note" hidden>پرداخت بیعانه برای این خدمت فعال نیست؛ نوبت بدون پرداخت ثبت می‌شود.</div>
        <div id="paymentMethods" class="payment-methods" hidden role="radiogroup" aria-label="انتخاب روش پرداخت">
          <button id="cardTransferMethod" class="payment-method is-selected" type="button" role="radio" aria-checked="true" data-method="card_transfer"><span><svg viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18M8 15h3"/></svg></span><strong>کارت‌به‌کارت</strong><small>روش پیش‌فرض</small></button>
          <button id="balePayMethod" class="payment-method" type="button" role="radio" aria-checked="false" data-method="bale_pay" hidden><span><svg viewBox="0 0 24 24"><path d="M6 3h12a3 3 0 0 1 3 3v12a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3V6a3 3 0 0 1 3-3Z"/><path d="m8 12 3 3 5-6"/></svg></span><strong>بله‌پی</strong><small>پرداخت با لینک امن</small></button>
        </div>
        <div id="bankContent" hidden>
          <div class="bank-card" aria-label="اطلاعات کارت بانکی سالن">
            <div class="bank-card-top">
              <span class="bank-chip" aria-hidden="true"><i></i><i></i><i></i></span>
              <svg id="bankFallbackIcon" class="card-symbol" viewBox="0 0 32 32" aria-hidden="true"><path d="M9 26V14a7 7 0 0 1 14 0v12M12 26v-8a4 4 0 0 1 8 0v8"></path></svg>
              <img id="bankLogo" class="bank-card-logo" src="<?= app_url('/assets/banks/sepah.png') ?>" alt="بانک سپه" hidden>
            </div>
            <p id="maskedCardNumber" class="card-number" dir="ltr">•••• &nbsp;•••• &nbsp;•••• &nbsp;••••</p>
            <div class="bank-card-bottom">
              <span><small>دارنده کارت</small><strong id="cardHolder">—</strong></span>
              <span><small>نوع کارت</small><strong id="cardLabel">کارت‌بانکی</strong></span>
            </div>
          </div>
          <div class="card-actions">
            <button id="toggleCard" class="light-pill" type="button" aria-expanded="false">نمایش کامل</button>
            <button id="copyCard" class="dark-pill" type="button"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="8" y="8" width="11" height="11" rx="2"></rect><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"></path></svg><span>کپی شماره کارت</span></button>
          </div>
        </div>
        <div id="balePayInfo" class="bale-pay-info" hidden><span><svg viewBox="0 0 24 24"><path d="M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Z"/><path d="M12 8v5M12 17h.01"/></svg></span><p>با ادامه، ابتدا وارد ربات بله می‌شوید و فاکتور امن برای همان حساب ارسال می‌شود. نوبت فقط پس از پرداخت موفق و تأیید وبهوک ثبت خواهد شد.</p></div>

        <div class="price-summary" aria-live="polite">
          <div class="summary-row"><span>هزینه کل خدمت</span><strong id="servicePrice">۰ تومان</strong></div>
          <div class="summary-row"><span>بیعانه (واریز الزامی)</span><strong id="depositPrice">۰ تومان</strong></div>
        </div>
        <div id="transferBox" class="transfer-box" hidden>
          <div class="transfer-copy"><strong>مبلغ واریزی در همراه بانک</strong><p>در اپ همراه‌بانک مبلغ را به ریال وارد کنید (۱ تومان = ۱۰ ریال)</p></div>
          <div class="transfer-amount"><span id="rialAmount">۰</span><small>ریال</small><button id="copyAmount" type="button" aria-label="کپی مبلغ واریزی">کپی</button></div>
        </div>
        <aside id="paymentNotice" class="payment-notice" aria-labelledby="notice-title" hidden>
          <strong id="notice-title">توجه مهم:</strong>
          <p>مبلغ بیعانه پس از واریز به هیچ عنوان <b>قابل استرداد یا بازگشت نمی‌باشد.</b> لطفاً قبل از پرداخت، اطلاعات نوبت خود را با دقت بررسی کنید.</p>
        </aside>
        <div id="uploaderWrap" class="uploader-wrap" hidden>
          <input id="receiptInput" name="receipt" class="visually-hidden" type="file" accept="image/jpeg,image/png,.jpg,.jpeg,.png" aria-describedby="receiptHelp receiptError">
          <label id="uploadArea" class="upload-area" for="receiptInput" tabindex="0">
            <span class="upload-copy"><strong>آپلود تصویر رسید پرداخت بیعانه <em>*</em></strong><small id="receiptHelp">از گالری موبایل عکس رسید را انتخاب کنید</small></span>
            <span class="upload-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5"></path><path d="M5 13v5a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-5"></path></svg></span>
          </label>
          <div id="receiptPreview" class="receipt-preview" hidden><img id="previewImage" src="" alt="پیش‌نمایش رسید انتخاب‌شده"><div><strong id="fileName"></strong><small id="fileMeta"></small><div class="preview-actions"><button id="replaceReceipt" type="button">تعویض تصویر</button><button id="removeReceipt" type="button">حذف</button></div></div></div>
          <p class="field-error upload-error" id="receiptError" role="alert"></p>
        </div>
      </section>

      <button id="submitButton" class="submit-button" type="submit" disabled><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m21 3-7.5 18-3.8-7.7L2 9.5 21 3Z"></path><path d="m9.7 13.3 4.8-4.8"></path></svg><span class="button-label">ثبت درخواست نوبت</span><span class="button-loader" aria-hidden="true"></span></button>
      <p class="footer-note">تمام ظرفیت‌ها، قیمت‌ها و اطلاعات پرداخت در سرور اعتبارسنجی می‌شوند.</p>
      <div id="successState" class="success-state" role="status" hidden><span class="success-icon" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m6.5 12.5 3.5 3.5 7.5-8"></path></svg></span><h2 id="successTitle">درخواست نوبت ثبت شد</h2><p id="successMessage">درخواست شما در انتظار تأیید نهایی مدیر است. پس از تأیید، در صورت فعال‌بودن پیامک، اطلاع‌رسانی انجام می‌شود.</p><span id="bookingCode" class="booking-code"></span><a id="balePayButton" class="bale-pay-button" href="#" target="_blank" rel="noopener noreferrer" hidden>بازکردن بله و پرداخت فاکتور</a></div>
    </form>
    <?php if($location!==null):?><section class="location-section" aria-labelledby="location-title"><div class="location-heading"><span>موقعیت مجموعه</span><h2 id="location-title">مسیریابی تا <?=Helpers::e($brandName)?></h2><p>برای انتخاب مسیریاب، کارت موقعیت را لمس کنید.</p></div><button id="openLocationDrawer" class="location-card" type="button" aria-haspopup="dialog" aria-controls="locationDrawer"><span class="location-image"><img src="<?=Helpers::e($location['image_url'])?>" alt="تصویر موقعیت <?=Helpers::e($brandName)?>" loading="lazy"><span class="location-image-shade"></span><span class="location-pin" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg></span></span><span class="location-card-copy"><span><small>آدرس دقیق</small><strong><?=Helpers::e($location['address'])?></strong></span><span class="location-open-label">انتخاب مسیریاب <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg></span></span></button></section><?php endif;?>
  </main>
  <?php if($location!==null):?><dialog id="locationDrawer" class="location-drawer" aria-labelledby="location-drawer-title"><div class="location-drawer-shell"><div class="drawer-handle" aria-hidden="true"></div><header><div><span>مسیریابی هوشمند</span><h2 id="location-drawer-title">با کدام برنامه حرکت می‌کنید؟</h2></div><button id="closeLocationDrawer" class="drawer-close" type="button" aria-label="بستن پنجره مسیریابی"><svg viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></svg></button></header><p class="drawer-address"><?=Helpers::e($location['address'])?></p><div class="navigation-app-grid"><?php foreach($location['links']as$link):?><a class="navigation-app" data-app="<?=Helpers::e($link['key'])?>" data-copy-destination="<?=$link['copy_destination']?'1':'0'?>" data-destination="<?=Helpers::e($location['latitude'].','.$location['longitude'].' — '.$location['address'])?>" href="<?=Helpers::e($link['url'])?>" target="_blank" rel="noopener noreferrer"><span class="navigation-app-icon" aria-hidden="true"><?php if(!empty($link['icon_url'])):?><img src="<?=Helpers::e($link['icon_url'])?>" width="28" height="28" alt="" loading="lazy"><?php else:?><svg viewBox="0 0 24 24"><path d="M5 19 9 5l4 6 6-2-4 10-5-5-5 5Z"/></svg><?php endif;?></span><span><strong><?=Helpers::e($link['label'])?></strong><small><?=$link['copy_destination']?'کپی مقصد و بازکردن وب‌اپ':'بازکردن مسیر تا مقصد'?></small></span><svg class="navigation-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg></a><?php endforeach;?></div><small class="drawer-note">مبدأ توسط برنامه مسیریاب و با موقعیت فعلی شما تعیین می‌شود.</small></div></dialog><?php endif;?>
  <div id="toast" class="toast" role="status" aria-live="polite"></div>
  <script src="<?= app_url('/assets/app.js?v=3.10.0') ?>" defer></script>
  <?php if($location!==null):?><script src="<?=app_url('/assets/location.js?v=1.0.0')?>" defer></script><?php endif;?>
</body>
</html>

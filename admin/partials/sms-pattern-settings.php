<?php
use App\Helpers;
// Included only by the permission-checked settings page; all values here are NON-secret.
if(!defined('APP_ROOT')){http_response_code(404);exit;}
try{$patternOptions=\App\Sms\PatternConfig::options($s);}catch(Throwable){$patternOptions=['mode'=>'normal','transport'=>'rest','ids'=>[]];}
$nonce=bin2hex(random_bytes(16));
?>
<section id="sms-patterns" class="panel">
 <div class="panel-heading"><div><span class="heading-icon blue"><?=sideIcon('message')?></span><span><h2>ارسال عادی یا پترن ملی‌پیامک</h2><p>REST پیش‌فرض است؛ SOAP2 متد SendByBaseNumber2 را با HTTPS و cURL فراخوانی می‌کند.</p></span></div></div>
 <div class="settings-notice"><p>نام کاربری و <b>APIKey حساب</b> را در بخش بالا ذخیره کنید. نام پارامتر وب‌سرویس «password» است، اما مقدار آن APIKey است، نه رمز ورود پنل. مقدارهای ذخیره‌شده دوباره به مرورگر فرستاده نمی‌شوند.</p></div>
 <form class="admin-form ajax-form" data-endpoint="<?=app_url('/admin/api/settings.php')?>" data-type="sms_patterns">
  <div class="form-grid">
   <div class="form-field"><label>نوع ارسال</label><select name="sms_mode" data-sms-mode><option value="normal" <?=$patternOptions['mode']==='normal'?'selected':''?>>عادی — متن کامل</option><option value="pattern" <?=$patternOptions['mode']==='pattern'?'selected':''?>>پترن — فقط متغیرها</option></select></div>
   <div class="form-field"><label>روش پترن</label><select name="sms_pattern_transport"><option value="rest" <?=$patternOptions['transport']==='rest'?'selected':''?>>REST / BaseServiceNumber (پیشنهادی)</option><option value="soap2" <?=$patternOptions['transport']==='soap2'?'selected':''?>>SOAP / SendByBaseNumber2</option></select></div>
   <?php foreach(\App\Sms\PatternConfig::TYPES as $type=>$spec):$id=(int)($patternOptions['ids'][$type]??0);?>
   <div class="form-field"><label><?=Helpers::e($spec['label'])?> — Body ID</label><input name="<?=Helpers::e($spec['key'])?>" type="number" min="1" max="2147483647" step="1" dir="ltr" value="<?=$id?:''?>" placeholder="کد پترن تأییدشده"><small><?=count($spec['fields'])?> متغیر؛ ترتیب در راهنمای زیر.</small></div>
   <?php endforeach;?>
   <div class="form-field wide"><div class="settings-notice"><p>تأیید مشتری: نام مشتری؛ تاریخ جلالی؛ ساعت؛ شماره تماس مدیر<br>اعلان مدیر: نام مدیر؛ نام مشتری؛ تاریخ؛ ساعت<br>لغو: نام مشتری؛ کد پیگیری — <b>بدون علت لغو</b><br>جابه‌جایی: نام مشتری؛ کد پیگیری؛ تاریخ جدید؛ ساعت جدید<br>یادآوری: نام مدیر؛ نام مشتری؛ تاریخ؛ ساعت؛ دقیقه یادآوری؛ کد پیگیری</p><p>در حالت پترن برای هر نوع فعال، Body ID مستقل لازم است. تنظیم نامعتبر باعث ارسال متن کامل به عنوان جایگزین نمی‌شود. داده صف‌شده، Body ID و ترتیب متغیر زمان ثبت خود را نگه می‌دارد.</p></div></div>
   <div class="form-field wide"><button class="form-submit" type="submit">ذخیره حالت و پترن‌ها</button></div>
  </div>
 </form>
</section>
<?php if(\App\Auth::can('sms.manage')):?>
<section id="sms-test" class="panel">
 <div class="panel-heading"><div><span class="heading-icon pink"><?=sideIcon('message')?></span><span><h2>تست واقعی ارسال SMS</h2><p>با تنظیمات ذخیره‌شده و همان Provider؛ هر تست حداکثر یک تلاش دارد و می‌تواند اعتبار مصرف کند.</p></span></div></div>
 <form id="smsTestForm" class="admin-form" data-endpoint="<?=app_url('/admin/api/sms-test.php')?>">
  <input name="nonce" type="hidden" value="<?=$nonce?>">
  <div class="form-grid">
   <div class="form-field"><label>گیرنده تست</label><input name="recipient" dir="ltr" required inputmode="tel" placeholder="09123456789" maxlength="20"></div>
   <div class="form-field"><label>نوع تست</label><select name="mode"><option value="normal">عادی</option><option value="pattern">پترن ملی‌پیامک</option></select></div>
   <div class="form-field" data-pattern-test hidden><label>Body ID تست</label><input name="body_id" type="number" min="1" max="2147483647" dir="ltr"></div>
   <div class="form-field" data-pattern-test hidden><label>روش ارسال</label><select name="transport"><option value="rest">REST / BaseServiceNumber</option><option value="soap2">SOAP / SendByBaseNumber2</option></select></div>
   <div class="form-field" data-pattern-test hidden><label>تعداد متغیر مورد انتظار (اختیاری)</label><input name="expected_count" type="number" min="1" max="20"></div>
   <div class="form-field wide"><label data-sms-test-text-label>متن کامل پیامک</label><textarea name="text" required maxlength="2000" placeholder="در حالت پترن: علی رضایی;۱۴۰۵/۰۶/۱۸;۱۴:۳۰"></textarea></div>
   <div class="form-field wide"><label><input name="confirm_send" type="checkbox" required> ارسال واقعی به شماره واردشده و مصرف احتمالی اعتبار را تأیید می‌کنم.</label><small>این تست حتی با خاموش بودن ارسال خودکار SMS اجرا می‌شود؛ برای آزمایش امن قبل از فعال‌سازی. موفقیت یعنی پذیرش توسط سرویس، نه تضمین تحویل گوشی.</small></div>
   <div class="form-field wide"><button class="form-submit" type="submit">ارسال یک پیامک تست</button></div>
   <div class="form-field wide"><output id="smsTestResult" role="status" aria-live="polite"></output></div>
  </div>
 </form>
</section>
<?php endif;?>

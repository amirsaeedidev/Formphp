# فهرست تغییرات نسبت به ZIP اولیه

> این فهرست، گزارش تاریخی مهاجرت اولیه SQLite→MySQL است. تغییرات تکمیلی SMS در `SMS-CHANGES.json` و `mysql-to-sms.patch` ثبت شده‌اند؛ گزارش تست تازه در `SMS-TEST-REPORT.fa.md` است.


فایل‌های موجود تغییرکرده: **43**. هیچ فایل کد، asset یا داده دیتابیس اصلی حذف نشده است. نشست‌های موقت مرورگر از بسته استقرار کنار گذاشته شده‌اند؛ نسخه اولیه آنها در ZIP اصلی دست‌نخورده محفوظ است.

## فایل‌های تغییرکرده

- `.htaccess`
- `AUDIT-REPORT.md`
- `BACKUP/.htaccess`
- `CPANEL-DEPLOY.md`
- `README.md`
- `admin/api/action.php`
- `admin/api/backup.php`
- `admin/api/branding-assets.php`
- `admin/api/calendar.php`
- `admin/api/card-logo.php`
- `admin/api/catalog.php`
- `admin/api/location-map.php`
- `admin/api/schedule.php`
- `admin/api/settings.php`
- `admin/appointments.php`
- `admin/backup-file.php`
- `admin/customers.php`
- `admin/settings.php`
- `admin/waiting-list.php`
- `api/bale-status.php`
- `api/bale-webhook.php`
- `api/slots.php`
- `api/submit.php`
- `app/Auth.php`
- `app/BackupService.php`
- `app/BalePayService.php`
- `app/DashboardService.php`
- `app/Database.php`
- `app/ErrorHandler.php`
- `app/RateLimiter.php`
- `app/ReceiptRetentionService.php`
- `app/ScheduleService.php`
- `app/Settings.php`
- `app/SmsService.php`
- `app/bootstrap.php`
- `database/schema.sql`
- `router.php`
- `scripts/audit.php`
- `scripts/install.php`
- `storage/.htaccess`
- `tests/bale_payment_regression.php`
- `tests/platform_enhancements_regression.php`
- `tests/schedule_regression.php`

## فایل‌های جدید

- `app/.htaccess`
- `app/Config.php`
- `app/DataArchive.php`
- `app/Installer.php`
- `app/MysqlPDO.php`
- `app/NativeStatement.php`
- `config-example/.htaccess`
- `config-example/booking-config.example.php`
- `database/.htaccess`
- `database/archive-schema.json`
- `docs/CHANGES.md`
- `docs/MIGRATION-REPORT.fa.md`
- `docs/SQL-CHANGES.md`
- `docs/source-to-mysql.patch`
- `migration/.htaccess`
- `migration/pre-mysql-consistent.sqlite`
- `migration/pre-mysql-consistent.sqlite.sha256`
- `migration/source-v16.manifest.json`
- `migration/source-v16.mbbackup`
- `scripts/.htaccess`
- `scripts/migrate-mysql.php`
- `scripts/mysql-bootstrap.php`
- `setup-mysql.php`
- `storage/sessions/.gitkeep`
- `tests/.htaccess`
- `tests/http_regression.py`
- `tests/mysql-test-bootstrap.php`
- `tests/mysql_safety_regression.php`
- `tools/.htaccess`
- `tools/export_sqlite.py`

## شواهد و مستندات تاریخی

- `docs/evidence/`: inventory اولیه، schema/indexها، SQL inventory، lint، hash/count و خروجی تست‌های موفق.
- `docs/historical/`: راهنماهای اصلی SQLite با برچسب تاریخی؛ برای استقرار جدید اجرا نشوند.

## نشست‌های موقت مستقرنشده

- `storage/sessions/sess_023dbe8aff9a1bfc7883c50c8a46d123`
- `storage/sessions/sess_10eb31477ffd26551cb6fd646f66d425`
- `storage/sessions/sess_111088e2b414d49c4da50d88c253255b`
- `storage/sessions/sess_170674882e2ff298a530c5b30d98730b`
- `storage/sessions/sess_35bfe135d31535c9db3c8a348e091e17`
- `storage/sessions/sess_56975b5e28f63a8bd9a64b95e6fdb3c3`
- `storage/sessions/sess_599c43eaed3c23165441904e494d690e`
- `storage/sessions/sess_6b6d3c160af4e0feda5707ac8d5f43f4`
- `storage/sessions/sess_a52344d40ab1a476772bfd5956add73f`
- `storage/sessions/sess_d2f327cb4fff00fcc2e6d2e4e38bdf4b`
- `storage/sessions/sess_da7747bf5c0dcc8830d801009f059d1d`
- `storage/sessions/sess_dc999b2ca18af184e709cb2ec5f7cf2a`
- `storage/sessions/sess_e4e5d43f9970ce29ae58fdd05cb0e2d0`
- `storage/sessions/sess_fb005549090bc15302fa3294036d1711`

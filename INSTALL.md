# Wallet Module — Installation Guide
# راهنمای نصب ماژول کیف پول

## نصب

1. پوشه‌های زیر را به WHMCS خود کپی کنید:
   ```
   modules/addons/wallet/    →  whmcs/modules/addons/wallet/
   modules/gateways/walletpay.php         →  whmcs/modules/gateways/walletpay.php
   modules/gateways/walletpay_process.php →  whmcs/modules/gateways/walletpay_process.php
   ```

2. در پنل ادمین WHMCS بروید به:
   **Setup → Addon Modules → Wallet / کیف پول → Activate**

3. بعد از فعال‌سازی به تنظیمات (Configure) بروید و موارد زیر را تنظیم کنید:
   - `min_balance_percent`: حداقل درصد موجودی برای سرویس‌های ساعتی (پیش‌فرض: ۲۰%)
   - `allow_partial_payment`: اجازه پرداخت ترکیبی (کیف پول + درگاه)
   - `allow_payment_choice`: کاربر بتواند روش پرداخت را انتخاب کند
   - `hourly_cron_enabled`: محاسبه ساعتی فعال باشد
   - `low_balance_threshold`: آستانه هشدار موجودی کم

4. برای فعال‌سازی درگاه پرداخت:
   **Setup → Payment Gateways → All Payment Gateways → Wallet Payment → Activate**

## تنظیم کرون ساعتی

برای محاسبه هر ساعت، این خط را به crontab سرور اضافه کنید:

```bash
0 * * * * php /path/to/whmcs/modules/addons/wallet/cron/hourly_billing.php >> /var/log/wallet_billing.log 2>&1
```

> توجه: ماژول همچنین از طریق هوک `AfterCronJob` هم اجرا می‌شود. اگر کرون WHMCS هر ساعت اجرا می‌شود، نیازی به کرون جداگانه ندارید.

## جداول دیتابیس

پس از فعال‌سازی این جداول ساخته می‌شوند:

| جدول | توضیح |
|------|-------|
| `mod_wallet` | کیف پول هر کاربر |
| `mod_wallet_transactions` | تاریخچه کامل تراکنش‌ها |
| `mod_wallet_hourly_services` | پیکربندی سرویس‌های ساعتی |
| `mod_wallet_hourly_log` | لاگ محاسبه‌های ساعتی |
| `mod_wallet_topup_orders` | سفارش‌های شارژ کیف پول |

## امکانات

- شارژ کیف پول از طریق هر درگاه پرداخت فعال در WHMCS
- پرداخت کامل یا ترکیبی (کیف پول + درگاه)
- انتخاب روش پرداخت توسط کاربر
- سرویس‌های ساعتی با کسر خودکار هر ساعت
- حداقل موجودی قابل تنظیم برای فعال‌سازی سرویس ساعتی
- تعلیق خودکار سرویس هنگام کمبود موجودی
- هشدار ایمیل موجودی کم
- پشتیبانی کامل فارسی و انگلیسی
- سیستم لاگ کامل (دیتابیس + فایل)
- مدیریت کامل از پنل ادمین

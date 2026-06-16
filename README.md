# WHMCS Wallet Module / ماژول کیف پول WHMCS

<div align="center">

![WHMCS](https://img.shields.io/badge/WHMCS-7.x%20%7C%208.x-blue?style=flat-square)
![PHP](https://img.shields.io/badge/PHP-7.4%2B-purple?style=flat-square)
![License](https://img.shields.io/badge/License-MIT-green?style=flat-square)
![Languages](https://img.shields.io/badge/Language-FA%20%7C%20EN-orange?style=flat-square)

**A full-featured digital wallet addon for WHMCS with hourly service billing and partial payment support.**

**ماژول کیف پول دیجیتال کامل برای WHMCS با پشتیبانی از سرویس‌های ساعتی و پرداخت ترکیبی**

</div>

---

## Features / امکانات

| Feature | توضیح |
|---------|-------|
| 💰 **Wallet Top-up** | شارژ کیف پول از طریق هر درگاه پرداخت فعال در WHMCS |
| 🔀 **Partial Payment** | پرداخت ترکیبی: کسر موجودی کیف پول + ارسال مابقی به درگاه |
| 🎛️ **Payment Method Choice** | انتخاب روش پرداخت توسط کاربر (کیف پول یا درگاه مستقیم) |
| ⏱️ **Hourly Services** | قیمت‌گذاری ساعتی و کسر خودکار هر ساعت از کیف پول |
| 📊 **Min Balance Rule** | شرط حداقل موجودی (درصد از قیمت ماهیانه) برای سرویس‌های ساعتی |
| 🔒 **Auto-Suspend** | تعلیق خودکار سرویس در صورت کمبود موجودی |
| 🔔 **Low Balance Alert** | ارسال ایمیل هشدار موجودی کم |
| 📋 **Full Logging** | سیستم لاگ کامل: دیتابیس + فایل |
| 🛡️ **Admin Panel** | داشبورد، مدیریت موجودی، لاگ تراکنش‌ها، مدیریت سرویس‌های ساعتی |
| 🌐 **Bilingual** | پشتیبانی کامل فارسی و انگلیسی |

---

## Screenshots / تصاویر

> پس از نصب، پنل ادمین و کلاینت به صورت زیر خواهد بود:

**Admin Panel:**
- داشبورد با آمار کلی (تعداد کیف‌پول‌ها، مجموع موجودی، تراکنش‌های اخیر)
- مدیریت موجودی کاربران (افزودن / کاهش دستی)
- لاگ تراکنش‌ها با فیلتر بازه زمانی و منبع
- مدیریت سرویس‌های ساعتی (قیمت ساعتی، حداقل موجودی)
- اجرای دستی چرخه محاسبه ساعتی

**Client Area:**
- مشاهده موجودی کیف پول در هدر سایت
- صفحه شارژ با دکمه‌های سریع
- تاریخچه کامل تراکنش‌ها با صفحه‌بندی
- دکمه "پرداخت با کیف پول" در صفحه فاکتور

---

## Requirements / پیش‌نیازها

- WHMCS 7.x یا 8.x
- PHP 7.4 یا بالاتر
- MySQL 5.7+ / MariaDB 10.2+

---

## Installation / نصب

### ۱. کپی فایل‌ها

```bash
cp -r modules/addons/wallet/   /path/to/whmcs/modules/addons/
cp modules/gateways/walletpay.php         /path/to/whmcs/modules/gateways/
cp modules/gateways/walletpay_process.php /path/to/whmcs/modules/gateways/
```

### ۲. فعال‌سازی ماژول

در پنل ادمین WHMCS:

```
Setup → Addon Modules → Wallet / کیف پول → Activate → Configure
```

### ۳. تنظیمات پیکربندی

| Setting | Default | توضیح |
|---------|---------|-------|
| `min_balance_percent` | `20` | حداقل درصد موجودی کیف پول نسبت به قیمت ماهیانه برای فعال‌سازی سرویس ساعتی |
| `allow_partial_payment` | `yes` | پرداخت ترکیبی (کیف پول + درگاه) |
| `allow_payment_choice` | `yes` | کاربر روش پرداخت را انتخاب کند |
| `hourly_cron_enabled` | `yes` | فعال‌سازی محاسبه ساعتی |
| `low_balance_threshold` | `5` | آستانه هشدار موجودی کم |

### ۴. فعال‌سازی درگاه پرداخت

```
Setup → Payment Gateways → All Payment Gateways → Wallet Payment → Activate
```

### ۵. کرون ساعتی (توصیه شده)

```bash
# اضافه به crontab سرور
0 * * * * php /path/to/whmcs/modules/addons/wallet/cron/hourly_billing.php >> /var/log/whmcs_wallet.log 2>&1
```

> اگر کرون WHMCS (`cron.php`) هر ساعت اجرا می‌شود، کرون جداگانه نیاز نیست — هوک `AfterCronJob` به صورت خودکار اجرا می‌شود.

---

## Database Tables / جداول دیتابیس

پس از فعال‌سازی این جداول به صورت خودکار ساخته می‌شوند:

```sql
mod_wallet                -- کیف پول هر کاربر
mod_wallet_transactions   -- تاریخچه کامل تراکنش‌ها (با optimistic locking)
mod_wallet_hourly_services -- پیکربندی سرویس‌های ساعتی
mod_wallet_hourly_log     -- لاگ محاسبه‌های ساعتی (وضعیت: success / insufficient_funds / error)
mod_wallet_topup_orders   -- سفارش‌های شارژ کیف پول
```

---

## Hourly Services / سرویس‌های ساعتی

برای تنظیم یک سرویس به عنوان ساعتی:

1. بروید به: **Addons → Wallet → Hourly Services → Add Hourly Service**
2. شناسه سرویس (`tblhosting.id`) را وارد کنید
3. قیمت ساعتی را تنظیم کنید
4. حداقل درصد موجودی (اختیاری — اگر خالی باشد از تنظیم سیستمی استفاده می‌شود)

**منطق کار:**
```
هر ساعت:
  برای هر سرویس ساعتی فعال:
    اگر موجودی کیف پول >= (قیمت_ماهیانه × درصد_حداقل):
      کسر hourly_price از کیف پول ✓
    در غیر این صورت:
      تعلیق سرویس + ارسال ایمیل به کاربر ✗
```

---

## Payment Flow / جریان پرداخت

### پرداخت کامل از کیف پول
```
کاربر → فاکتور → "پرداخت با کیف پول" → کسر کامل → فاکتور Paid
```

### پرداخت ترکیبی
```
کاربر → فاکتور → "پرداخت ترکیبی" → کسر موجودی کیف پول → مابقی به درگاه پرداخت
```

### شارژ کیف پول
```
کاربر → "شارژ کیف پول" → وارد کردن مبلغ → فاکتور ایجاد → پرداخت از درگاه → واریز خودکار به کیف پول
```

---

## File Structure / ساختار فایل‌ها

```
modules/
├── addons/wallet/
│   ├── wallet.php                    ← ماژول اصلی (WHMCS addon entry point)
│   ├── hooks.php                     ← هوک‌های WHMCS
│   ├── lang/
│   │   ├── persian.php               ← زبان فارسی
│   │   └── english.php               ← زبان انگلیسی
│   ├── lib/
│   │   ├── WalletManager.php         ← منطق اصلی کیف پول
│   │   ├── HourlyBilling.php         ← موتور محاسبه ساعتی
│   │   └── TransactionLogger.php     ← سیستم لاگ ساختاریافته
│   ├── templates/client/
│   │   ├── overview.tpl              ← صفحه اصلی کیف پول (Smarty)
│   │   ├── topup.tpl                 ← صفحه شارژ
│   │   └── transactions.tpl          ← تاریخچه تراکنش‌ها
│   └── cron/
│       └── hourly_billing.php        ← اسکریپت کرون ساعتی (با lock file)
└── gateways/
    ├── walletpay.php                 ← درگاه پرداخت کیف پول
    └── walletpay_process.php         ← پردازشگر پرداخت (CSRF protected)
```

---

## Security / امنیت

- **Optimistic locking** برای جلوگیری از race condition در تراکنش‌ها
- **CSRF token** برای همه فرم‌های پرداخت
- **Lock file** در کرون برای جلوگیری از اجرای همزمان
- **Session validation** در پردازشگر پرداخت
- داده‌های غیراعتماد با `htmlspecialchars` فیلتر می‌شوند

---

## Changelog / تغییرات

### v1.0.0
- انتشار اولیه
- کیف پول با شارژ و پرداخت
- سرویس‌های ساعتی با کسر خودکار
- پشتیبانی کامل فارسی و انگلیسی
- پنل ادمین کامل
- درگاه پرداخت اختصاصی

---

## License / مجوز

MIT License — آزاد برای استفاده شخصی و تجاری

# Beacon

**پلتفرم مستقل دریافت، مدیریت و تحلیل لاگ زیرساخت**

Beacon با هدف دریافت مستقیم لاگ از تجهیزات و سامانه‌ها، پردازش و نرمال‌سازی رویدادها، ذخیره‌سازی داخلی و ارائه جست‌وجو و داشبورد توسعه داده می‌شود. عملکرد اصلی محصول به نصب یا پیکربندی Splunk یا ELK وابسته نخواهد بود.

## وضعیت فعلی

- Backend پایه با Laravel 13 و PHP 8.3 ایجاد شده است.
- MySQL 8.4 برای داده‌های مدیریتی و Redis 7 برای Queue/Cache در Docker Compose تعریف شده‌اند.
- API سلامت در مسیر `GET /api/health` قرار دارد.
- تست Feature اولیه برای API سلامت به CI اضافه شده است.
- Frontend، احراز هویت، RBAC، مدیریت تجهیزات و دریافت لاگ هنوز پیاده‌سازی نشده‌اند.

## اهداف اصلی

- تعریف و مدیریت تجهیزات و منابع داده از طریق پنل مرکزی.
- دریافت مستقیم لاگ با روش مناسب هر منبع: Syslog، Agent، API، Webhook یا فایل.
- توسعه Agent اختصاصی برای Windows و در صورت نیاز سایر سیستم‌عامل‌ها.
- پردازش، Parse و نرمال‌سازی رویدادها در Pipeline مستقل.
- ذخیره‌سازی و جست‌وجوی داخلی لاگ‌ها؛ بدون وابستگی الزامی به Splunk یا ELK.
- معماری ماژولار و Container-first بر پایه Docker.
- لایسنس تجاری ماژولار با قابلیت کنترل سقف تعداد کاربران.
- امکان اتصال اختیاری به سامانه‌های ثالث از طریق Integration.

## فناوری‌ها

| بخش | فناوری / وضعیت |
|---|---|
| Backend | PHP 8.3 / Laravel 13 |
| Frontend | Vue 3 / TypeScript — مرحله بعد |
| UI | PrimeVue و Tailwind CSS — مرحله بعد |
| پایگاه داده مدیریتی | MySQL 8.4 |
| Queue / Cache | Redis 7 با Predis |
| Web Server | Nginx + PHP-FPM |
| Container | Docker و Docker Compose |
| Log Storage & Search | هنوز انتخاب نشده؛ نیازمند Benchmark |
| Windows Agent | سرویس اختصاصی Beacon — نیازمند توسعه |

انتخاب موتور ذخیره‌سازی و جست‌وجوی لاگ باید با توجه به نرخ ورود رویداد، حجم روزانه، Retention، الگوی Query، مصرف منابع و مجوز استفاده تجاری انجام شود. MySQL برای داده‌های مدیریتی است و قرار نیست مخزن اصلی لاگ‌های حجیم باشد.

## ساختار Backend

```text
app/
  Http/Controllers/Api/
  Providers/
bootstrap/
config/
database/
docker/nginx/
public/
routes/
  api.php
  console.php
storage/
tests/
  Feature/
Dockerfile
compose.yaml
composer.json
```

## راه‌اندازی محلی

### پیش‌نیازها

- Docker Engine
- Docker Compose v2

### شروع

```bash
cp .env.example .env
```

مقادیر نمونه رمز عبور را در فایل `.env` با رمزهای امن جایگزین کنید. سپس:

```bash
docker compose up -d --build
docker compose ps
docker compose exec app php artisan key:generate
```

پس از بالا آمدن سرویس‌ها، API را بررسی کنید:

```bash
curl http://localhost:8080/api/health
```

پاسخ مورد انتظار:

```json
{
  "status": "ok",
  "service": "beacon-api",
  "version": "0.1.0"
}
```

اجرای تست‌ها در کانتینر:

```bash
docker compose exec app vendor/bin/phpunit
```

### توقف

```bash
docker compose down
```

برای حذف Volumeها و تمام داده‌های محلی (با احتیاط):

```bash
docker compose down -v
```

> فایل `.env` و Secretهای واقعی را در Git Commit نکنید. فقط `.env.example` باید در مخزن قرار بگیرد.

## اصول معماری

1. **استقلال در جمع‌آوری:** Beacon خودش مسئول دریافت داده از منابع پشتیبانی‌شده است.
2. **Receiver و Connector مجزا:** Receiverها پروتکل‌های دریافت را پیاده‌سازی می‌کنند؛ Connectorها یکپارچه‌سازی با API یا محصولات خارجی را بر عهده دارند.
3. **Pipeline غیرهم‌زمان:** دریافت از پردازش جدا می‌شود تا امکان Buffering، Backpressure و مقیاس‌دهی Workerها وجود داشته باشد.
4. **تفکیک داده‌ها:** داده‌های مدیریتی از داده‌های حجیم لاگ جدا نگهداری می‌شوند.
5. **امنیت از ابتدا:** ارتباط Agentها، Credentialها، RBAC و کنترل لایسنس باید در Backend اعمال شوند.
6. **آمادگی برای رشد:** Docker Compose برای شروع؛ طراحی سرویس‌ها به شکلی که در آینده قابل انتقال به ارکستریشن باشند.

## نقشه راه سطح بالا

1. تکمیل Backend Foundation، پیکربندی و تست اتصال MySQL/Redis.
2. احراز هویت، RBAC و مدیریت کاربران.
3. مدل داده و API مدیریت تجهیزات و منابع.
4. پیاده‌سازی Syslog Receiver و Pipeline پردازش.
5. توسعه Windows Agent و مسیرهای منتخب Linux.
6. انتخاب Log Storage/Search با Benchmark و افزودن Log Explorer.
7. پیاده‌سازی Licensing ماژولار و مبتنی بر تعداد کاربران.
8. توسعه Frontend، سخت‌سازی امنیت، تست بار و آماده‌سازی Pilot.

## مستندات

- [معماری اولیه و تصمیمات باز](docs/architecture.md)

## وضعیت Production

این مخزن هنوز محصول آماده Production نیست. دریافت لاگ، Agent، احراز هویت، جست‌وجو، HA، Backup/Restore و مقیاس‌پذیری عملیاتی باید پیاده‌سازی و آزموده شوند.

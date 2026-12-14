# Beacon

**پلتفرم مستقل دریافت، مدیریت و تحلیل لاگ زیرساخت**

Beacon با هدف دریافت مستقیم لاگ از تجهیزات و سامانه‌ها، پردازش و نرمال‌سازی رویدادها، ذخیره‌سازی داخلی و ارائه جست‌وجو و داشبورد توسعه داده می‌شود. عملکرد اصلی محصول به نصب یا پیکربندی Splunk یا ELK وابسته نخواهد بود.

## وضعیت فعلی

- Backend پایه با Laravel 13 و PHP 8.3 ایجاد شده است.
- MySQL برای داده‌های مدیریتی و Redis برای Queue/Cache به‌صورت سرویس‌های بومی روی Ubuntu نصب می‌شوند؛ نصب کامل با یک اسکریپت (`deploy/install.sh`) و بدون Docker انجام می‌شود.
- API سلامت در مسیرهای `GET /api/health` و `GET /api/health/dependencies` قرار دارد.
- احراز هویت API با Bearer Token، ذخیره هش‌شده توکن‌ها، خروج و کنترل دسترسی مبتنی بر نقش (RBAC) پیاده‌سازی شده است.
- مدیریت تجهیزات و منابع داده، توکن مستقل Agent و Heartbeat با وضعیت آنلاین/آفلاین اضافه شده است.
- CI شامل تست PHP، بررسی Composer، تست امنیت وابستگی‌ها، Pint، ShellCheck اسکریپت‌های نصب و تست یکپارچگی با MySQL و Redis است.
- اسکلت Frontend و تم Beacon (Vue 3، PrimeVue، Tailwind؛ روشن/تاریک و RTL/LTR) در پوشه `frontend/` اضافه شده است؛ صفحات فعلاً با داده نمونه کار می‌کنند ([راهنمای Frontend](frontend/README.md)).
- Syslog Receiver (UDP/TCP، پورت ۵۱۴)، صف Redis، Worker پردازش و ذخیره رویداد در MySQL و API جست‌وجوی رویدادها (`GET /api/events`) پیاده‌سازی شده‌اند؛ مخزن نهایی لاگ پس از Benchmark انتخاب می‌شود.
- Windows Event Log، Agent، Log Explorer در رابط وب و موتور نهایی ذخیره‌سازی/جست‌وجو هنوز پیاده‌سازی نشده‌اند.

## اهداف اصلی

- تعریف و مدیریت تجهیزات و منابع داده از طریق پنل مرکزی.
- دریافت مستقیم لاگ با روش مناسب هر منبع: Syslog، Agent، API، Webhook یا فایل.
- توسعه Agent اختصاصی برای Windows و در صورت نیاز سایر سیستم‌عامل‌ها.
- پردازش، Parse و نرمال‌سازی رویدادها در Pipeline مستقل.
- ذخیره‌سازی و جست‌وجوی داخلی لاگ‌ها؛ بدون وابستگی الزامی به Splunk یا ELK.
- معماری ماژولار با نصب بومی روی Ubuntu و بدون وابستگی به Docker.
- لایسنس تجاری ماژولار با قابلیت کنترل سقف تعداد کاربران.
- امکان اتصال اختیاری به سامانه‌های ثالث از طریق Integration.

## فناوری‌ها

| بخش | فناوری / وضعیت |
|---|---|
| Backend | PHP 8.3 / Laravel 13 |
| Frontend | Vue 3 / TypeScript — اسکلت و تم آماده |
| UI | PrimeVue و Tailwind CSS — تم آماده |
| پایگاه داده مدیریتی | MySQL 8 |
| Queue / Cache | Redis 7 با Predis |
| Web Server | Nginx + PHP-FPM |
| نصب و اجرا | بومی روی Ubuntu 24.04 با systemd (بدون Docker) |
| Log Storage & Search | هنوز انتخاب نشده؛ نیازمند Benchmark |
| Windows Agent | سرویس اختصاصی Beacon — نیازمند توسعه |

انتخاب موتور ذخیره‌سازی و جست‌وجوی لاگ باید با توجه به نرخ ورود رویداد، حجم روزانه، Retention، الگوی Query، مصرف منابع و مجوز استفاده تجاری انجام شود. MySQL برای داده‌های مدیریتی است و قرار نیست مخزن اصلی لاگ‌های حجیم باشد.

## نصب روی سرور (Ubuntu 24.04، بدون Docker)

اسکریپت نصب، Nginx، PHP-FPM 8.3، MySQL، Redis و Composer را از مخزن Ubuntu نصب می‌کند، `.env` را با رمزهای تصادفی می‌سازد، دیتابیس را Migrate می‌کند، رابط وب را Build می‌کند و Nginx را تنظیم می‌کند. اجرای دوباره آن امن است.

```bash
sudo git clone https://github.com/hadiomidvari2497/beacon.git /opt/beacon
cd /opt/beacon
sudo ./deploy/install.sh
```

اگر دسترسی سرور به منابع خارجی (Packagist، npm، nodejs.org) محدود است، از Mirrorهای قابل دسترس در ایران استفاده کنید:

```bash
sudo BEACON_MIRRORS=ir ./deploy/install.sh
```

در پایان، رابط وب روی `http://SERVER_IP/` و API روی `http://SERVER_IP/api` در دسترس است. توضیح کامل متغیرها، به‌روزرسانی، پشتیبان‌گیری و عیب‌یابی در [راهنمای نصب](docs/installation.md) آمده است.

ساخت کاربر مدیر (اگر هنگام نصب نساخته‌اید):

```bash
cd /opt/beacon
sudo -u www-data php artisan beacon:user-create "Beacon Admin" admin@example.com --role=admin
```

فرمان ساخت کاربر، رمز عبور را به‌صورت تعاملی دریافت می‌کند و حداقل ۱۲ کاراکتر می‌خواهد. نقش‌های اولیه `admin`، `operator` و `viewer` توسط Seeder ساخته می‌شوند.

ورود و دریافت توکن:

```bash
curl -X POST http://localhost/api/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"YOUR_PASSWORD","token_name":"cli"}'
```

توکن برگشتی را فقط در Secret Store امن نگه دارید؛ مقدار خام آن فقط هنگام صدور نمایش داده می‌شود. برای درخواست‌های محافظت‌شده از هدر `Authorization: Bearer <token>` استفاده کنید.

## راه‌اندازی برای توسعه

پیش‌نیازها: PHP 8.3 با افزونه‌های `pdo_mysql`، `mbstring`، `intl`، `bcmath`، `zip`، Composer، MySQL و Redis.

```bash
cp .env.example .env          # رمزها را تنظیم کنید
composer install
php artisan key:generate
php artisan migrate --seed
php artisan serve --host=127.0.0.1 --port=8080
```

## مدیریت تجهیزات و منابع

مدیریت Device و Source با نقش `admin` یا `operator` و Bearer Token انجام می‌شود:

- `GET|POST /api/devices`
- `GET|PATCH|DELETE /api/devices/{device}`
- `POST /api/devices/{device}/token/rotate`
- `GET|POST /api/devices/{device}/sources`
- `PATCH|DELETE /api/devices/{device}/sources/{source}`

هنگام ثبت تجهیز، یک `agent_token` مستقل فقط یک‌بار برگردانده می‌شود. فقط SHA-256 هش آن ذخیره می‌شود. برای چرخش توکن از endpoint مربوط استفاده کنید؛ توکن قبلی بلافاصله نامعتبر می‌شود.

Agent با هدر `X-Beacon-Agent-Token` به مسیر `POST /api/devices/{device}/heartbeat` درخواست می‌فرستد. Heartbeat زمان آخرین مشاهده و نسخه Agent را به‌روزرسانی می‌کند. وضعیت تجهیز بر اساس آخرین Heartbeat محاسبه می‌شود: `pending`، `online`، `offline` یا `disabled`. جزئیات و نمونه درخواست در [مستند مدیریت تجهیزات](docs/device-management.md) آمده است.

انواع اولیه Source عبارت‌اند از `syslog`، `windows_event`، `linux_journald`، `file`، `api` و `webhook`. Receiver واقعی فعلاً فقط برای Syslog وجود دارد (جزئیات در [دریافت لاگ با Syslog](docs/log-ingestion.md)). اطلاعات محرمانه را در فیلد config ذخیره نکنید.

## بررسی سلامت

```bash
curl http://localhost/api/health
curl http://localhost/api/health/dependencies
```

پاسخ endpoint دوم باید وضعیت MySQL و Redis را `true` گزارش کند. در حالت توسعه (`php artisan serve`) آدرس‌ها روی `http://localhost:8080` هستند.

## تست‌ها

```bash
vendor/bin/phpunit
```

## Frontend

نسخه Production رابط وب توسط `deploy/install.sh` Build می‌شود و Nginx آن را از `frontend/dist` سرو می‌کند. برای توسعه (Node.js 22.12 یا بالاتر)، ابتدا Backend را اجرا کنید (`php artisan serve --port=8080`) و سپس:

```bash
cd frontend
npm install
npm run dev
```

رابط کاربری روی `http://localhost:5173` در دسترس است و درخواست‌های `/api` به Backend پروکسی می‌شوند. جزئیات تم، زبان و جهت صفحه در [راهنمای Frontend](frontend/README.md) آمده است.

## مدیریت سرویس‌ها

```bash
sudo systemctl status nginx php8.3-fpm mysql redis-server beacon-syslog-receiver beacon-syslog-worker
sudo systemctl restart php8.3-fpm nginx
sudo ./deploy/update.sh      # به‌روزرسانی از Git
sudo ./deploy/backup.sh      # پشتیبان دیتابیس
```

> فایل `.env` و Secretهای واقعی را در Git Commit نکنید. فقط `.env.example` باید در مخزن قرار بگیرد.

## اصول معماری

1. **استقلال در جمع‌آوری:** Beacon خودش مسئول دریافت داده از منابع پشتیبانی‌شده است.
2. **Receiver و Connector مجزا:** Receiverها پروتکل‌های دریافت را پیاده‌سازی می‌کنند؛ Connectorها یکپارچه‌سازی با API یا محصولات خارجی را بر عهده دارند.
3. **Pipeline غیرهم‌زمان:** دریافت از پردازش جدا می‌شود تا امکان Buffering، Backpressure و مقیاس‌دهی Workerها وجود داشته باشد.
4. **تفکیک داده‌ها:** داده‌های مدیریتی از داده‌های حجیم لاگ جدا نگهداری می‌شوند.
5. **امنیت از ابتدا:** ارتباط Agentها، Credentialها، RBAC و کنترل لایسنس باید در Backend اعمال شوند.
6. **آمادگی برای رشد:** نصب بومی با اسکریپت برای شروع؛ طراحی سرویس‌ها به شکلی که در آینده بتوان آن‌ها را روی چند سرور جدا کرد.

## نقشه راه سطح بالا

1. تکمیل Backend Foundation و تست اتصال MySQL/Redis.
2. احراز هویت، RBAC و مدیریت کاربران.
3. مدیریت تجهیزات، منابع داده، Agent identity و Heartbeat.
4. پیاده‌سازی Syslog Receiver و Pipeline پردازش (انجام شد؛ ادامه: Parserهای اختصاصی هر برند).
5. توسعه Windows Agent و مسیرهای منتخب Linux.
6. انتخاب Log Storage/Search با Benchmark و افزودن Log Explorer.
7. پیاده‌سازی Licensing ماژولار و مبتنی بر تعداد کاربران.
8. توسعه Frontend، سخت‌سازی امنیت، تست بار و آماده‌سازی Pilot.

## مستندات

- [معماری اولیه و تصمیمات باز](docs/architecture.md)
- [راهنمای نصب بدون Docker](docs/installation.md)
- [مدیریت تجهیزات و منابع](docs/device-management.md)
- [دریافت لاگ با Syslog](docs/log-ingestion.md)
- [هشدار (تلگرام، بله، ایمیل، Webhook)](docs/alerting.md)
- [راهنمای Frontend و تم](frontend/README.md)

## وضعیت Production

این مخزن هنوز محصول آماده Production نیست. Agent، موتور نهایی ذخیره‌سازی و جست‌وجو، TLS، HA، Backup/Restore و مقیاس‌پذیری عملیاتی باید پیاده‌سازی و آزموده شوند.

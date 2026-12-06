# Beacon

**پلتفرم مستقل دریافت، مدیریت و تحلیل لاگ زیرساخت**

Beacon با هدف دریافت مستقیم لاگ از تجهیزات و سامانه‌ها، پردازش و نرمال‌سازی رویدادها، ذخیره‌سازی داخلی و ارائه جست‌وجو و داشبورد توسعه داده می‌شود. عملکرد اصلی محصول به نصب یا پیکربندی Splunk یا ELK وابسته نخواهد بود.

## وضعیت فعلی

- Backend پایه با Laravel 13 و PHP 8.3 ایجاد شده است.
- MySQL 8.4 برای داده‌های مدیریتی و Redis 7 برای Queue/Cache در Docker Compose تعریف شده‌اند.
- API سلامت در مسیرهای `GET /api/health` و `GET /api/health/dependencies` قرار دارد.
- احراز هویت API با Bearer Token، ذخیره هش‌شده توکن‌ها، خروج و کنترل دسترسی مبتنی بر نقش (RBAC) پیاده‌سازی شده است.
- مدیریت تجهیزات و منابع داده، توکن مستقل Agent و Heartbeat با وضعیت آنلاین/آفلاین اضافه شده است.
- CI شامل تست PHP، بررسی Composer، تست امنیت وابستگی‌ها، Pint و اجرای کامل Stack در Docker است.
- اسکلت Frontend و تم Beacon (Vue 3، PrimeVue، Tailwind؛ روشن/تاریک و RTL/LTR) در پوشه `frontend/` اضافه شده است؛ صفحات فعلاً با داده نمونه کار می‌کنند ([راهنمای Frontend](frontend/README.md)).
- Receiver واقعی Syslog، Windows Event Log، پردازش رویداد و موتور ذخیره‌سازی/جست‌وجو هنوز پیاده‌سازی نشده‌اند.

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
| Frontend | Vue 3 / TypeScript — اسکلت و تم آماده |
| UI | PrimeVue و Tailwind CSS — تم آماده |
| پایگاه داده مدیریتی | MySQL 8.4 |
| Queue / Cache | Redis 7 با Predis |
| Web Server | Nginx + PHP-FPM |
| Container | Docker و Docker Compose |
| Log Storage & Search | هنوز انتخاب نشده؛ نیازمند Benchmark |
| Windows Agent | سرویس اختصاصی Beacon — نیازمند توسعه |

انتخاب موتور ذخیره‌سازی و جست‌وجوی لاگ باید با توجه به نرخ ورود رویداد، حجم روزانه، Retention، الگوی Query، مصرف منابع و مجوز استفاده تجاری انجام شود. MySQL برای داده‌های مدیریتی است و قرار نیست مخزن اصلی لاگ‌های حجیم باشد.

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
docker compose up -d --build --wait
docker compose exec app php artisan key:generate
docker compose up -d --force-recreate app
docker compose exec app php artisan migrate --seed
docker compose exec app php artisan beacon:user-create "Beacon Admin" admin@example.com --role=admin
```

فرمان ساخت کاربر، رمز عبور را به‌صورت تعاملی دریافت می‌کند و حداقل ۱۲ کاراکتر می‌خواهد. نقش‌های اولیه `admin`، `operator` و `viewer` توسط Seeder ساخته می‌شوند.

ورود و دریافت توکن:

```bash
curl -X POST http://localhost:8080/api/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"YOUR_PASSWORD","token_name":"cli"}'
```

توکن برگشتی را فقط در Secret Store امن نگه دارید؛ مقدار خام آن فقط هنگام صدور نمایش داده می‌شود. برای درخواست‌های محافظت‌شده از هدر `Authorization: Bearer <token>` استفاده کنید.

## مدیریت تجهیزات و منابع

مدیریت Device و Source با نقش `admin` یا `operator` و Bearer Token انجام می‌شود:

- `GET|POST /api/devices`
- `GET|PATCH|DELETE /api/devices/{device}`
- `POST /api/devices/{device}/token/rotate`
- `GET|POST /api/devices/{device}/sources`
- `PATCH|DELETE /api/devices/{device}/sources/{source}`

هنگام ثبت تجهیز، یک `agent_token` مستقل فقط یک‌بار برگردانده می‌شود. فقط SHA-256 هش آن ذخیره می‌شود. برای چرخش توکن از endpoint مربوط استفاده کنید؛ توکن قبلی بلافاصله نامعتبر می‌شود.

Agent با هدر `X-Beacon-Agent-Token` به مسیر `POST /api/devices/{device}/heartbeat` درخواست می‌فرستد. Heartbeat زمان آخرین مشاهده و نسخه Agent را به‌روزرسانی می‌کند. وضعیت تجهیز بر اساس آخرین Heartbeat محاسبه می‌شود: `pending`، `online`، `offline` یا `disabled`. جزئیات و نمونه درخواست در [مستند مدیریت تجهیزات](docs/device-management.md) آمده است.

انواع اولیه Source عبارت‌اند از `syslog`، `windows_event`، `linux_journald`، `file`، `api` و `webhook`. این API فعلاً مدیریت Metadata و پیکربندی را انجام می‌دهد؛ Receiverهای واقعی در مراحل بعدی اضافه می‌شوند. اطلاعات محرمانه را در فیلد config ذخیره نکنید.

## بررسی سلامت

```bash
curl http://localhost:8080/api/health
curl http://localhost:8080/api/health/dependencies
```

پاسخ endpoint دوم باید وضعیت MySQL و Redis را `true` گزارش کند.

## تست‌ها

```bash
docker compose exec app vendor/bin/phpunit
```

## Frontend

پیش‌نیاز: Node.js 22 و بالاتر. برای اجرای رابط کاربری در حالت توسعه، ابتدا Backend را با Docker Compose بالا بیاورید (پورت `8080`)، سپس:

```bash
cd frontend
npm install
npm run dev
```

رابط کاربری روی `http://localhost:5173` در دسترس است و درخواست‌های `/api` به Backend پروکسی می‌شوند. برای بررسی نوع‌ها و ساخت نسخه نهایی از `npm run build` استفاده کنید. جزئیات تم، زبان و جهت صفحه در [راهنمای Frontend](frontend/README.md) آمده است.

## توقف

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

1. تکمیل Backend Foundation و تست اتصال MySQL/Redis.
2. احراز هویت، RBAC و مدیریت کاربران.
3. مدیریت تجهیزات، منابع داده، Agent identity و Heartbeat.
4. پیاده‌سازی Syslog Receiver و Pipeline پردازش.
5. توسعه Windows Agent و مسیرهای منتخب Linux.
6. انتخاب Log Storage/Search با Benchmark و افزودن Log Explorer.
7. پیاده‌سازی Licensing ماژولار و مبتنی بر تعداد کاربران.
8. توسعه Frontend، سخت‌سازی امنیت، تست بار و آماده‌سازی Pilot.

## مستندات

- [معماری اولیه و تصمیمات باز](docs/architecture.md)
- [مدیریت تجهیزات و منابع](docs/device-management.md)
- [راهنمای Frontend و تم](frontend/README.md)

## وضعیت Production

این مخزن هنوز محصول آماده Production نیست. دریافت واقعی لاگ، Agent، جست‌وجو، HA، Backup/Restore و مقیاس‌پذیری عملیاتی باید پیاده‌سازی و آزموده شوند.

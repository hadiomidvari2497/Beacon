# راهنمای نصب Beacon (بدون Docker)

این راهنما نصب روی **Ubuntu 24.04** را توضیح می‌دهد. حداقل منابع پیشنهادی برای شروع: ۲ هسته CPU، ۲ گیگابایت RAM و ۲۰ گیگابایت دیسک.

## نصب سریع

```bash
sudo git clone https://github.com/hadiomidvari2497/beacon.git /opt/beacon
cd /opt/beacon
sudo ./deploy/install.sh
```

پروژه را داخل `/root` قرار ندهید؛ Nginx به آن مسیر دسترسی ندارد (مسیر پیشنهادی: `/opt/beacon`).

اگر سرور به Packagist، npm یا nodejs.org دسترسی ندارد (مثلاً در ایران):

```bash
sudo BEACON_MIRRORS=ir ./deploy/install.sh
```

## اسکریپت چه کار می‌کند

1. بسته‌های Ubuntu را نصب می‌کند: `nginx`، `mysql-server`، `redis-server`، `composer`، `php8.3-fpm` و افزونه‌های لازم PHP.
2. فایل `.env` را از `.env.example` می‌سازد و `APP_KEY`، رمز MySQL و رمز Redis را تصادفی تولید می‌کند. اگر `.env` از قبل وجود داشته باشد، رمزهای واقعی آن حفظ می‌شوند. مقادیر `APP_ENV=production` و `APP_DEBUG=false` تنظیم می‌شوند.
3. دیتابیس و کاربر MySQL را می‌سازد (فقط روی `127.0.0.1`) و برای Redis رمز عبور تنظیم می‌کند. همچنین AOF را با `appendfsync everysec` فعال می‌کند، تنظیمات اولیه Redis را یک‌بار در فایل `.beacon-backup` نگه می‌دارد و پس از راه‌اندازی، فعال‌بودن تنظیمات را از خود Redis بررسی می‌کند.
4. وابستگی‌های PHP را با Composer نصب، دیتابیس را Migrate و Seed و Cache برنامه را می‌سازد.
5. در صورت نبود Node.js ≥ 22.12، آن را در `/opt/node` نصب می‌کند و رابط وب را Build می‌کند (`frontend/dist`).
6. سایت Nginx را در `/etc/nginx/sites-enabled/beacon` تنظیم می‌کند (سایت پیش‌فرض Nginx حذف می‌شود). `/` رابط وب و `/api` برنامه Laravel است.
7. سرویس‌های `beacon-syslog-receiver` و `beacon-syslog-worker` (دریافت و ذخیره Syslog) و Scheduler (cron) را نصب و فعال می‌کند.
8. سلامت سرویس‌ها را بررسی می‌کند و در صورت تعاملی بودن ترمینال، ساخت کاربر مدیر را پیشنهاد می‌دهد.

همه سرویس‌ها با `systemctl enable` فعال می‌شوند و بعد از ریبوت خودکار بالا می‌آیند.

## متغیرهای اسکریپت

| متغیر | پیش‌فرض | توضیح |
|---|---|---|
| `BEACON_MIRRORS` | `none` | `ir` برای Mirrorهای Composer (Tencent)، npm (npmmirror) و Node.js (npmmirror) |
| `BEACON_PORT` | `80` | پورت Nginx |
| `BEACON_SERVER_NAME` | `_` | مقدار `server_name` در Nginx |
| `BEACON_APP_URL` | `http://localhost` | مقدار `APP_URL` در `.env` |
| `SKIP_FRONTEND` | `0` | با `1` فقط API نصب می‌شود و رابط وب Build نمی‌شود |
| `ADMIN_EMAIL` | — | ایمیل اولین کاربر مدیر (رمز تعاملی پرسیده می‌شود) |
| `COMPOSER_REPO_URL`، `NPM_REGISTRY`، `NODE_BASE_URL` | وابسته به `BEACON_MIRRORS` | آدرس Mirror دلخواه |

انتخاب‌های `BEACON_MIRRORS`، `BEACON_PORT`، `BEACON_SERVER_NAME` و `SKIP_FRONTEND` در فایل `.env.deploy` ذخیره می‌شوند تا `update.sh` دوباره از آن‌ها استفاده کند. این فایل شامل رمز نیست و در Git قرار نمی‌گیرد.

## بعد از نصب

```bash
# وضعیت سرویس‌ها
systemctl status nginx php8.3-fpm mysql redis-server beacon-syslog-receiver beacon-syslog-worker

# سلامت API
curl http://127.0.0.1/api/health/dependencies

# ساخت کاربر مدیر (اگر هنگام نصب نساخته‌اید)
cd /opt/beacon
sudo -u www-data php artisan beacon:user-create "Beacon Admin" admin@example.com --role=admin
```

اگر فایروال `ufw` فعال است: `sudo ufw allow 80/tcp`. برای دریافت Syslog، پورت ۵۱۴ (UDP/TCP) را فقط برای IP تجهیزات باز کنید (جزئیات: [دریافت لاگ با Syslog](log-ingestion.md)). MySQL و Redis فقط روی `127.0.0.1` گوش می‌دهند و نباید به بیرون باز شوند. فعلاً HTTPS تنظیم نمی‌شود؛ تا پیش از افزودن TLS، دسترسی را به شبکه داخلی یا VPN محدود کنید.

## به‌روزرسانی

```bash
cd /opt/beacon
sudo ./deploy/update.sh
```

این اسکریپت `git pull --ff-only`، نصب وابستگی‌ها، Migration، Build رابط وب و Reload سرویس‌ها را انجام می‌دهد.

## پشتیبان‌گیری

```bash
sudo ./deploy/backup.sh                                           # یک بار
sudo ln -s /opt/beacon/deploy/backup.sh /etc/cron.daily/beacon-backup   # روزانه
```

فایل‌ها در `/var/backups/beacon` ذخیره می‌شوند و نسخه‌های قدیمی‌تر از ۱۴ روز حذف می‌شوند. بازیابی:

```bash
gunzip -c /var/backups/beacon/beacon-YYYY-MM-DD-HHMM.sql.gz | sudo mysql beacon
```

## مهاجرت از نسخه Docker قبلی

1. پیش از دریافت این نسخه از Git، Stack قدیمی را متوقف کنید:
   ```bash
   cd /opt/beacon
   docker compose down
   git checkout -- .          # تغییرات دستی قدیمی (مثل Mirror در Dockerfile) را دور می‌ریزد
   git fetch && git checkout <branch>
   ```
2. اگر داده مهمی در MySQL داخل Docker دارید، قبل از `down` از آن Dump بگیرید:
   `docker compose exec -T mysql mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" beacon > beacon.sql`
   و بعد از نصب با `sudo mysql beacon < beacon.sql` وارد کنید.
3. `./deploy/install.sh` را اجرا کنید. فایل `.env` قبلی نگه داشته می‌شود؛ `DB_HOST` و `REDIS_HOST` خودکار به `127.0.0.1` تغییر می‌کنند.

## عیب‌یابی

| مشکل | راه‌حل |
|---|---|
| `502 Bad Gateway` | `systemctl status php8.3-fpm` و `tail /var/log/nginx/error.log` |
| `500` از API | `tail /opt/beacon/storage/logs/*.log` (مجوز `storage` باید برای `www-data` باشد: `sudo ./deploy/install.sh` دوباره اجرا شود) |
| `composer install` با `404` شکست می‌خورد | Mirror بعضی فایل‌ها را بار اول Cache می‌کند؛ اسکریپت تا ۵ بار تلاش می‌کند. در صورت ادامه، دوباره اجرا کنید |
| دانلود Node.js شکست می‌خورد | `NODE_BASE_URL` را تنظیم کنید، خودتان Node ≥ 22.12 نصب کنید، یا با `SKIP_FRONTEND=1` فقط API را نصب کنید |
| پورت ۵۱۴ در دسترس نیست | `systemctl status beacon-syslog-receiver` و `journalctl -u beacon-syslog-receiver -n 30` |
| خطای اتصال به MySQL | رمز `DB_PASSWORD` در `.env` را با کاربر MySQL بررسی کنید؛ اجرای دوباره `install.sh` آن را همگام می‌کند |

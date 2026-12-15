# دریافت لاگ با Syslog

Beacon لاگ را مستقیم از تجهیزات روی UDP و TCP (پورت پیش‌فرض ۵۱۴) دریافت می‌کند.

```text
تجهیز  --syslog-->  beacon-syslog-receiver  --Redis-->  beacon-syslog-worker  -->  MySQL (log_events)  -->  GET /api/events
```

- **Receiver** (`beacon:syslog-receive`): فقط سوکت‌ها را می‌خواند و پیام خام را در صف Redis می‌گذارد. به دیتابیس وصل نمی‌شود، پس سریع می‌ماند.
- **Worker** (`beacon:syslog-process`): پیام را Parse می‌کند، فرستنده را با IP به Device وصل می‌کند و در MySQL ذخیره می‌کند. پیام‌ها تا ذخیره موفق در صف می‌مانند؛ اگر دیتابیس قطع شود یا Worker بیفتد، پیامی گم نمی‌شود.
- هر دو سرویس systemd هستند و `deploy/install.sh` آن‌ها را نصب و فعال می‌کند.

## پیش از ارسال لاگ: تجهیز را ثبت کنید

به‌طور پیش‌فرض فقط لاگ تجهیزی ذخیره می‌شود که با **همان IP فرستنده** ثبت شده و غیرفعال نیست؛ بقیه حذف می‌شوند (و در لاگ Worker با IP ثبت می‌شوند).

```bash
curl -X POST http://SERVER/api/devices -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"name":"Core Router 01","platform":"Cisco IOS","hostname":"rtr-core-01","ip_address":"10.10.0.1"}'
```

اگر دستگاه پشت NAT است، IP که Beacon می‌بیند را ثبت کنید. برای پذیرفتن همه فرستنده‌ها (فقط شبکه‌ی مطمئن): `BEACON_INGEST_ACCEPT_UNKNOWN=true` را در `.env` بگذارید و سرویس‌ها را Restart کنید.

لاگ‌های دریافتی، `last_seen_at` تجهیز را هم به‌روز می‌کنند؛ پس تجهیز Syslog بدون Agent هم با رسیدن لاگ `online` می‌شود.

## تنظیم فرستنده‌ها

دستورهای زیر نمونه‌ی رایج هستند؛ با نسخه‌ی سیستم‌عامل تجهیز خود تطبیق دهید. به‌جای `BEACON_IP` آدرس سرور Beacon را بگذارید.

**Cisco IOS**

```text
service timestamps log datetime msec
logging host BEACON_IP transport udp port 514
logging trap informational
```

**MikroTik RouterOS**

```text
/system logging action add name=beacon target=remote remote=BEACON_IP remote-port=514 bsd-syslog=yes
/system logging add topics=info action=beacon
/system logging add topics=warning action=beacon
/system logging add topics=error action=beacon
```

**FortiGate (FortiOS 6 و 7)**

ارسال Syslog را از CLI فعال کنید:

```text
config log syslogd setting
    set status enable
    set server "BEACON_IP"
    set port 514
    set mode udp
    set format default
end
config log syslogd filter
    set severity information
end
```

Beacon پیام‌های native key=value مربوط به traffic، ورود مدیر، تغییر پیکربندی، VPN و UTM را در صورت وجود فیلدهای لازم ساختاریافته می‌کند. متن خام بدون تغییر نگهداری می‌شود.

**Linux (rsyslog)** — فایل `/etc/rsyslog.d/90-beacon.conf`:

```text
*.* @BEACON_IP:514
```

(برای TCP به‌جای `@` از `@@` استفاده کنید) و سپس `sudo systemctl restart rsyslog`.

فایروال سرور Beacon را فقط برای IP تجهیزات باز کنید:

```bash
sudo ufw allow from 10.10.0.1 to any port 514 proto udp
sudo ufw allow from 10.10.0.1 to any port 514 proto tcp
```

## بررسی کارکرد

```bash
systemctl status beacon-syslog-receiver beacon-syslog-worker
sudo ss -lunp | grep ':514'

# وضعیت خط لوله (admin/operator)
curl -s http://SERVER/api/ingest/status -H "Authorization: Bearer $TOKEN"

# آخرین رویدادهای مهم (هشدار و شدیدتر)
curl -s "http://SERVER/api/events?severity_max=4&per_page=20" -H "Authorization: Bearer $TOKEN"
```

تست بدون تجهیز واقعی (ابتدا تجهیزی با `ip_address` برابر `127.0.0.1` ثبت کنید):

```bash
logger -n 127.0.0.1 -P 514 -d "beacon test message"
```

## عیب‌یابی دریافت Syslog در داشبورد

کاربران admin و operator در داشبورد بخش «عیب‌یابی دریافت Syslog» را می‌بینند. این بخش وضعیت heartbeat دریافت‌کننده و پردازشگر، شمارنده پیام‌های واردشده به صف از UDP/TCP و علت‌های رد پیام را از `GET /api/ingest/status` نمایش می‌دهد.

| شمارنده | معنی |
|---|---|
| `received_udp` / `received_tcp` | پیام‌هایی که Receiver با موفقیت وارد صف Redis کرده است؛ تعداد بسته‌های شبکه نیست |
| `stored` | پیام‌هایی که Worker در دیتابیس ذخیره کرده است |
| `dropped_unknown_source` | پیام‌هایی که IP فرستنده با IP یک Device تأییدشده و فعال با Source فعال از نوع Syslog تطبیق نداشته است |
| `dropped_queue_error` | پیام‌هایی که Receiver به دلیل خطای Redis نتوانسته وارد صف کند |
| `dropped_backpressure` | پیام‌هایی که به دلیل رسیدن صف به سقف پیکربندی‌شده رد شده‌اند |

شمارنده‌ها در Redis نگهداری می‌شوند و از زمان مقداردهی اولیه/پاک‌شدن کلید آمار محاسبه می‌شوند؛ بنابراین شمارنده دائمی و معادل تعداد رویدادهای موجود در دیتابیس نیستند. اگر Receiver و Worker زنده‌اند اما `received_udp` و `received_tcp` افزایش نمی‌یابند، ابتدا مسیر شبکه و دریافت روی پورت ۵۱۴ را با `tcpdump` بررسی کنید. اگر شمارنده دریافت افزایش می‌یابد ولی `stored` نه، مقدار `dropped_unknown_source`، طول صف و لاگ Worker را بررسی کنید.

## توضیح ساده‌ی رویدادها

در کنار متن اصلی هر رویداد، API فیلد `explanation` را هم برمی‌گرداند. این توضیح در زمان خواندن رویداد تولید می‌شود؛ بنابراین برای لاگ‌های قبلی هم در دسترس است و به migration یا بازنویسی داده‌ها نیاز ندارد. متن `message` و `raw` همیشه بدون تغییر نگه داشته می‌شوند.

توضیح‌دهنده کاملاً آفلاین و مبتنی بر الگوهای شناخته‌شده است. نسخه‌ی فعلی رویدادهای متداولی مثل قطع/وصل رابط شبکه در Cisco، ورود موفق یا ناموفق SSH، مسدود شدن ارتباط توسط فایروال، پر شدن دیسک، خطای I/O، کمبود حافظه و برخی پیام‌های systemd را تفسیر می‌کند. برای پیام ناشناخته، Beacon فقط یک توضیح عمومی متناسب با Severity ارائه می‌دهد و مشخص می‌کند که الگوی دقیق آن را نشناخته است؛ علت قطعی از روی متن حدس زده نمی‌شود.

ساختار `explanation` شامل `summary` (خلاصه‌ی کوتاه)، `meaning` (شرح ساده)، `action` (پیشنهاد بررسی)، `category` و `matched` است. این خروجی جایگزین پیام اصلی نیست و پیشنهاد اقدام نیز باید با توجه به شرایط واقعی شبکه بررسی شود.

## استخراج ساختاریافته از لاگ تجهیزات

Worker علاوه بر ذخیره متن پیام، برای پیام‌های شناخته‌شده این فیلدها را پر می‌کند: `activity` (نوع فعالیت)، `actor` (کاربر، یا نام رابط در رویدادهای لینک)، `peer_ip` (آدرس مقابل) و `port`. پیام‌های ناشناخته مثل قبل ذخیره می‌شوند، فقط بدون این فیلدها. اگر فرستنده نام خودش را در پیام ننویسد (مثل بسیاری از Cisco و MikroTik)، `hostname` از نام تجهیز ثبت‌شده پر می‌شود.

| منبع | پیام‌های شناخته‌شده | `activity` |
|---|---|---|
| Cisco IOS | `%SEC_LOGIN` (ناموفق/موفق)، `%SYS-6-LOGOUT`، `%SYS-5-CONFIG_I`، `%LINK`/`%LINEPROTO`، `%OSPF-ADJCHG`، `%DUAL-NBRCHANGE`، `%BGP-ADJCHANGE`، `%SEC-6-IPACCESSLOGP` (denied) | `logon_failed`، `logon_ok`، `logoff`، `config_change`، `link_up`/`link_down`، `neighbor_change`، `acl_denied` |
| FortiGate | لاگ‌های traffic، ورود مدیر، تغییر پیکربندی، VPN و UTM در قالب native key=value | `fw_drop`/`fw_log`، `logon_failed`/`logon_ok`، `config_change`، `vpn_*`، `security_alert` |
| MikroTik | ورود/خروج/ورود ناموفق (ssh، winbox، api، web)، کاربران PPP/VPN، `ether1 link down`، `... added/changed/removed by`، لاگ فایروال | `logon_ok`، `logoff`، `logon_failed`، `link_*`، `config_change`، `fw_drop`/`fw_log` |
| Asterisk / Issabel | ثبت ناموفق `chan_sip`، `Peer ... is now Reachable/UNREACHABLE`، PJSIP Contact، رویدادهای `SecurityEvent=` | `sip_auth_failed`، `sip_registered`، `sip_reachable`/`sip_unreachable` |
| FreeRADIUS | `Login incorrect`، `Login OK`، `Invalid user` | `radius_reject`، `radius_accept` |
| Linux (sshd) | `Failed password`، `Invalid user`، `Accepted ...`، `pam_unix(sshd:auth)` | `logon_failed`، `logon_ok` |

این فیلدها در Log Explorer قابل فیلتر هستند و `logon_failed` به بخش «ورودهای ناموفق» صفحه‌ی شبکه هم اضافه می‌شود. فرمت پیام‌ها بین نسخه‌های نرم‌افزار فرق می‌کند؛ اگر پیامی از تجهیز شما شناسایی نشد، نمونه‌ی آن را به‌عنوان تست جدید به `tests/Unit/LogParsersTest.php` اضافه کنید.

## API رویدادها

`GET /api/events` برای همه‌ی نقش‌ها (admin، operator، viewer) و جدیدترین رویداد در ابتدا:

| پارامتر | توضیح |
|---|---|
| `device` | UUID تجهیز |
| `severity_max` | ۰ تا ۷؛ مثلاً `4` یعنی «هشدار و شدیدتر» (۰ شدیدترین است) |
| `from`، `to` | بازه‌ی زمان دریافت (ISO 8601) |
| `q` | جست‌وجوی متن در پیام (حداکثر ۲۰۰ کاراکتر) |
| `hostname`، `source_ip` | فیلتر دقیق |
| `activity`، `actor`، `peer_ip` | فیلتر بر اساس فیلدهای ساختاریافته (مثلاً `activity=logon_failed&peer_ip=203.0.113.9`) |
| `per_page`، `cursor` | صفحه‌بندی با Cursor؛ مقدار `meta.next_cursor` را به‌عنوان `cursor` بفرستید |

`GET /api/events/{id}` پیام خام (`raw`) را هم برمی‌گرداند.

## تنظیمات (`.env`)

| متغیر | پیش‌فرض | توضیح |
|---|---|---|
| `BEACON_SYSLOG_UDP_PORT` / `BEACON_SYSLOG_TCP_PORT` | `514` | `0` همان پروتکل را غیرفعال می‌کند |
| `BEACON_SYSLOG_HOST` | `0.0.0.0` | آدرس Listen |
| `BEACON_SYSLOG_TIMEZONE` | `UTC` | منطقه‌ی زمانی برای زمان‌های BSD که خودشان Zone ندارند (مثلاً `Asia/Tehran`) |
| `BEACON_INGEST_ACCEPT_UNKNOWN` | `false` | پذیرش فرستنده‌های ثبت‌نشده |
| `BEACON_INGEST_MAX_QUEUE` | `500000` | با پر شدن صف، پیام‌های جدید رد (و شمارش) می‌شوند |
| `BEACON_LOG_RETENTION_DAYS` | `30` | نگهداری رویداد؛ `0` یعنی حذف نشود. حذف خودکار هر شب انجام می‌شود |

پس از تغییر `.env`: `sudo -u www-data php artisan optimize && sudo systemctl restart beacon-syslog-receiver beacon-syslog-worker`.

## نکات و محدودیت‌ها

- **UDP تحویل قطعی ندارد.** اگر تجهیز از TCP پشتیبانی می‌کند و گم نشدن پیام مهم است، از TCP استفاده کنید. TCP هم قالب «newline» و هم «octet-counting» را می‌فهمد.
- **زمان رویداد:** `received_at` زمان دریافت (UTC) است و مرجع مرتب‌سازی. `occurred_at` زمانی است که تجهیز در پیام نوشته؛ اگر تجهیز ساعت محلی می‌فرستد `BEACON_SYSLOG_TIMEZONE` را درست بگذارید.
- **ذخیره‌سازی موقت:** رویدادها فعلاً در MySQL هستند تا انتخاب نهایی موتور ذخیره‌سازی (Benchmark) انجام شود. جست‌وجوی `q` با `LIKE` است و روی میلیون‌ها رویداد کند می‌شود؛ بازه‌ی زمانی و `severity_max` را همراه آن بدهید.
- **ظرفیت:** Parser روی یک هسته چند ده‌هزار پیام در ثانیه را پردازش می‌کند؛ گلوگاه واقعی نوشتن در MySQL است. ظرفیت واقعی را با لاگ خودتان اندازه بگیرید و روی دیسک ۷۰ گیگ حجم ذخیره را با `BEACON_LOG_RETENTION_DAYS` کنترل کنید.
- پیام‌ها تا ۸۱۹۲ بایت ذخیره می‌شوند؛ بیشتر از آن بریده می‌شود.
- اگر تجهیزی را حذف کنید، رویدادهای قبلی آن می‌مانند (بدون نام تجهیز) تا طبق Retention پاک شوند.

## عیب‌یابی

| مشکل | راه‌حل |
|---|---|
| پورت ۵۱۴ باز نمی‌شود | `journalctl -u beacon-syslog-receiver -n 30`؛ احتمالاً سرویس دیگری (مثل rsyslog با `imudp`) پورت را گرفته است: `sudo ss -lunp \| grep :514` |
| لاگ می‌رسد ولی ذخیره نمی‌شود | `curl .../api/ingest/status`: اگر `dropped_unknown_source` بالا می‌رود، تجهیز با همان IP ثبت نشده است |
| `queue_length` مدام زیاد می‌شود | `systemctl status beacon-syslog-worker` و `journalctl -u beacon-syslog-worker`؛ معمولاً دیتابیس در دسترس نیست |
| `dropped_backpressure` بالا می‌رود | Worker از ورودی عقب مانده؛ منابع سرور یا حجم لاگ را بررسی کنید |

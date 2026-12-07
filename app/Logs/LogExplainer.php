<?php

namespace App\\Logs;

/**
 * Produces cautious, offline explanations for common infrastructure log patterns.
 * The original message is never modified; unknown messages receive a severity-based fallback.
 */
final class LogExplainer
{
    /**
     * @return array{summary: string, meaning: string, action: ?string, category: string, matched: bool}
     */
    public function explain(string $message, ?string $appName = null, ?int $severity = null): array
    {
        $text = trim($message);
        $app = strtolower((string) $appName);

        if (preg_match('/Failed password for (?:invalid user )?([^ ]+) from ([0-9a-f:.]+)(?: port (\\d+))?/i', $text, $m)) {
            return $this->result(
                'تلاش برای ورود به سرور ناموفق بوده است.',
                sprintf('کاربر %s از نشانی %s تلاش کرده وارد شود، اما احراز هویت موفق نشده است.', $m[1], $m[2]),
                'اگر این تلاش را نمی‌شناسید، نشانی مبدأ و تلاش‌های مشابه را بررسی کنید و دسترسی SSH را ایمن‌تر کنید.',
                'security'
            );
        }

        if (preg_match('/Accepted (password|publickey) for ([^ ]+) from ([0-9a-f:.]+)/i', $text, $m)) {
            return $this->result(
                'ورود موفق به سرور انجام شده است.',
                sprintf('کاربر %s با روش %s از نشانی %s وارد سرور شده است.', $m[2], strtolower($m[1]) === 'publickey' ? 'کلید SSH' : 'رمز عبور', $m[3]),
                'اگر ورود برای شما آشنا نیست، حساب کاربری و نشانی مبدأ را بررسی کنید.',
                'security'
            );
        }

        if (preg_match('/%?(?:LINK|LINEPROTO)-\\d+-UPDOWN:.*?Interface\\s+([^, ]+).*?state to\\s+(up|down)\\b/i', $text, $m)
            || preg_match('/Interface\\s+([^, ]+)\\s+(?:link state|state)\\s+(up|down)\\b/i', $text, $m)) {
            $up = strtolower($m[2]) === 'up';
            return $this->result(
                $up ? 'اتصال یک رابط شبکه دوباره برقرار شده است.' : 'اتصال یک رابط شبکه قطع شده است.',
                sprintf('وضعیت رابط %s به %s تغییر کرده است.%s', $m[1], $up ? 'فعال' : 'غیرفعال', $up ? ' ارتباط شبکه از این رابط دوباره برقرار شده است.' : ' دستگاه ممکن است از طریق این رابط با شبکه ارتباط نداشته باشد.'),
                $up ? 'اگر قطعی قبلی تکرار می‌شود، کابل، پورت سوئیچ و پایداری لینک را بررسی کنید.' : 'کابل و پورت مقابل، وضعیت سوئیچ و تنظیمات رابط را بررسی کنید.',
                'network'
            );
        }

        if (preg_match('/(?:DENY|DROP|BLOCK(?:ED)?).*?(?:SRC=|source[ =])([0-9a-f:.]+).*?(?:DST=|destination[ =])([0-9a-f:.]+)/i', $text, $m)
            || preg_match('/(?:firewall|iptables|nftables).*?(?:denied|dropped|blocked).*?([0-9a-f:.]+).*?([0-9a-f:.]+)/i', $text, $m)) {
            return $this->result(
                'فایروال یک ارتباط شبکه را مسدود کرده است.',
                sprintf('ارتباطی از %s به %s طبق قانون فایروال اجازه عبور نگرفته است.', $m[1], $m[2]),
                'اگر این ارتباط باید مجاز باشد، قانون فایروال و پورت مقصد را بررسی کنید؛ در غیر این صورت ممکن است رفتار مورد انتظار باشد.',
                'security'
            );
        }

        if (preg_match('/No space left on device/i', $text)) {
            return $this->result(
                'فضای ذخیره‌سازی دستگاه پر شده است.',
                'یک برنامه نتوانسته اطلاعاتی را ذخیره کند، چون فضای دیسک یا فایل‌سیستم کافی نیست.',
                'فضای دیسک و inodeها را بررسی کنید و فایل‌های غیرضروری یا لاگ‌های قدیمی را مدیریت کنید.',
                'storage'
            );
        }

        if (preg_match('/(?:I\\/O error|Buffer I\\/O error|blk_update_request:.*error)/i', $text)) {
            return $this->result(
                'خطای خواندن یا نوشتن روی دیسک رخ داده است.',
                'سیستم‌عامل هنگام دسترسی به یک دستگاه ذخیره‌سازی با خطا روبه‌رو شده است؛ ممکن است دیسک، کابل یا کنترلر مشکل داشته باشد.',
                'سلامت دیسک، پیام‌های مرتبط در کرنل و وضعیت کنترلر یا کابل را بررسی کنید.',
                'storage'
            );
        }

        if (preg_match('/Out of memory: Killed process (\\d+) \\(([^)]+)\\)/i', $text, $m)
            || preg_match('/oom-kill:.*?task=([^, ]+)/i', $text, $m)) {
            $process = $m[2] ?? $m[1];
            return $this->result(
                'سیستم به دلیل کمبود حافظه، یک فرایند را متوقف کرده است.',
                sprintf('حافظه‌ی در دسترس کافی نبوده و سیستم برای آزاد کردن حافظه، فرایند %s را متوقف کرده است.', $process),
                'مصرف RAM و فرایندهای پرمصرف را بررسی کنید؛ در صورت تکرار، محدودیت حافظه یا ظرفیت سرور را بازبینی کنید.',
                'system'
            );
        }

        if (preg_match('/sudo:.*?COMMAND=(.+)$/i', $text, $m)) {
            return $this->result(
                'یک دستور با دسترسی مدیریتی اجرا شده است.',
                'ثبت sudo نشان می‌دهد کاربری از دسترسی مدیر سیستم برای اجرای دستور استفاده کرده است: '.trim($m[1]),
                'اگر اجرای دستور را نمی‌شناسید، کاربر اجراکننده و زمان رویداد را بررسی کنید.',
                'security'
            );
        }

        if (preg_match('/(?:Failed to start|Failed to activate) (.+?)(?:\\.|$)/i', $text, $m)) {
            return $this->result(
                'راه‌اندازی یک سرویس با خطا مواجه شده است.',
                sprintf('سیستم نتوانسته سرویس یا واحد «%s» را راه‌اندازی کند.', trim($m[1])),
                'جزئیات همان سرویس را در journal بررسی کنید؛ معمولاً پیام‌های قبل از این رویداد علت دقیق‌تری دارند.',
                'service'
            );
        }

        if (preg_match('/Started (.+?)(?:\\.|$)/i', $text, $m) && (str_contains($app, 'systemd') || str_contains($text, 'systemd'))) {
            return $this->result(
                'یک سرویس با موفقیت راه‌اندازی شده است.',
                sprintf('سرویس «%s» شروع به کار کرده است.', trim($m[1])),
                null,
                'service'
            );
        }

        return $this->fallback($severity);
    }

    /**
     * @return array{summary: string, meaning: string, action: ?string, category: string, matched: bool}
     */
    private function result(string $summary, string $meaning, ?string $action, string $category): array
    {
        return compact('summary', 'meaning', 'action', 'category') + ['matched' => true];
    }

    /**
     * @return array{summary: string, meaning: string, action: ?string, category: string, matched: bool}
     */
    private function fallback(?int $severity): array
    {
        if ($severity !== null && $severity <= 3) {
            return $this->result(
                'تجهیز یک خطا یا رویداد بحرانی گزارش کرده است.',
                'متن این پیام هنوز در الگوهای توضیح خودکار Beacon شناخته نشده است. متن اصلی و رویدادهای قبل و بعد را بررسی کنید.',
                'نام برنامه، تجهیز و پیام‌های هم‌زمان را بررسی کنید؛ از روی این پیام به‌تنهایی نمی‌توان علت قطعی را مشخص کرد.',
                'unknown'
            ) + ['matched' => false];
        }

        if ($severity === 4) {
            return $this->result(
                'تجهیز یک وضعیت هشداردهنده گزارش کرده است.',
                'این پیام در حال حاضر به‌صورت خودکار قابل تفسیر دقیق نیست؛ ممکن است نشان‌دهنده وضعیتی باشد که نیاز به بررسی دارد.',
                'متن اصلی پیام و تکرار شدن آن را بررسی کنید.',
                'unknown'
            ) + ['matched' => false];
        }

        return $this->result(
            'یک رویداد از تجهیز دریافت شده است.',
            'Beacon متن اصلی را دریافت و ثبت کرده است، اما هنوز الگوی مشخصی برای توضیح ساده‌ی این پیام پیدا نکرده است.',
            null,
            'unknown'
        ) + ['matched' => false];
    }
}

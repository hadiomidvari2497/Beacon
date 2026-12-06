# Beacon Frontend

رابط وب Beacon با **Vue 3 + TypeScript + PrimeVue (Aura) + Tailwind CSS 4**.

## وضعیت

در این مرحله فقط **تم و اسکلت رابط کاربری** پیاده‌سازی شده است. صفحات داشبورد و تجهیزات هنوز از داده نمونه (`src/mock/data.ts`) استفاده می‌کنند و به API متصل نیستند.

## اجرا

```bash
cd frontend
npm install
npm run dev        # http://localhost:5173 ، درخواست‌های /api به 127.0.0.1:8080 پروکسی می‌شوند (php artisan serve --port=8080)
npm run build      # type-check + build
```

## تم

| بخش | فایل |
|---|---|
| توکن‌های PrimeVue (رنگ اصلی، سطوح، روشن/تاریک) | `src/theme/preset.ts` |
| متغیرهای Beacon (Severity، glow، فونت، کلاس‌های کمکی) | `src/style.css` |
| حالت روشن / تاریک / سیستم | `src/composables/useTheme.ts` |
| فارسی / انگلیسی و جهت RTL / LTR | `src/composables/useLocale.ts` و `src/i18n/messages.ts` |

- حالت تاریک با کلاس `.app-dark` روی `<html>` فعال می‌شود و بین PrimeVue و Tailwind مشترک است.
- انتخاب تم و زبان در `localStorage` ذخیره می‌شود و یک اسکریپت کوچک در `index.html` قبل از اولین رندر آن را اعمال می‌کند تا فلش نداشته باشیم.
- فونت‌ها: Vazirmatn (فارسی) و Inter (انگلیسی)، به‌صورت محلی از بسته‌های `@fontsource-variable` بارگذاری می‌شوند.
- برای رشته‌های فنی (IP، hostname، لاگ خام) از کلاس‌های `ltr-text` و `mono` استفاده کنید تا داخل صفحه RTL درست نمایش داده شوند.
- رنگ Severity لاگ‌ها: `var(--sev-critical|error|warning|notice|info|debug)`.
- در استایل‌ها از ویژگی‌های منطقی (`ms-*`، `ps-*`، `start-0`، `border-e`) استفاده شود، نه `left/right`.

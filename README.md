<div dir="rtl">

# Ariya cPanel

**العربية** · **[English](README.en.md)** · **[فارسی](README.fa.md)** · **[Türkçe](README.tr.md)**

لوحة تحكم بأسلوب cPanel لخادم Linux واحد، **مجانية للاستخدام غير التجاري**. أدِر المواقع وشهادات SSL
وسجلات DNS والبريد الإلكتروني من المتصفح، إلى جانب خدمات الخادم وتطبيقات Node العاملة عبر pm2.
مبنية بـ **Laravel 11** (الواجهة البرمجية) و**Nuxt 4** فوق مكتبة **DynamicUI** من Ariya Tech،
مع تشفير الطلبات والردود.

**الموقع:** https://c-panel.ariya-tech.net/

</div>

![الشاشة الرئيسية](nuxt/public/guide/home.png)

<div dir="rtl">

## المزايا

- **المواقع**: أضف نطاقاً مع أسمائه البديلة كملفات ثابتة، أو PHP (Laravel وWordPress…) أو وكيل عكسي
  (reverse proxy) إلى منفذ محلي. النموذج نفسه يُنشئ سجل A في Cloudflare، ويصدر شهادة Let's Encrypt،
  ويفعّل البريد. يمكنك التعديل والإيقاف وعرض آخر أخطاء nginx.
- **استيراد المواقع الموجودة**: ضع ملفات nginx المكتوبة يدوياً تحت إدارة اللوحة بنقرة لكل ملف، أو *استيراد الكل*.
  تُنقل الملفات دون تغيير، وتُفحص بـ `nginx -t`، ويُتراجع عنها عند الفشل، ويمكن تعديلها من اللوحة وإرجاعها في أي وقت.
- **شهادات SSL**: شهادات Let's Encrypt (إصدار وتجديد)، وشهادات Cloudflare Origin تُنشأ عبر الواجهة البرمجية (مع دعم wildcard) أو تُلصق يدويًا، وصفحة لكل شهادة بمسارات ملفاتها وتفاصيلها ونصها العام؛ ونقل أي موقع إلى شهادة تغطيه. لا تُحذف شهادة ما زالت مستخدمة.
- **DNS**: مناطق وسجلات Cloudflare (يحتاج رمز API بصلاحيتي Zone Read وDNS Edit).
- **البريد الإلكتروني** على قاعدة بريد افتراضي موجودة لـ Postfix/Dovecot: النطاقات (مع فحص مباشر لـ
  MX/SPF/DKIM/DMARC في كل صف وزر *نشر DNS* عند وجود خطأ)، والحسابات، والتحويلات والعنوان الشامل،
  ومفاتيح DKIM، وطابور البريد.
- **الخدمات وpm2**: إعادة تحميل أو تشغيل nginx وPHP-FPM وMariaDB وPostfix وDovecot وغيرها،
  وعرض تطبيقات pm2 بالمنفذ والحالة ومدة التشغيل والمعالج والذاكرة، وإعادة تشغيلها وقراءة سجلاتها.
- **المشاريع**: اجمع مواقع المنتج الواحد (مثل pay4me بموقعي api وnuxt) في صفحة واحدة مع سكربتات النشر الخاصة به.
- **البريد عبر الويب**: *تثبيت Roundcube* وموقع بريد ويب على كل `mail.<domain>` بشهادته الخاصة.
- **مفتاح خدمة البريد** (إعدادات اللوحة): الإيقاف يوقف Postfix/Dovecot/OpenDKIM ويزيل Roundcube مع
  الإبقاء على الرسائل والحسابات، والتشغيل يعيد كل شيء.
- **بوت تيليجرام**: الحالة والمواقع والشهادات وتطبيقات Node والخدمات والنشر والتحديثات من المحادثة،
  مع تأكيدات وتنبيهات (شهادات قاربت على الانتهاء، خدمات متوقفة، قرص ممتلئ، عمليات دخول).
- **الدخول بخطوتين**: رموز تطبيق المصادقة (TOTP) مع رموز استرداد، و/أو الموافقة على كل دخول بزر في تيليجرام.
- **مراقبة التوفر**: فحص كل موقع كل دقيقة، وتنبيه في تيليجرام عند التوقف والعودة، ورسم توفر لـ 30 يوماً.
- **النسخ الاحتياطي**: كل ليلة نسخة من قواعد بيانات كل مشروع وملفات `.env` والمرفوعات و`public_html`،
  تُحفظ N يوماً وتُنسخ إلى Cloudflare R2 / S3 / B2، مع استعادة بنقرة واحدة (بعد نسخة أمان) وتقرير ليلي.
- **اختبار الاستعادة**: كل أسبوع تُحمَّل النسخ في قاعدة بيانات مؤقتة للتأكد من أنها تعمل فعلاً.
- **phpMyAdmin**: ثبّته مرة واحدة، ثم `pma.<domain>` لأي نطاق مع شهادته وبوابة كلمة مرور.
- **الأدوات**: مدير **cron**، و**عمّال الطوابير** لـ Laravel تحت pm2، و**محرر `.env`** (مع إخفاء الأسرار
  وحفظ نسخة قبل كل تعديل)، و**عارض سجلات** nginx، و**استخدام القرص** لكل مشروع، و**مسح ذاكرة Cloudflare**.
- **رسوم الخادم والتنبيهات**: المعالج والذاكرة والقرص والحمل وحركة الشبكة خلال 24 ساعة / 7 أيام، وتنبيه تيليجرام عند تجاوز حدودك.
- **أخطاء التطبيقات**: الأخطاء الجديدة في سجل كل تطبيق Laravel تصل إلى تيليجرام (مجمّعة، دون إغراق).
- **تحديثات النظام**: تحديثات أوبونتو الأمنية وغيرها، تُثبَّت من اللوحة.
- **إصدارات PHP**: ثبّت من 7.4 إلى 8.5 مع إضافات Laravel، واختر الإصدار لكل موقع.
- **الحماية بكلمة مرور**: ملفات كلمات المرور مع مستخدميها؛ اختر واحداً لكل موقع أو أزله.
- **حسابات FTP**: مستخدمو Pure-FTPd، كل منهم محصور في مجلد واحد، مع FTPS وfail2ban.
- **النشر عند الدفع (Push to deploy)**: Webhook من GitLab أو GitHub لكل مشروع يشغّل `all.sh` عند الدفع إلى
  فروعه (مثل `develop` على UAT و`main,master` على الإنتاج)، و**الترقية** تنشر المشروع على خادم الإنتاج بنقرة من UAT.
- **قواعد البيانات**: كل قاعدة MySQL بحجمها وجداولها ومستخدميها والمشروع الذي يستخدمها، وإنشاء قاعدة ومستخدم، وتنزيل أي قاعدة كملف `.sql.gz`.
- **الأمان**: سجون fail2ban والعناوين المحظورة، والمنافذ المفتوحة، ومفاتيح SSH، وعمليات دخول SSH لآخر 7 أيام،
  وتنبيه عند الدخول من عنوان جديد.
- **مواقع Git**: استنسخ مستودعاً إلى موقع جديد، واسحب آخر التحديثات من صفحة الموقع.
- **سكربتات النشر**: كل `all.sh` في المشاريع مع *تشغيل* و*تشغيل الكل* (واحداً تلو الآخر، مع سجل مباشر).
- **سجلات العمليات**: كل تغيير مسجل (من، ومتى، ومن أي عنوان IP)، مع كل أمر نُفّذ على الخادم ومخرجاته.
- بطاقة **حالة الخادم** المباشرة، وحسابات المدراء، والوضع الداكن، و**دليل المستخدم** المدمج على `/guide`.

## كيف تعمل

</div>

```
browser ──► nginx ──► Nuxt (pm2, 127.0.0.1:3120)           https://BASE_DOMAIN
                 └──► Laravel API (PHP-FPM, panel user)     https://api.BASE_DOMAIN
                          │  sudo -n (one sudoers line)
                          ▼
                 /usr/local/sbin/cpanel-helper  (Python, root)
                 nginx · certbot · OpenDKIM · systemctl · postqueue
```

<div dir="rtl">

لا يعمل Laravel أبداً بصلاحيات root. كل تغيير على الخادم يمر عبر مساعد صغير واحد (`server/cpanel-helper`)
يتحقق من كل مُدخل. لا يكتب إلا ملفات nginx التي يملكها، ويرفض الأسماء التي يخدمها ملف آخر، ويشغّل
`nginx -t` قبل كل إعادة تحميل، ويعيد الملف السابق إذا فشل الاختبار.

**انتبه:** أي عملية تعمل بمستخدم اللوحة يمكنها استدعاء المساعد عبر sudo. شغّل اللوحة بمستخدم تثق به على الخادم،
كما تفعل مع cPanel.

## المتطلبات

- أوبونتو 22.04 أو أحدث (أو Debian) مع **nginx** و**PHP 8.2-FPM** و**MariaDB/MySQL** و**certbot** و**Python 3**
- **Node 20+** و**pnpm** و**pm2** لمستخدم اللوحة
- للبريد (اختياري، ضع `PANEL_MAIL=false` في `server/panel.env` للوحة بدون بريد): Postfix + Dovecot على
  قاعدة البريد الافتراضي المعتادة، وOpenDKIM
- اسما DNS هما `BASE_DOMAIN` و`api.BASE_DOMAIN` يشيران إلى الخادم
- حزم **DynamicUI** ([PHP](https://github.com/Ariya-Tech-Net/DynamicUI-PHP) و[Nuxt](https://github.com/Ariya-Tech-Net/DynamicUI-Nuxt))
  مجانية بالترخيص نفسه وتُثبَّت تلقائياً، دون حساب أو رمز.

## التثبيت

</div>

```bash
# 1. Get the code (as the user that will run the panel — not root)
git clone https://github.com/Ariya-Tech-Net/Ariya-Cpanel.git /var/www/sites/cpanel
cd /var/www/sites/cpanel

# 2. Settings: domain, panel user, certbot email
cp server/panel.env.example server/panel.env
nano server/panel.env

# 3. Root part, once: database, root helper + sudoers line, panel certificate, nginx vhosts
sudo bash server/setup-root.sh

# 4. Build and start (run again to update)
bash server/deploy.sh
```

<div dir="rtl">

أول نشر يُنشئ ملفات `.env` ومفاتيح التشفير وأول مدير، وبيانات دخوله في `/var/www/sites/cpanel/.first-admin`.
ثم افتح `https://BASE_DOMAIN`:

1. **إعدادات اللوحة**: تحقق من عنوان IP للخادم وخادم البريد، والصق رمز Cloudflare لإدارة DNS.
2. **كل مواقع nginx ← استيراد الكل** لوضع مواقعك الحالية تحت إدارة اللوحة.

## التحديث

**من اللوحة:** تتحقق كل ساعة من GitHub وتعرض شريطاً عند صدور إصدار جديد؛ انقر **حدّث الآن**. ومع تفعيل
*التحديث التلقائي* (الافتراضي) تُثبَّت الإصدارات الجديدة كل ليلة الساعة 04:23.

**من الطرفية**، بمستخدم اللوحة وفي مجلدها:

</div>

```bash
bash server/update.sh            # git pull, root step if the helper changed (asks for sudo), deploy
bash server/update.sh --no-pull  # the files were already replaced (rsync, tarball)
```

<div dir="rtl">

## التطوير المحلي

لا حاجة إلى خادم: المساعد مُحاكى وتُستخدم SQLite.

</div>

```bash
cd api && cp .env.example .env
# set DB_CONNECTION=sqlite, PANEL_HELPER_MODE=fake, MAIL_DB_DRIVER=sqlite, APP_URL=http://127.0.0.1:8000
composer install && php artisan key:generate && php artisan migrate --seed && php artisan panel:dev-mail-db
php artisan serve

cd ../nuxt && cp .env.example .env
# set NUXT_PUBLIC_API_BASE / NUXT_PUBLIC_DYNAMIC_UI_API_BASE=http://127.0.0.1:8000
pnpm install && pnpm dev
```

<div dir="rtl">

## بنية المجلدات

| المسار | المحتوى |
|------|------|
| `api/` | واجهة Laravel البرمجية: المتحكمات، ومخططات صفحات DynamicUI، والمستودعات |
| `nuxt/` | واجهة Nuxt: الدخول والرئيسية والدليل؛ باقي الشاشات تُرسم من مخططات الواجهة البرمجية |
| `server/cpanel-helper` | مساعد root (Python، دون اعتماديات) |
| `server/setup-root.sh` | إعداد root لمرة واحدة |
| `server/deploy.sh` | البناء والترحيل وإعادة التشغيل، بمستخدم اللوحة |
| `server/update.sh` | السحب + خطوة root عند الحاجة + النشر |
| `server/panel.env.example` | إعدادات التثبيت |

## الترخيص

مجانية **للاستخدام غير التجاري** بموجب [ترخيص Ariya Tech للاستخدام غير التجاري](LICENSE).
يمكنك استخدامها ودراستها وتعديلها ومشاركتها لأغراض غير تجارية. لا يجوز لأحد بيعها أو استخدامها تجارياً
أو إزالة اسم Ariya Tech / Ariya cPanel أو شعارهما أو تغييرهما دون إذن كتابي من Ariya Tech.
للحصول على ترخيص تجاري تواصل مع [Ariya Tech](https://ariya-tech.net).

© 2026 Ariya Tech. الترخيص نفسه يشمل حزم DynamicUI.

</div>

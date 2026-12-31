# Ariya cPanel

**[العربية](README.md)** · **[English](README.en.md)** · **[فارسی](README.fa.md)** · **Türkçe**

Tek bir Linux sunucu için cPanel tarzı bir kontrol paneli, **ticari olmayan kullanım için ücretsiz**. Web sitelerini,
SSL sertifikalarını, DNS kayıtlarını ve e-postayı tarayıcıdan yönetin; sunucunun servisleri ve pm2 ile çalışan Node
uygulamaları da dahil. **Laravel 11** (API) ve **Nuxt 4** ile, Ariya Tech'in **DynamicUI** kütüphanesi üzerinde
şifreli istek ve yanıtlarla geliştirildi.

**Web sitesi:** https://c-panel.ariya-tech.net/

![Ana ekran](nuxt/public/guide/home.png)

## Özellikler

- **Siteler**: takma adlarıyla bir alan adını statik dosya, PHP (Laravel, WordPress…) ya da yerel bir porta ters vekil
  (reverse proxy) olarak ekleyin. Aynı form Cloudflare A kaydını oluşturur, Let's Encrypt sertifikası alır ve e-postayı
  açar. Düzenleme, devre dışı bırakma ve son nginx hatalarını görme.
- **Mevcut siteleri içe aktarma**: elle yazılmış nginx dosyalarını dosya başına tek tıkla ya da *Tümünü içe aktar* ile
  panelin yönetimine alın. Dosyalar değiştirilmeden taşınır, `nginx -t` ile denetlenir, hata olursa geri alınır ve
  istediğiniz zaman geri verilebilir.
- **SSL sertifikaları**: Let's Encrypt (alma, yenileme), API ile oluşturulan (wildcard destekli) veya yapıştırılan Cloudflare Origin sertifikaları ve her sertifika için dosya yolları, ayrıntıları ve açık PEM metniyle bir sayfa; bir siteyi onu kapsayan herhangi bir sertifikaya geçirme. Kullanımdaki sertifika silinmez.
- **DNS**: Cloudflare bölgeleri ve kayıtları (Zone Read + DNS Edit yetkili bir API token gerekir).
- **E-posta**, mevcut bir Postfix/Dovecot sanal posta veritabanında: alan adları (her satırda canlı MX/SPF/DKIM/DMARC
  denetimi ve hatalıysa *DNS'i yayınla* düğmesi), hesaplar, yönlendirmeler ve catch-all, DKIM anahtarları, posta kuyruğu.
- **Servisler ve pm2**: nginx, PHP-FPM, MariaDB, Postfix, Dovecot ve diğerlerini yeniden yükleme veya başlatma;
  pm2 uygulamalarını port, durum, çalışma süresi, CPU ve bellekle listeleme, loglarını okuma.
- **Projeler**: bir ürünün sitelerini (ör. api ve nuxt siteleriyle pay4me) dağıtım betikleriyle tek sayfada toplayın.
- **Web posta**: *Roundcube kur* ve her `mail.<domain>` üzerinde kendi sertifikasıyla bir web posta sitesi.
- **Posta servisi anahtarı** (Panel ayarları): kapatınca Postfix/Dovecot/OpenDKIM durur, Roundcube kaldırılır;
  postalar ve hesaplar korunur, açınca her şey geri gelir.
- **Telegram botu**: durum, siteler, sertifikalar, Node uygulamaları, servisler, dağıtımlar ve güncellemeler sohbetten;
  onaylar ve uyarılarla (süresi dolmak üzere olan sertifikalar, çöken servisler, dolu disk, oturum açmalar).
- **İki adımlı giriş**: kurtarma kodlarıyla doğrulayıcı uygulama kodları (TOTP) ve/veya her girişi Telegram düğmesiyle onaylama.
- **Erişilebilirlik izleme**: her site dakikada bir denetlenir; kesinti ve dönüşte Telegram uyarısı, 30 günlük grafik.
- **Yedekler**: her gece her projenin veritabanları, `.env` dosyaları, yüklemeleri ve `public_html` yedeği; N gün saklanır
  ve Cloudflare R2 / S3 / B2'ye kopyalanır. Tek tıkla geri yükleme (önce güvenlik kopyası) ve gece raporu.
- **Geri yükleme testi**: yedekler her hafta geçici bir veritabanına yüklenerek çalıştıkları kanıtlanır.
- **phpMyAdmin**: bir kez kurun, sonra her alan adı için kendi sertifikası ve parola kapısıyla `pma.<domain>`.
- **Araçlar**: **cron** yöneticisi, pm2 altında Laravel **kuyruk işçileri**, **`.env` düzenleyici** (gizli değerler maskeli,
  her kayıttan önce kopya), nginx **log görüntüleyici**, proje başına **disk kullanımı** ve **Cloudflare önbellek temizleme**.
- **Sunucu grafikleri ve uyarılar**: 24 saat / 7 günlük CPU, bellek, disk, yük ve trafik; sınırlar aşılınca Telegram uyarısı.
- **İşlemler**: uygulamaya göre gruplanmış, htop benzeri canlı liste; CPU'nun neden meşgul olduğunu sade dille açıklayan bulgular; 24 saat / 7 günün en yoğun uygulamaları; her işlem için iş parçacıkları, dosyalar, bağlantılar, çalışan MariaDB sorguları, 5 saniyelik strace, durdurma / sonlandırma / duraklatma ve öncelik.
- **Uygulama hataları**: her Laravel uygulamasının logundaki yeni hatalar Telegram'a gider (gruplanmış, mesaj seli olmadan).
- **Sistem güncellemeleri**: Ubuntu güvenlik ve diğer güncellemeleri panelden kurulur.
- **PHP sürümleri**: Laravel eklentileriyle 7.4–8.5 kurun, her site kendi sürümünü seçer.
- **Parola koruması**: kullanıcılarıyla parola dosyaları; her site için birini seçin ya da kaldırın.
- **FTP hesapları**: her biri tek bir klasöre kilitli Pure-FTPd sanal kullanıcıları, FTPS ve fail2ban ile.
- **Push ile dağıtım**: proje başına bir GitLab veya GitHub webhook'u, dallarına push yapılınca `all.sh` çalıştırır
  (ör. UAT'de `develop`, üretimde `main,master`); **terfi** projeyi UAT'den tek tıkla üretime dağıtır.
- **Veritabanları**: her MySQL veritabanı boyutu, tabloları, kullanıcıları ve kullanan projesiyle; veritabanı ve kullanıcı oluşturma, bir veritabanını `.sql.gz` dökümü olarak indirme.
- **Güvenlik**: fail2ban hapisleri ve engellenen IP'ler, açık portlar, SSH anahtarları, son 7 günün SSH girişleri
  ve yeni bir IP'den girişte uyarı.
- **Git siteleri**: bir depoyu yeni bir siteye klonlayın, site sayfasından son değişiklikleri çekin.
- **Dağıtım betikleri**: projelerdeki her `all.sh`, *Çalıştır* ve *Tümünü çalıştır* ile (sırayla, canlı log).
- **İşlem logları**: her değişiklik kaydedilir (kim, ne zaman, hangi IP'den), sunucuda çalışan her komut ve çıktısıyla.
- Canlı **sunucu durumu** kartı, yönetici hesapları, karanlık mod ve `/guide` adresinde yerleşik **kullanım kılavuzu**.

## Nasıl çalışır

```
browser ──► nginx ──► Nuxt (pm2, 127.0.0.1:3120)           https://BASE_DOMAIN
                 └──► Laravel API (PHP-FPM, panel user)     https://api.BASE_DOMAIN
                          │  sudo -n (one sudoers line)
                          ▼
                 /usr/local/sbin/cpanel-helper  (Python, root)
                 nginx · certbot · OpenDKIM · systemctl · postqueue
```

Laravel asla root olarak çalışmaz. Sunucudaki her değişiklik, her girdiyi doğrulayan küçük bir yardımcıdan
(`server/cpanel-helper`) geçer. Yalnızca kendi nginx dosyalarını yazar, başka bir dosyanın sunduğu adları reddeder ve
her yeniden yüklemeden önce `nginx -t` çalıştırır; test başarısız olursa önceki dosyayı geri koyar.

**Dikkat:** panel kullanıcısıyla çalışan her süreç yardımcıyı sudo ile çağırabilir. Paneli, sunucuda güvendiğiniz bir
kullanıcıyla çalıştırın; cPanel'de olduğu gibi.

## Gereksinimler

- **nginx**, **PHP 8.2-FPM**, **MariaDB/MySQL**, **certbot** ve **Python 3** ile Ubuntu 22.04+ (veya Debian)
- Panel kullanıcısı için **Node 20+**, **pnpm** ve **pm2**
- E-posta için (isteğe bağlı; e-postasız panel için `server/panel.env` içinde `PANEL_MAIL=false`): olağan sanal posta
  veritabanında Postfix + Dovecot ve OpenDKIM
- Sunucuyu gösteren iki DNS adı: `BASE_DOMAIN` ve `api.BASE_DOMAIN`
- **DynamicUI** paketleri ([PHP](https://github.com/Ariya-Tech-Net/DynamicUI-PHP), [Nuxt](https://github.com/Ariya-Tech-Net/DynamicUI-Nuxt))
  aynı lisansla ücretsizdir ve otomatik kurulur; hesap veya token gerekmez.

## Kurulum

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

İlk dağıtım `.env` dosyalarını, şifreleme anahtarlarını ve ilk yöneticiyi oluşturur; giriş bilgileri
`/var/www/sites/cpanel/.first-admin` dosyasındadır. Ardından `https://BASE_DOMAIN` adresini açın:

1. **Panel ayarları**: sunucu IP'sini ve posta sunucusunu kontrol edin, DNS yönetimi için Cloudflare token'ını yapıştırın.
2. **Tüm nginx siteleri → Tümünü içe aktar** ile mevcut siteleri panelin yönetimine alın.

## Güncelleme

**Panelden:** her saat GitHub'ı denetler ve yeni sürüm çıkınca bir şerit gösterir; **Şimdi güncelle**'ye tıklayın.
*Otomatik güncelleme* açıkken (varsayılan) yeni sürümler her gece 04:23'te kurulur.

**Terminalden**, panel kullanıcısıyla ve panel klasöründe:

```bash
bash server/update.sh            # git pull, root step if the helper changed (asks for sudo), deploy
bash server/update.sh --no-pull  # the files were already replaced (rsync, tarball)
```

## Yerel geliştirme

Sunucu gerekmez: yardımcı taklit edilir ve SQLite kullanılır.

```bash
cd api && cp .env.example .env
# set DB_CONNECTION=sqlite, PANEL_HELPER_MODE=fake, MAIL_DB_DRIVER=sqlite, APP_URL=http://127.0.0.1:8000
composer install && php artisan key:generate && php artisan migrate --seed && php artisan panel:dev-mail-db
php artisan serve

cd ../nuxt && cp .env.example .env
# set NUXT_PUBLIC_API_BASE / NUXT_PUBLIC_DYNAMIC_UI_API_BASE=http://127.0.0.1:8000
pnpm install && pnpm dev
```

## Klasör yapısı

| Yol | İçerik |
|------|------|
| `api/` | Laravel API: denetleyiciler, DynamicUI sayfa şemaları, depolar |
| `nuxt/` | Nuxt ön yüzü: giriş, ana sayfa, kılavuz; diğer ekranlar API şemalarından çizilir |
| `server/cpanel-helper` | root yardımcısı (Python, bağımlılıksız) |
| `server/setup-root.sh` | tek seferlik root kurulumu |
| `server/deploy.sh` | derleme, migrasyon ve yeniden başlatma, panel kullanıcısıyla |
| `server/update.sh` | pull + gerekirse root adımı + dağıtım |
| `server/panel.env.example` | kurulum ayarları |

## Lisans

[Ariya Tech Ticari Olmayan Lisansı](LICENSE) kapsamında **ticari olmayan kullanım için ücretsiz**.
Ticari olmayan amaçlarla kullanabilir, inceleyebilir, değiştirebilir ve paylaşabilirsiniz. Ariya Tech'in yazılı izni
olmadan kimse onu satamaz, ticari olarak kullanamaz veya Ariya Tech / Ariya cPanel adını ya da logosunu kaldıramaz
veya değiştiremez. Ticari lisans için [Ariya Tech](https://ariya-tech.net) ile iletişime geçin.

© 2026 Ariya Tech. Aynı lisans DynamicUI paketlerini de kapsar.

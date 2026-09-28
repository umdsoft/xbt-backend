# Outreach — yuborishni ishga tushirish (runbook)

Maqsad: tasdiqlangan investor xatlarini hokimlikning o'z Mailcow serveri orqali xavfsiz
yuborishni yoqish. Har bir qadam oxirida tekshiruv bor. Loyiha: [PLAN-send.md](PLAN-send.md).

**Qoida:** `php artisan outreach:send-preflight` hamma qatorda PASS bermaguncha `live` rejim yoqilmaydi.

## 0. Hozirgi holat (2026-09-28)

| Qism | Holat |
|---|---|
| Yuborish kodi, navbat, himoya, obunadan chiqish, IMAP poller, MCP, UI | **prod'da** (`deploy/outreach`), yuborish `OUTREACH_SEND_MODE=off` |
| `mail.digital-xorazm.uz` A → 89.249.62.68 | ✓ (Cloudflare) |
| `invest.digital-xorazm.uz`: Mailcow domeni, DKIM, MX/SPF/DKIM/DMARC | ✓ (preflight PASS) |
| `outreach@invest…` quti (SMTP+IMAP+bounce), aliaslar `invest1..3@` → `outreach@` | ✓; parol prod `.env` va `D:\kadr\pochta\pochta-prod-hisoblar-20260912.txt` da |
| Prod `.env`: `OUTREACH_SMTP_*`, `OUTREACH_INBOX_*`, `OUTREACH_BOUNCE_ADDRESS` | ✓; SMTP login PASS, poller ichki sinov xatini o'qidi |
| PTR 89.249.62.68 → mail.digital-xorazm.uz | **One-Net'dan kutilmoqda** (xat yuborildi) |
| Spamhaus PBL | **ro'yxatda** — PTR'dan keyin chiqarish (2-qadam) |
| Jo'natuvchi rekvizitlari (`OUTREACH_SENDER_*`) | **kutilmoqda** |
| UI'da jo'natuvchi qutilar (`invest1..3@`) | go-live kuni qo'shiladi (qizdirish sanasi = shu kun) |
| `invest@digital-xorazm.uz` quti + BCC nusxa → `outreach@invest…` (Mailcow) | ✓ 2026-09-28; jo'natuvchi sifatida ulash — **§9** |
| Davlatlar ro'yxati (`country-analysis.md`) | kutilmoqda |

## 1. PTR (One-Net)
Tekshiruv: `nslookup 89.249.62.68` → `mail.digital-xorazm.uz`. Preflight'da `PTR` qatori PASS.

## 2. Spamhaus PBL'dan chiqarish
https://check.spamhaus.org → `89.249.62.68` → PBL "More Info" → "I am running my own mail server".
ISP boshqaruvida bo'lsa — One-Net orqali. Chiqarish 1 yil amal qiladi (yangilash eslatmasi qo'yilsin).
Tekshiruv: sahifada PBL yo'q.

## 3. Gmail sinovi (umumiy pochta)
`php artisan outreach:send-preflight --test-to=<gmail manzil>` yoki Mailcow'dan oddiy xat.
Xat Gmail **Inbox**'ga tushishi kerak (Spam emas). Rad etilsa — javob matnini saqlab, qayta tahlil.

## 4. Mailcow: yuborish domeni va qutilar
1. Yuborish domeni: `invest.digital-xorazm.uz` (yoki egasi tanlagan domen) Mailcow'da domen sifatida.
2. DKIM kalitini Mailcow yaratadi → Cloudflare TXT `dkim._domainkey.invest…`.
3. DNS (Cloudflare, DNS only): MX `invest…` → `pochta.digital-xorazm.uz`;
   SPF `v=spf1 ip4:89.249.62.68 -all`; DMARC `v=DMARC1; p=none; rua=mailto:postmaster@digital-xorazm.uz`.
4. Jo'natuvchi qutilar (boshlanishiga 3–5 ta, keyin ~25 gacha).
5. Bitta **SMTP xizmat hisobi** — barcha pool qutilari nomidan yuborish huquqi bilan (Mailcow sender ACL).
6. Bitta **markaziy javoblar qutisi**; pool qutilari unga forward qiladi; bounce manzili ham shu.
7. Mailcow'da har quti uchun rate-limit (masalan 50/kun) — platformadagi limitdan yuqori, ikkinchi himoya.

## 5. Platforma `.env` (production)
```
OUTREACH_SMTP_HOST=<mailcow LAN host>   OUTREACH_SMTP_PORT=587   OUTREACH_SMTP_SCHEME=smtp
OUTREACH_SMTP_USERNAME=<xizmat hisobi>  OUTREACH_SMTP_PASSWORD=<.env da>
OUTREACH_INBOX_HOST=<mailcow LAN host>  OUTREACH_INBOX_USERNAME=<javoblar qutisi>  OUTREACH_INBOX_PASSWORD=<.env da>
OUTREACH_BOUNCE_ADDRESS=<javoblar qutisi>
OUTREACH_SENDER_NAME=…  OUTREACH_SENDER_TITLE=…  OUTREACH_SENDER_ORG=…  OUTREACH_SENDER_ADDRESS=…
OUTREACH_SEND_MODE=off
```
Pool qutilari UI'da: **Ҳорижий инвесторлар → Юбориш → Қути қўшиш** (qizdirish qutining birinchi jonli xati kuni boshlanadi).

## 6. Preflight
`php artisan outreach:send-preflight` — barcha qator PASS.

## 7. Test rejimi
`OUTREACH_SEND_MODE=test`, `OUTREACH_SEND_TEST_RECIPIENT=<o'z qutimiz>` — bir necha real seriyani
tasdiqlab, hammasi o'z qutimizga kelishini, sarlavhalar va obunadan chiqish havolasi ishlashini tekshirish.

## 8. Jonli rejim
`OUTREACH_SEND_MODE=live`. Birinchi 2 hafta har kuni "Юбориш" sahifasini kuzatish:
bounce < 2%, "Қарор кутмоқда" bo'sh, avtomatik to'xtatish yo'q. Hajm qizdirish jadvali bo'yicha o'zi oshadi.

## 9. Jo'natuvchi: `invest@digital-xorazm.uz` (2026-09-28)

Egasining qarori (PLAN-send §11, 5): xatlar `invest@digital-xorazm.uz` nomidan ketadi; HTML xat — PLAN-send §7a.

### 9.1 Mailcow — bajarildi (2026-09-28)
- `invest@digital-xorazm.uz` — oddiy quti, 2 GB. Parol faqat `D:\kadr\pochta\pochta-prod-hisoblar-20260912.txt` da.
- Mailcow **BCC map** (turi `rcpt`, Configuration → BCC): `invest@digital-xorazm.uz` ga kelgan har bir xat
  nusxasi → `outreach@invest.digital-xorazm.uz` (poller qutisi). Tekshirildi: `bcc.php` `invest@` uchun
  `201 outreach@invest…`, boshqa manzillar uchun nusxa yo'q.
- Sender ACL o'zgartirilmadi: Postfix faqat envelope'ni tekshiradi (`reject_authenticated_sender_login_mismatch`),
  envelope esa `outreach@invest…` — login'ning o'zi.
- Bitta ichki sinov xati (login/envelope `outreach@invest…`, From `invest@digital-xorazm.uz`, → `admin@digital-xorazm.uz`,
  HTML+matn): Postfix `status=sent` (queue `A1A4AC342F`). Yetkazilgan xat Rspamd'da tashqi server nigohi bilan
  qayta skan qilindi (IP 89.249.62.68): `R_SPF_ALLOW`, `R_DKIM_ALLOW [invest.digital-xorazm.uz:s=dkim]`,
  `DMARC_POLICY_ALLOW [digital-xorazm.uz]`, ball 1.49 (no action). `FORGED_SENDER` +0.3 — envelope From'dan
  farq qilgani uchun, kichik.
- Qutining Mailcow'dagi ismi: "Khorezm Regional Government" (webmail'dan yozilganda From ismi).
- 2-ichki sinov (yangi blank dizayn, ism/lavozim sozlanmagan, From "Khorezm Regional Government"):
  `status=sent` (queue `84B97C342A`), SPF/DKIM/DMARC PASS, imzoda placeholder yo'q. Rspamd'dagi
  `MX_TIMEOUT_CONNECT`/`REPLYTO_MX_TIMEOUT_CONNECT` (+2/+2) — LAN ichidan o'z public MX'imizga ulanib
  bo'lmagani (hairpin), tashqi qabul qiluvchida bo'lmaydi.

### 9.2 Oqim
```
Platforma ──SMTP 587, login outreach@invest…──▶ Mailcow ──▶ kompaniya
  MAIL FROM (Return-Path) = outreach@invest…          OUTREACH_BOUNCE_ADDRESS — o'zgarmaydi
  From / Reply-To          = invest@digital-xorazm.uz  outreach_senders qatori
  Message-ID               = <uuid@digital-xorazm.uz>  yuborishdan oldin bazaga yoziladi
  DKIM d=invest.digital-xorazm.uz  (Mailcow envelope domeni bilan imzolaydi) → DMARC relaxed moslik bilan o'tadi

Javob  ──▶ invest@digital-xorazm.uz  (odamlar webmail'da bemalol o'qiydi)
             └─ BCC nusxa ──▶ outreach@invest… ──▶ outreach:poll-inbox  (In-Reply-To/References = bizning Message-ID)
Bounce ──▶ outreach@invest… (envelope) ──▶ outreach:poll-inbox  (DSN ichidagi asl Message-ID bo'yicha)
```
Nega poller `invest@` ni o'qimaydi:
- Poller faqat **o'qilmagan** (`UNSEEN`) xatlarni oladi. Kimdir `invest@` ni webmail'da ochsa, javob "o'qilgan"
  bo'lib qoladi va CRM'ga tushmaydi (seriya to'xtamaydi, eslatma xati ketib qolishi mumkin). Alohida,
  faqat mashina o'qiydigan quti bu xavfni yo'q qiladi.
- Postfix **o'zi yaratgan** bounce'larga (qabul qiluvchi server RCPT'da rad etganda — eng ko'p holat) BCC
  qo'shmaydi. Envelope `outreach@invest…` da qolgani uchun bunday DSN to'g'ridan-to'g'ri poller qutisiga tushadi.
- Platforma `.env`idagi SMTP/IMAP/bounce kalitlari o'zgarmaydi.

Muqobil (hozir tavsiya etilmaydi): DKIM `d=digital-xorazm.uz` bilan qat'iy moslik kerak bo'lsa, envelope
ham `invest@` bo'lishi kerak → unda poller `invest@` ni o'qiydi (`OUTREACH_INBOX_*`, `OUTREACH_BOUNCE_ADDRESS`,
SMTP login `invest@`), BCC map o'chiriladi va odamlar `invest@` ni webmail'da ochmasligi shart.

### 9.3 DNS (Cloudflare DoH, 2026-09-28) — o'zgartirish kerak emas
| Yozuv | Qiymat | |
|---|---|---|
| SPF `digital-xorazm.uz` | `v=spf1 mx ip4:89.249.62.68 ~all` | ✓ |
| DKIM `dkim._domainkey.digital-xorazm.uz` | RSA 2048 | ✓ |
| DMARC `_dmarc.digital-xorazm.uz` | `p=quarantine`; `adkim`/`aspf` yo'q = relaxed | ✓ From domeni siyosati |
| SPF `invest.digital-xorazm.uz` | `v=spf1 ip4:89.249.62.68 -all` | ✓ envelope |
| DKIM `dkim._domainkey.invest.digital-xorazm.uz` | RSA 2048 | ✓ imzo domeni |
| DMARC `_dmarc.invest.digital-xorazm.uz` | `p=none; adkim=s; aspf=s` | faqat From `@invest…` bo'lsa qo'llanadi |
| PTR 89.249.62.68 / A `mail.digital-xorazm.uz` | `mail.digital-xorazm.uz` / 89.249.62.68 | ✓ FCrDNS = HELO |
| MX `digital-xorazm.uz` | `pochta.digital-xorazm.uz` → 89.249.62.68 | ✓ |

Gmail uchun asosiy to'siq o'zgarmadi: Spamhaus PBL (§2).

### 9.4 Production qadamlari (deploy kuni — asosiy sessiya)
1. Kod (`feature/outreach-html-mail` merge qilingandan keyin) va migratsiya:
   `php artisan migrate --force` — `2026_09_29_150000_make_advisor_outreach_sender_warmup_start_optional`
   (`outreach_senders.warmup_started_on` NULL bo'la oladi). So'ng `php artisan optimize` (config/route/view kesh).
2. Prod'da hali hech narsa jonli yuborilmagan (`OUTREACH_SEND_MODE=off`), shuning uchun mavjud qutilar
   qizdirishni boshidan boshlasin:
   ```sql
   UPDATE advisor.outreach_senders SET warmup_started_on = NULL;
   ```
3. `.env` — **o'zgarmaydi** (faqat tekshiring): `OUTREACH_SMTP_USERNAME=outreach@invest.digital-xorazm.uz`,
   `OUTREACH_INBOX_USERNAME=outreach@invest.digital-xorazm.uz`, `OUTREACH_BOUNCE_ADDRESS=outreach@invest.digital-xorazm.uz`.
   Imzo kalitlari (egasidan):
   - **jonli rejim uchun shart:** `OUTREACH_SENDER_NAME`, `OUTREACH_SENDER_TITLE` (hali yo'q);
   - standart qiymati bor, kerak bo'lsa almashtiriladi: `OUTREACH_SENDER_ORG` ("Khorezm Regional Government"),
     `OUTREACH_SENDER_ADDRESS` ("Urgench, Khorezm Region, Uzbekistan");
   - ixtiyoriy, faqat berilsa ko'rinadi (to'qib chiqarilmaydi): `OUTREACH_SENDER_OFFICE` (blankdagi bo'lim qatori),
     `OUTREACH_SENDER_PHONE`, `OUTREACH_SENDER_WEBSITE` (http/https).
   From ismi = `OUTREACH_SENDER_NAME`, bo'lmasa tashkilot nomi. `OUTREACH_SEND_MODE=off` qoladi (keyin 7–8-qadamlar).
   So'ng `php artisan config:cache`.
4. Jo'natuvchi qatori — UI: **Ҳорижий инвесторлар → Юбориш → Қути қўшиш**: email `invest@digital-xorazm.uz`,
   ism — faqat UI yorlig'i (xatning From ismi 3-qadamdagi qoidadan olinadi), `daily_cap_max` 40. Qizdirish
   birinchi jonli xat kuni boshlanadi (API sana qabul qilmaydi). `invest1..3@invest…` qutilari qo'shilmaydi
   (kerak bo'lsa keyin, hajm uchun).
5. `php artisan outreach:send-preflight` — endi From domeni (`digital-xorazm.uz`) va envelope domeni
   (`invest.digital-xorazm.uz`) ikkalasi tekshiriladi; PTR/Spamhaus'dan tashqari hammasi PASS bo'lishi kerak.
6. BCC nusxasini sinash (egasi ruxsati bilan): ichki qutidan `invest@digital-xorazm.uz` ga qisqa xat →
   ~5 daqiqada CRM **Жавоблар**da bog'lanmagan javob sifatida chiqadi → "кўриб чиқилди" deb belgilang.
7. Sig'im (bitta quti): 1-hafta 10/kun, 2-hafta 20, 3-hafta 30, keyin 40 (`daily_cap_max`); faqat Du–Ju va
   oluvchi vaqti bilan 09–16 → haftasiga ≈ 50 → 100 → 150 → 200 xat; bir domenga kuniga 2 ta. Kuniga ~1000
   uchun pool kerak (PLAN-send §1a).

## Favqulodda
- **To'xtatish:** "Юбориш" → "Паузага қўйиш" (navbat saqlanadi) yoki `.env` da `OUTREACH_SEND_MODE=off`.
- Avtomatik to'xtatish yoqilsa — sababi sahifada; bartaraf etilgach "Қайта ёқиш".
- Spamhaus/Gmail rad etishi ko'rinsa — darhol pauza, rasmiy pochta ham shu IP'da ekanini unutmang.

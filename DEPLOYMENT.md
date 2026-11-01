# Deployment — Agency API

Target: **Azure App Service** `as-api-agency-bt-apps` (Linux, container), dijangkau lewat Static
Web App `swa-agency-bt-apps` — `https://ashy-river-0ddc1fa00.5.azurestaticapps.net`. Resource
dibuat 2026-09-14 dengan `D:\INIT-ASL\infra\az\provision-crewing-agency.ps1`; identitas dan ID
ada di `D:\INIT-ASL\.claude\azure-session-handoff.md` §0.

## Alur CI/CD

Push ke `production` menjalankan `.github/workflows/deploy.yml`:

1. **Quality** (`quality.yml`), dua job paralel. Job `quality` menjalankan `composer audit`, Pint, dan
   PHPUnit Unit + Feature di SQLite. Job `integration` menjalankan suite `tests/Integration` di service
   `postgres:18`, untuk tipe kolom, lock, dan constraint yang dimaafkan SQLite. Satu job gagal = tidak
   ada deploy.
2. Build image `acrbtapps.azurecr.io/agency-api:<sha>` (plus tag `production` sebagai penunjuk)
   dengan `APP_BUILD_SHA=<sha>`, lalu push ke ACR.
3. `az webapp start`, lalu App Service diarahkan ke tag sha.
4. **Gerbang health**: `GET /api/v1/health` lewat origin SWA harus menjawab `status: ok` dengan
   `build` = sha commit. Endpoint itu menyentuh database dan menyebut build yang menjawab,
   jadi container lama yang masih melayani tidak bisa meloloskan deploy baru.
5. Health check platform `/up` dipasang setelah gerbang lolos.

Pull request hanya menjalankan `quality.yml`.

- **Migrasi jalan dari entrypoint** (`RUN_MIGRATIONS=1`), bukan dari CI: runner GitHub tidak
  bisa menjangkau `psq-bt-apps`. Aman hanya selama app berjalan satu instance.
- **Autentikasi CI = OIDC** (`gha-agency-backend-laravel`). Tidak ada kredensial tersimpan.

## Variable GitHub (repo ini)

| Nama | Jenis | Isi |
|---|---|---|
| `AZURE_CLIENT_ID` | variable | app registration `gha-agency-backend-laravel` |
| `AZURE_TENANT_ID` | variable | tenant Entra ID |
| `AZURE_SUBSCRIPTION_ID` | variable | subscription `rg-init-bt-apps` |

Ketiganya sudah diisi 2026-09-14. Tidak ada GitHub Secret: ID bukan rahasia, dan aksesnya
dibatasi federated credential ke branch `production` repo ini.

## Application Settings

Secret selalu Key Vault reference ke `kv-bt-apps`, dibaca managed identity app:

| Setting | Secret |
|---|---|
| `APP_KEY` | `agency-app-key` |
| `DB_PASSWORD` | `pg-admin-password` |
| `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY` | `agency-passport-private-key` / `-public-key` |
| `PASSPORT_PASSWORD_CLIENT_ID` / `_SECRET` | `agency-passport-client-id` / `-client-secret` |
| `SEED_USER_PASSWORD` | `agency-seed-user-password` |
| `AZURE_STORAGE_KEY` | access key `sabtapps` (secret baru, mis. `agency-storage-key`) |

Lampiran invoice (Blob) butuh tiga setting biasa lagi: `ATTACHMENT_DISK=azure`,
`AZURE_STORAGE_NAME=sabtapps`, `AZURE_STORAGE_CONTAINER=agency-invoices`. Kalau `ATTACHMENT_DISK`
`azure` tapi salah satu `AZURE_STORAGE_*` kosong, app jatuh ke disk lokal container dengan
warning di log — dan file di sana **hilang saat restart**. Prasyarat di storage account
(dicek 2026-10-24, belum ada): container `agency-invoices`, dan aturan jaringan yang
mengizinkan subnet `snet-app-bt-apps` (firewall `sabtapps` saat ini `Deny` kecuali satu IP).
Browser tidak perlu akses ke Blob: unduhan di-stream lewat API dengan signed URL relatif
5 menit, bukan link SAS (keputusan owner 2026-10-24).

`TRUSTED_PROXIES=*` aman di sini karena akses langsung ke App Service ditolak 400 oleh linked
backend. App Service meng-cache nilai Key Vault reference: setelah nilai secret diganti,
**restart** app.

Status resolusi reference (jangan diasumsikan — reference yang gagal diam-diam):

```powershell
az rest --method GET --uri "/subscriptions/6737b2fd-a9ce-4419-911a-c590ea7f8fc1/resourceGroups/rg-init-bt-apps/providers/Microsoft.Web/sites/as-api-agency-bt-apps/config/configreferences/appsettings?api-version=2022-03-01"
```

## Boot pertama

Container menolak menyala tanpa kunci Passport yang valid (`passport:verify-keys`) dan membuat
client password-grant dari `PASSPORT_PASSWORD_CLIENT_ID` / `_SECRET` (`agency:ensure-passport-client`).

Di produksi `AgencySeeder` hanya membuat **satu** akun Admin, dengan email dari setting
`SEED_ADMIN_EMAIL` dan password dari `SEED_USER_PASSWORD` (Key Vault). Tanpa salah satunya
seeder menolak jalan. Akun `ops@`/`finance@`/`pr@agency.local` hanya dibuat di lokal/testing;
akun orang sungguhan dibuat Admin lewat halaman Users.

1. Tambahkan `RUN_SEED=1` (dan `SEED_ADMIN_EMAIL`) hanya untuk boot pertama.
2. Setelah akun ada, hapus `RUN_SEED`. Seeder create-only, jadi menyala ulang tidak mereset
   password — tapi tidak ada alasan membiarkannya.
3. Password awal ada di Key Vault (`agency-seed-user-password`); ganti lewat menu ganti
   password segera setelah login pertama.

Catatan: Azure sudah pernah di-seed (2026-09-14) dengan versi seeder lama, jadi
`admin@`, `ops@` dan `finance@agency.local` mungkin sudah ada di `db_agency`. Seeder baru tidak
menghapusnya — nonaktifkan lewat halaman Users bila tidak dipakai.

## Rilis B3: job order (`port_calls` → `job_orders`)

Isi: tabel `port_calls` jadi `job_orders` (beserta index, constraint, dan kunci JSON `job_order_id` /
`job_order` / `activeJobOrders`), capability `portcalls.*` jadi `joborders.*`, nomor JO `NNNN/AST.JO/YYYY`
(tahun WIB, lewat tabel `document_counters`, tidak pernah dipakai ulang), dua PIC akun
(`marketing_pic_id`, `ops_pic_id`), mata uang per JO, ATA/ATD, mata uang default + termin di klien, dan
endpoint `GET /job-orders/pic-options`. Migrasi `2026_10_29_100001`–`100005` jalan dari entrypoint.
Alias `/api/v1/port-calls` dan input `portCallId` tetap diterima satu rilis (dihapus di B4). Rencana
lengkap: `Agency/docs/superpowers/plans/2026-10-29-agency-b3-job-orders.md` (di luar repo).

**Prasyarat:**
1. Rilis hotfix login (bagian di bawah) sudah jalan dan login produksi terbukti 200.
2. Kedua repo sudah di-commit. Di pohon BE: `composer audit` dan `pint --test` exit 0 (keduanya
   langkah pertama `quality.yml`; kalau gagal, tidak ada yang ter-deploy).
3. `RUN_MIGRATIONS` = `1`. Gerbang health hanya menjalankan `select 1`, jadi container yang melewatkan
   migrasi tetap lolos sambil berjalan di skema lama:
   `az webapp config appsettings list -g rg-init-bt-apps -n as-api-agency-bt-apps --query "[?name=='RUN_MIGRATIONS'].value" -o tsv`
4. `IMPORT_CONFIRM` tidak ada (cek namanya saja, seperti perintah di atas dengan `.name`).
5. Cek `DB_USERNAME` app (nama user, bukan rahasia) dengan perintah yang sama. Kalau berbeda dari admin
   yang dipakai untuk dump/restore, Rollback B3 langkah 3 wajib diikuti
   `GRANT ALL ON SCHEMA public TO <user app>; GRANT ALL ON ALL TABLES IN SCHEMA public TO <user app>; GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO <user app>;`
   Tanpa itu objek hasil restore milik admin, dan image lama gagal dengan "permission denied".
6. Catat untuk rollback: sha BE yang sedang jalan (`"build"` di `GET <SWA>/api/v1/health`) dan run
   workflow SPA terakhir yang hijau di `agency-web-react`.

**Urutan (di luar jam kerja, hindari 02:30 UTC = 09:30 WIB saat `audit:archive` jalan):**
0. **Dump `db_agency` tepat sebelum push**, di dalam jendela pemeliharaan; dump yang lebih tua kehilangan
   penulisan sesudahnya. Ini satu-satunya jalur rollback. Dari IP kantor yang ada di firewall
   `psq-bt-apps`, password admin dari Key Vault (`pg-admin-password`) di environment, jangan di file:

   ```bash
   pg_dump --format=custom --no-owner --host <host psq-bt-apps> --username <admin> --dbname db_agency --file db_agency-preB3-<YYYYMMDD-HHMM>.dump
   pg_restore --list db_agency-preB3-<YYYYMMDD-HHMM>.dump | head   # dump bisa dibaca
   ```

1. **Push BE `production`.** `deploy.yml` menjalankan `quality.yml` (audit, Pint, SQLite, job PostgreSQL),
   lalu build, swap, dan gerbang health. Selama swap (beberapa menit) container lama masih mencari
   `port_calls`, jadi board dan invoice menjawab 500 sampai container baru mengambil alih.
2. **Cek API sebelum SPA** (login sebagai owner). Kalau satu saja gagal, jangan push FE; fix-forward atau
   Rollback B3.
   - `GET /api/v1/health` menyebut sha baru.
   - `/api/v1/job-orders?status=ongoing` menjawab 200 dan **setiap** baris punya `jo_number` (bukti
     migrasi benar-benar jalan; gerbang health tidak membuktikannya).
   - `/api/v1/port-calls?status=ongoing` menjawab 200 (alias).
   - Layar Roles terbuka dan Ops masih memegang `joborders.manage`.
   - Jejak audit menampilkan baris lama sebagai `JobOrder`.
3. **Push FE `production`**, lalu minta pengguna **reload** (keputusan owner Q5 (a)).
4. **Cek SPA:** `/job-orders` tampil dengan kolom nomor JO, `/board?status=ongoing` di-redirect, form JO
   menampilkan dua PIC, form klien menampilkan mata uang dan termin. Jangan membuat JO uji di produksi:
   setiap JO memakai satu nomor nyata.

**Yang terjadi pada data lama (sengaja):**
- Semua JO lama, termasuk yang terhapus, mendapat nomor per tahun WIB, urut `created_at`. Penghitung
  per tahun berhenti di nomor terakhir, jadi JO baru melanjutkan.
- Mata uang JO lama (keputusan owner Q1 (b)): kalau semua invoice billable-nya (bukan draft, atau draft
  yang punya baris) bermata uang sama, JO mengambil mata uang itu; selain itu USD. Semua draft invoice
  yang belum punya baris (termasuk master draft, juga draft kosong yang dibuat Finance dengan mata uang
  lain) ikut mata uang JO, jadi draft kosong milik JO tanpa invoice billable menjadi USD. Aturan yang
  sama berlaku sesudah rilis setiap kali mata uang JO diubah.
- JO lama tanpa PIC akun tetap menampilkan teks PIC lamanya (`pic_internal`, kini read-only).

**Akibat yang diketahui selama jendela deploy (diterima owner, Q5 (a)):** tab yang masih memuat bundle
lama, sampai reload,
- tidak menampilkan tombol tulis board (capability sudah berganti nama, `/auth/me` tanpa alias);
- menampilkan kolom kapal di daftar invoice dan kartu "Active" eksekutif kosong;
- gagal menyimpan edit invoice dengan 422 (bundle lama mengirim id JO dari kunci yang sudah berganti nama);
- menyimpan form JO dengan jawaban 200 tanpa mengubah PIC: `picInternal` kini diabaikan.

Jangan menyimpan layar Roles selama swap: container lama menulis `portcalls.*` kembali, dan izin JO
yang diberikan lewat matriks hilang. Kalau terlanjur, simpan ulang matriksnya sesudah swap.

**Rollback B3:**
- Prosedur Rollback umum di bawah ("arahkan kembali ke sha sebelumnya") **tidak berlaku**: image lama
  mengharapkan `port_calls`. `migrate:rollback` juga tidak bisa dijalankan (database privat, image tanpa
  sshd), dan kalaupun bisa, `down()` + `up()` migrasi `100004` memberi semua JO nomor baru.
- Pilihan pertama: fix-forward. Kalau harus mundur:
  1. `az webapp stop -g rg-init-bt-apps -n as-api-agency-bt-apps`
  2. Kosongkan `db_agency`. **Jangan** `pg_restore --clean` ke database yang masih berisi skema B3:
     `--clean` hanya menghapus objek yang ada di dump, jadi `job_orders` dan `document_counters`
     tertinggal dan deploy B3 berikutnya mati di `relation "document_counters" already exists`
     (terbukti 2026-10-29 di database sekali pakai). Salah satu:
     - dari database `postgres`: `DROP DATABASE db_agency WITH (FORCE); CREATE DATABASE db_agency;`
     - atau di dalam `db_agency`: `DROP SCHEMA public CASCADE; CREATE SCHEMA public;`
  3. `pg_restore --no-owner --host <host> --username <admin> --dbname db_agency db_agency-preB3-<…>.dump`
     (plus `GRANT` dari prasyarat 5 kalau perlu). Cek: `port_calls` ada, `job_orders` dan
     `document_counters` tidak ada, migrasi terakhir di tabel `migrations` =
     `2026_10_29_090001_widen_activity_log_subject_id`.
  4. `az webapp config container set -g rg-init-bt-apps -n as-api-agency-bt-apps --container-image-name acrbtapps.azurecr.io/agency-api:<sha-sebelumnya>`
  5. `az webapp start -g rg-init-bt-apps -n as-api-agency-bt-apps`, lalu `GET <SWA>/api/v1/health` harus
     menyebut `"build":"<sha-sebelumnya>"` dan `"status":"ok"`.
  6. Di `agency-web-react`, buka run workflow SPA terakhir yang hijau sebelum B3 (prasyarat 6), lalu
     "Re-run all jobs".
  7. Semua penulisan sesudah dump hilang; beri tahu pengguna. Nomor JO yang sempat terbit sesudah dump
     akan diterbitkan lagi untuk JO lain saat B3 di-deploy ulang (database hasil restore tidak punya
     `document_counters`); tarik kembali nomor yang sudah dikirim ke klien. Branch `production` BE masih
     memuat commit B3, jadi push berikutnya men-deploy B3 lagi. Jangan push sampai perbaikannya siap.

**Sesudah rilis:** di B4, hapus alias `port-calls`, input `portCallId`, dan `JobOrderRouteAliasTest`.

## Rilis 2026-10-29: hotfix login (`activity_log.subject_id`)

Sejak deploy 2026-10-26 setiap login di produksi menjawab 500. `Audit::record()` mencatat user (id
bigint) sebagai subjek, sedangkan `activity_log.subject_id` bertipe `uuid`. PostgreSQL menolaknya
(SQLSTATE 22P02), SQLite tidak. Isi rilis: migrasi `2026_10_29_090001` (kolom jadi `varchar(255)`),
suite `tests/Integration` + job CI `integration` di `postgres:18`, penjaga database demo di
`Tests\TestCase`, dan bump `symfony/mime` ke 8.1.10. Tanpa bump itu `composer audit` gagal sejak
2026-10-28, sehingga tidak ada deploy sama sekali. Kode aplikasi tidak berubah.

1. **Sebelum push:** cek ukuran `activity_log` di produksi
   (`SELECT count(*), pg_size_pretty(pg_total_relation_size('activity_log')) FROM activity_log;`).
   Migrasi menulis ulang seluruh tabel di bawah satu lock eksklusif. Hasil ukur lokal 3,4–5,5 detik
   untuk 300.000 baris (sekitar 1–2 detik per 100 ribu baris); di tier burstable Azure bisa beberapa
   kali lipat. Selama lock berlangsung, setiap simpan data yang diaudit dan layar audit menunggu.
   Hindari jam 02:30 UTC (09:30 WIB), saat `audit:archive` jalan; timezone app = UTC.
2. Push ke `production`. Kedua job `quality.yml` harus hijau. Kalau langkah `composer audit` gagal
   dengan `curl error 28` / exit 100, itu API advisory packagist yang sedang tidak terjangkau, bukan
   advisory. Jalankan ulang workflow.
3. **Sesudah deploy:** `GET /api/v1/health` menyebut sha baru, lalu login sungguhan harus menjawab
   200 dan Audit trail mencatat event `login`. Lakukan ini **sebelum** push apa pun dari B3.
4. Opsional: login yang menjawab 500 antara 2026-10-26 dan hotfix sudah sempat membuat pasangan
   token dan baris sesi yang tidak pernah diterima klien, karena `login()` tidak transaksional
   (REMAINING-WORK baris 62). Owner boleh mengakhirinya di layar Sessions.

**Rollback:** image sebelumnya (`3e9c336`) berjalan normal di kolom yang sudah dilebarkan, dan
`down()` migrasi ini sengaja kosong. Jadi untuk rilis ini cukup mengarahkan App Service kembali ke
sha lama (bagian Rollback di bawah); skema tidak perlu dikembalikan.

## Rilis 2026-10-26: sesi aktif, matriks izin, audit trail

Semua migrasi additive dan jalan dari entrypoint (`users.phone/locale/must_change_password`,
`auth_sessions`, `app_settings`, kolom `ip_address`/`user_agent` + indeks di `activity_log`,
`audit_exports`). Perilaku lama tidak berubah sampai administrator mengubahnya: matriks izin default
sama persis dengan model dua-tim sebelumnya; login lama tetap sah.

- **Scheduler dan queue worker sekarang menyala** (`docker/supervisord.conf`: `schedule:work` dan
  `queue:work`, dua proses PHP kecil tambahan di plan B2). Dipakai untuk `audit:archive` (harian 02:30 UTC = 09:30 WIB)
  dan ekspor audit besar. Tanpa worker, ekspor di atas `agency.audit.sync_export_limit` baris
  tertahan di status `queued` tanpa error. Tetap hanya aman untuk **satu instance**.
- **IP di daftar sesi dan jejak audit** berasal dari `X-Forwarded-For`, jadi `TRUSTED_PROXIES=*`
  (di atas) wajib ada; tanpa itu semua orang tampil dengan alamat proxy.
- Lokasi sesi: alamat privat tampil "Jaringan internal"; alamat publik "Tidak diketahui" kecuali server
  punya database GeoIP lokal (`geoip2/geoip2` belum terpasang + `GEOIP_DATABASE_PATH`). Tidak ada IP
  yang dikirim ke layanan luar.
- Arsip dan ekspor audit ditulis ke disk lampiran (`audit-archive/`, `audit-exports/` di container
  `agency-invoices`). Prasyarat yang sama dengan lampiran invoice: container dan aturan jaringan
  `sabtapps` — **belum ada** (tindakan owner).
- Retensi awal: `AUDIT_RETENTION_DAYS` (365) dan `AUDIT_ADMIN_RETENTION_DAYS` (1095), hanya default; admin
  mengubahnya di halaman Audit trail. `audit:archive` menghapus baris hanya setelah berkas arsipnya ada.
- Sign-in yang sudah ada sebelum rilis dicatat sebagai sesi pada request berikutnya (tidak ada yang
  dikeluarkan). Aturan password baru (min. 10, huruf besar+kecil, angka) hanya berlaku untuk password yang
  dipilih setelah rilis; password buatan admin (buat, ubah, reset, impor) bersifat sementara dan memaksa
  ganti di login berikutnya.
- Login kini tidak peka huruf besar/kecil dan duplikat email dicek tanpa peduli huruf. Data lama bisa saja
  sudah punya dua akun yang beda huruf saja — cek sebelum rilis:
  `SELECT lower(email), count(*) FROM users GROUP BY 1 HAVING count(*) > 1;`

## Impor data invoice (dipensiunkan di B3, 2026-10-29)

`agency:import-sample-data` dan blok `IMPORT_CONFIRM` di `docker/entrypoint.sh` dihapus di B3: perintah itu
menulis ke skema lama (`port_calls`). Data yang sudah diimpor tetap ada. Kalau App Setting `IMPORT_CONFIRM`
masih ada di `as-api-agency-bt-apps`, hapus saja — tidak ada lagi yang membacanya. Penggantinya (importer
pekerjaan berjalan) dijadwalkan di B13.

## Rollback

Tidak ada rollback otomatis: saat gerbang health gagal, migrasi biasanya sudah jalan, dan image
lama di atas skema baru sering lebih buruk. Pengecualian: rilis hotfix 2026-10-29 aman dikembalikan
dengan cara ini saja (lihat bagian rilisnya). Prosedur di bagian ini **tidak berlaku untuk B3**; lihat
"Rollback B3" di bagian Rilis B3. Baca log dulu:

```powershell
az webapp log tail -g rg-init-bt-apps -n as-api-agency-bt-apps
```

Lalu arahkan kembali ke sha sebelumnya:

```powershell
az webapp config container set -g rg-init-bt-apps -n as-api-agency-bt-apps --container-image-name acrbtapps.azurecr.io/agency-api:<sha-sebelumnya>
```

## Test server (docker compose)

Image yang sama dipakai `docker-compose.test.yml` di root suite. Sejak 2026-09-14 container
membutuhkan `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY`, `SEED_USER_PASSWORD` untuk seeding,
dan menjalankan `passport:verify-keys` saat boot.

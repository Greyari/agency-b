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

## Impor data invoice (sekali jalan)

Dua invoice asli PT. AST — `0376/AST.INV/V/2026` (MACDOW 5, proforma, IDR 290.640.220) dan
`0354/AST.INV/V/2026` (TAHA ASSAFA, final, USD 69.539,66) — diimpor dari workbook Excel-nya oleh
`php artisan agency:import-sample-data`. Daftar invoice, sheet, nomor, tipe dan status ada di
`config/agency.php`; isi (klien, kapal, baris) dibaca dari file. Workbook berisi data pribadi
(nama kru, pasien) dan **tidak pernah masuk git**: dibaca dari Blob `agency-invoices/imports/`.

**Deviasi dari D9** (disetujui owner 2026-10-25): impor ini dipicu dari entrypoint container
lewat `IMPORT_CONFIRM`, karena image tidak punya sshd untuk menjalankan perintah manual.

Urutan:

1. **Backup database dulu.** Pastikan backup otomatis `psq-bt-apps` aktif, lalu buat backup
   on-demand sebelum `IMPORT_CONFIRM` diisi.
2. Pastikan prasyarat lampiran di atas sudah ada (container `agency-invoices`, aturan jaringan
   subnet `snet-app-bt-apps`, setting `ATTACHMENT_DISK`/`AZURE_STORAGE_*`).
3. Unggah kedua file dengan nama persis seperti di `config/agency.php` ke
   `agency-invoices/imports/`. Firewall `sabtapps` menolak semua kecuali satu IP: **tambahkan IP
   Anda sementara** di networking storage account saat mengunggah, lalu hapus lagi.
4. Isi App Setting `IMPORT_CONFIRM=import-ast-samples-2026` dan restart app. Entrypoint
   menjalankan impor setelah migrasi, dengan batas waktu 60 detik.
5. Cek log container: `[IMPORT] … lines, total …` per invoice, atau `[IMPORT-ERROR] …`.
   Kegagalan, timeout, maupun nilai `IMPORT_CONFIRM` yang salah **tidak** mematikan container —
   app tetap menyala, jadi baca lognya.
6. **Hapus `IMPORT_CONFIRM`** setelah data masuk. Menjalankan ulang aman (invoice yang sudah ada,
   termasuk yang dihapus Finance, dilewati; klien/kapal yang sudah ada tidak ditimpa), tapi
   tidak ada alasan membiarkannya.
7. File di `imports/` boleh dihapus setelah impor selesai.

Yang diimpor hanya isi file: baris dengan tanggal Excel di awal deskripsi (`[07.04.2026] …`),
cost 0 dan tanpa kategori — Finance yang mengisinya. Status kedua invoice `sent` (aturan owner
"jika ragu, pakai sent"); port call `departed` tanpa ETA/ETD/lokasi. Ekstensi PHP `zip` yang
dibutuhkan pembaca Excel ada di image (`docker-php-ext-install … zip …` di `Dockerfile`).

## Rollback

Tidak ada rollback otomatis: saat gerbang health gagal, migrasi biasanya sudah jalan, dan image
lama di atas skema baru sering lebih buruk. Pengecualian: rilis hotfix 2026-10-29 aman dikembalikan
dengan cara ini saja (lihat bagian rilisnya). Baca log dulu:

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

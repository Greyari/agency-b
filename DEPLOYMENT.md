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
| `DB_PASSWORD` | `agency-db-password` (role `agency_app`, sejak 2026-11-26; bukan lagi `pg-admin-password`) |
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

## Rilis B4–B6: katalog, job sheet, invoice baru

> Pesan galat migrasi `2026_11_03_120001` merujuk ke bagian ini ("See DEPLOYMENT.md, "Rilis B4–B6"").

**Status (2026-11-28):** kode API B4–B6 = commit `4f0c0fd`, sudah ada di `origin/production`. Run deploy-nya
(`43861631207`, 2026-11-16) **gagal di `composer audit`**, jadi produksi masih menjalankan B3 (`ba7c329`) dan
tidak ada yang berubah di database. Pohon kerja kini membawa bump `composer.lock` (Laravel 13.44.1, Symfony
8.1.12–13, phpseclib 3.0.59) yang membersihkan audit, plus perbaikan temuan review akhir. SPA B4–B6 = commit lokal
`ad2a797` di `agency-web-react`, belum di-push. **Push API berikutnya men-deploy B4, B5 dan B6 sekaligus**, termasuk
migrasi destruktif `120001`. Tidak ada jalur "hanya B4" lewat `production`.

**Isi:**
- **B4, katalog layanan.** `service_items` (di bawah kategori yang ada; tipe harga `fixed_unit`,
  `cost_plus_percent`, `ad_hoc`; `default_fee_pct`) dan `service_item_prices` (harga bertanggal, umum atau per
  klien, per mata uang, rentang tidak boleh tumpang tindih). Alias B3 dihapus (`/api/v1/port-calls`, input
  `portCallId`). Kategori pindah ke controller dan tidak bisa dihapus selama dipakai katalog. Klien yang punya harga
  katalog tidak bisa dihapus, dan `MergeClientsCommand` memindahkan harga serta menolak bila dua klien punya harga
  bertumpuk.
- **B5, Job Sheet.** `job_order_items` + `job_order_item_attachments`. Harga adalah **snapshot** saat item
  ditambahkan (dari katalog, di mata uang JO, untuk klien JO); menimpa harga hasil hitung wajib beralasan dan
  tercatat. Master draft otomatis dan "PR request" **dicabut**. Mata uang JO terkunci begitu JO punya item atau invoice,
  dan JO yang punya item tidak bisa dihapus.
- **B6, invoice dibangun ulang di atas item.** Tabel `invoices`, `invoice_lines`, `bank_accounts` baru; invoice lama,
  baris, dan lampiran barisnya **dihapus** (keputusan owner K-32). Daur hidup: `draft` → `sent` (terbit, nomor diambil
  saat terbit) → `paid`; invoice terbit tidak diedit tetapi **direvisi** (versi lama `void`, versi baru nomor sama +
  `-R1`). Over-billing dijaga dengan row lock. Laporan revenue/profit, dashboard, ekspor, PDF per invoice, rekening
  per mata uang, dan profil perusahaan ditulis ulang. Cost, fee, dan profit hanya untuk capability `costs.view`.

**Migrasi** (urut, jalan dari entrypoint):
1. `2026_11_03_100001_create_service_catalog_tables`
2. `2026_11_03_110001_rename_request_capability` (`requests.create` → `jobitems.create` di matriks tersimpan)
3. `2026_11_03_110002_create_job_sheet_tables`
4. `2026_11_03_120001_rebuild_invoice_tables` (**destruktif**, dijaga `INVOICE_REBUILD_ACK`)
5. `2026_11_03_120002_split_invoice_capabilities` (`invoices.manage` tersimpan ikut mengisi `invoices.issue`
   dan `invoices.revise`)

**Capability:** baru `catalog.manage`, `costs.view`, `jobitems.price`, `invoices.issue`, `invoices.revise`,
`settings.billing`; `requests.create` berganti nama jadi `jobitems.create`; label `invoices.manage`,
`invoices.delete`, `attachments.manage` berubah. Default: Admin dan Finance memegang katalog, cost, harga item,
terbit/revisi; Admin, Ops, PR memegang `jobitems.create`; `settings.billing` hanya Admin.

**Endpoint dihapus:** semua route invoice lama (antara lain `convert-to-final`, `next-number`, ubah status bebas,
`invoice-lines/*`, lampiran baris invoice termasuk route publik `…/file`), `POST job-orders/{id}/requests`, dan alias
`port-calls`. **Endpoint baru:** `service-items` (+ `prices`, `price-quote`), `job-orders/{id}`, `job-orders/{id}/items`,
`job-orders/{id}/billing-summary`, `job-order-items/*`, `job-order-item-attachments/*`,
`invoices/{id}/issue|mark-paid|revise|pdf`, `bank-accounts`, `settings/company-profile`.

**Prasyarat:**
1. Commit API (termasuk `composer.lock` dan teks ini) dan SPA `ad2a797` sudah final. Di pohon BE: `composer audit` dan
   `pint --test` exit 0 (langkah pertama `quality.yml`; kalau gagal, tidak ada yang ter-deploy, dan itu persis yang
   terjadi pada run `43861631207`).
2. `RUN_MIGRATIONS` = `1` (cek seperti di Rilis B3, prasyarat 3). Gerbang health hanya `select 1`.
3. Catat untuk rollback: sha API yang sedang jalan (`"build"` di `GET <SWA>/api/v1/health`, harus `ba7c329…`) dan run
   workflow SPA terakhir yang hijau sebelum B4 (SPA `8135f33`, di `agency-web-react`).
4. Waktu rilis di luar jam kerja, bukan 02:30 UTC (09:30 WIB, `audit:archive`). Beri tahu Finance dan Ops dulu: invoice
   lama, **termasuk draft yang sudah berisi baris**, hilang. Penjaga hanya berhenti untuk invoice `sent`/`paid`; draft
   dihapus tanpa peringatan.
5. Titik rollback kedua: point-in-time restore `psq-bt-apps` (retensi 30 hari). Catat waktu UTC tepat sebelum push.
6. Agen tidak boleh membaca password database dari Key Vault. Hitungan baris dan dump dikerjakan owner.

**Urutan** (setiap langkah selesai sebelum langkah berikutnya; push API adalah titik tanpa jalan kembali selain dump):

1. **Hitung baris (owner)**, dari IP kantor yang ada di firewall `psq-bt-apps`, lalu laporkan angkanya. Login `agency_app`
   (password: Key Vault `agency-db-password`) cukup; semuanya hanya membaca.

   ```sql
   SELECT status, count(*) FROM invoices WHERE deleted_at IS NULL GROUP BY status ORDER BY status;
   SELECT count(*) AS invoices_all, count(*) FILTER (WHERE deleted_at IS NULL) AS invoices_live FROM invoices;
   SELECT count(*) AS lines FROM invoice_lines;
   SELECT count(*) AS attachments FROM invoice_line_attachments;
   -- angka yang akan disebut penjaga migrasi ("... N of them are sent or paid")
   SELECT count(*) AS sent_or_paid FROM invoices WHERE deleted_at IS NULL AND status IN ('sent', 'paid');
   -- draft yang berisi pekerjaan (akan hilang tanpa peringatan)
   SELECT count(*) AS drafts_with_lines FROM invoices i
   WHERE i.deleted_at IS NULL AND i.status = 'draft'
     AND EXISTS (SELECT 1 FROM invoice_lines l WHERE l.invoice_id = i.id AND l.deleted_at IS NULL);
   -- nomor tertinggi per tahun, dengan aturan yang sama seperti migrasi (baris terhapus ikut dihitung)
   SELECT substring(invoice_number from '/(\d{4})$') AS year,
          max(substring(invoice_number from '^(\d{1,9})/')::int) AS highest
   FROM invoices
   WHERE invoice_number ~ '^\d{1,9}/AST\.INV/[IVXLC]+/\d{4}$'
   GROUP BY 1 ORDER BY 1;
   SELECT invoice_number, type, status, deleted_at IS NOT NULL AS deleted
   FROM invoices ORDER BY invoice_number DESC LIMIT 5;
   ```

   Simpan `highest` per tahun: langkah 8 membandingkannya dengan penghitung baru. Draft master kosong (satu per JO) ikut
   hilang bersama tabelnya; itu disengaja (K-08).

2. **Pasang pengakuan penghapusan (owner), SEBELUM dump.** Mengubah App Setting me-restart app, jadi urutannya harus
   begini; kalau dibalik, restart jatuh di antara dump dan push dan dump menjadi basi. Container B3 yang berjalan tidak
   membaca setting ini, jadi aman:

   ```powershell
   az webapp config appsettings set -g rg-init-bt-apps -n as-api-agency-bt-apps --settings INVOICE_REBUILD_ACK=delete-old-invoices
   ```

   Tunggu health `ok` dengan sha lama. Tanpa setting ini, selama ada invoice `sent`/`paid`, migrasi berhenti sebelum
   men-drop apa pun, `set -e` mematikan container, dan gerbang health gagal sesudah sekitar 7,5 menit. Tidak ada data
   hilang, tetapi API menjawab error sampai setting dipasang (obat: pasang setting, container restart, migrasi jalan; atau
   arahkan kembali ke image lama).

3. **Dump `db_agency` tepat sebelum push (owner).** Satu-satunya jalur rollback data yang tidak bergantung pada PITR.
   Password lewat environment, jangan di file atau riwayat shell. `pg_dump` klien harus versi 18 atau lebih baru
   (server PostgreSQL 18; klien lebih lama menolak).

   **Login yang dipakai: `agency_app`** (secret `agency-db-password`). Alasannya: role itu pemilik semua tabel `db_agency`
   sehingga bisa membaca semuanya; dump tidak memerlukan hak admin; dan password admin (`pg-admin-password`) memang mau
   dipensiunkan (`docs/db-credential-separation-2026-11-24.md`, Fase 4), jadi jangan dibaca hanya untuk dump. `pgadmin`
   juga bisa (ia anggota `agency_app`), tetapi tidak ada gunanya. Karena dump memakai `--no-owner --no-acl`, siapa yang
   membuatnya tidak masuk ke berkas. `pgadmin` hanya dibutuhkan saat rollback (mengosongkan schema).

   ```bash
   export PGPASSWORD='<isi agency-db-password>'
   export PGSSLMODE=require
   pg_dump --format=custom --no-owner --no-acl --host psq-bt-apps.postgres.database.azure.com \
           --username agency_app --dbname db_agency --file db_agency-preB4B6-<YYYYMMDD-HHMM>.dump
   pg_restore --list db_agency-preB4B6-<YYYYMMDD-HHMM>.dump | head      # dump bisa dibaca
   sha256sum db_agency-preB4B6-<YYYYMMDD-HHMM>.dump
   unset PGPASSWORD
   ```

   (PowerShell: `$env:PGPASSWORD = '…'` lalu `Remove-Item Env:PGPASSWORD`.) Catat juga waktu UTC dump ini; itu titik PITR.

4. **Push API `production`.** `deploy.yml`: `quality.yml` (audit, Pint, SQLite, job PostgreSQL), build, swap, gerbang
   health. Selama swap (beberapa menit) lihat "Akibat selama jendela deploy".

5. **Cek API sebelum SPA** (login sebagai owner; untuk request terautentikasi pakai token dari login SPA lama atau
   klien API). Kalau satu saja gagal, jangan push SPA; fix-forward atau Rollback B4–B6.
   - `GET /api/v1/health` menyebut sha baru.
   - Log container (`az webapp log tail`) menunjukkan lima migrasi `2026_11_03_*` `DONE`; atau
     `SELECT migration FROM migrations WHERE migration LIKE '2026_11_03_%' ORDER BY id;` mengembalikan tepat lima baris
     (`100001`, `110001`, `110002`, `120001`, `120002`).
   - Baris audit `invoices.rebuilt` ada (ditulis hanya bila ada invoice yang dihapus) dengan jumlah yang sama seperti
     langkah 1:
     `SELECT created_at, properties::text FROM activity_log WHERE event = 'invoices.rebuilt' ORDER BY id DESC LIMIT 1;`
     (juga tampil di layar Audit trail, modul admin).
   - `GET /api/v1/invoices` menjawab 200 dengan `data` kosong; `GET /api/v1/service-items` 200;
     `GET /api/v1/job-orders?status=ongoing` 200 tanpa kunci `invoices` di barisnya.
   - Nol baris `SQLSTATE` atau `ERROR` di log sejak deploy (`az webapp log tail`, atau Log Analytics `log-bt-apps`:
     hitung saja, jangan dump isinya).

6. **Push SPA `production`** (`ad2a797`), lalu minta pengguna **reload** (pola keputusan B3 Q5).

7. **Setup oleh Admin** di Settings → Billing: profil perusahaan (nama wajib; penerbitan menolak nama kosong) dan satu
   rekening aktif **default** per mata uang yang akan dipakai (USD, SGD, IDR). Tanpa rekening default aktif untuk mata
   uang sebuah invoice, penerbitan ditolak 422 dan tidak membakar nomor. Admin juga mengisi katalog (Reference data →
   Service catalog) dan memberi Finance capability yang perlu di layar Roles bila matriks produksi sudah pernah diubah.

8. **Cek penghitung nomor invoice sebelum invoice pertama terbit (owner).** Migrasi menanam `document_counters`
   (`scope = 'invoice'`) dari nomor lama tertinggi per tahun. Bandingkan dengan `highest` dari langkah 1:

   ```sql
   SELECT scope, year, last FROM document_counters WHERE scope = 'invoice' ORDER BY year;
   ```

   `last` per tahun harus sama dengan `highest`; invoice berikutnya bernomor `last + 1`. Kalau tidak ada baris untuk
   suatu tahun (tak ada nomor lama yang cocok pola), nomor pertama tahun itu adalah `0001`.

   **Keputusan owner:** default = lanjut dari nomor lama tertinggi (produksi: `0376` → `0377`). Kalau buku AST sudah
   di nomor lain (sampel Agustus dan September memakai `0035` dan `0063`), sebutkan angkanya. Untuk memasangnya
   (bekerja juga bila baris belum ada; tidak pernah menurunkan nilai; tahun = tahun tanggal invoice, WIB):

   ```sql
   INSERT INTO document_counters (scope, year, last, created_at, updated_at)
   VALUES ('invoice', 2026, <nomor terakhir yang sudah keluar>, now(), now())
   ON CONFLICT (scope, year) DO UPDATE
     SET last = GREATEST(document_counters.last, EXCLUDED.last), updated_at = now();
   ```

   Penghitung per tahun: invoice bertanggal 2027 memakai baris `year = 2027` yang dimulai dari 0, jadi nomor pertama 2027
   adalah `0001` kecuali baris itu dipasang juga.

9. **Uji tanpa membakar nomor.** Buat draft dari satu JO, unduh PDF-nya (bertanda `DRAFT`, "Not issued"), lalu hapus
   draft itu. **Jangan menerbitkan invoice uji di produksi:** setiap terbit memakai satu nomor nyata dan nomor
   tidak pernah ditarik kembali; revisi pun mempertahankan nomornya.

10. **Bersihkan (owner):** hapus pengakuan, sesudah semua cek di atas lolos (menghapus setting me-restart app lagi).

    ```powershell
    az webapp config appsettings delete -g rg-init-bt-apps -n as-api-agency-bt-apps --setting-names INVOICE_REBUILD_ACK
    ```

    Test server (`docker-compose.test.yml`): database di sana yang berisi invoice `sent`/`paid` butuh setting yang sama
    sebelum image baru dijalankan.

**Akibat selama jendela deploy (SPA lama = B3 terhadap API baru):** tidak pernah penulisan diam-diam yang salah;
yang terjadi 404/422.
- Daftar dan ekspor invoice, layar laporan, dan kartu dashboard bisa menjawab error atau kosong sampai reload
  (bentuk jawaban laporan berubah: nilai uang kini string dua desimal).
- Menyimpan, menghapus, atau mengubah status invoice dari layar lama gagal (route lama hilang; `status`,
  `invoiceNumber`, dan `currency` kini ditolak 422 `prohibited`).
- Tombol PR request gagal 404 (route dicabut). Board memuat JO tanpa chip invoice (`invoices` tidak ada lagi di
  barisnya); tidak crash.
- Selama swap, container B3 yang masih melayani mencari tabel invoice lama dan gagal di tabel baru; ia tidak menulis baris
  berbentuk lama.
- **Jangan menyimpan layar Roles selama swap.** Container lama menulis seluruh matriks kembali tanpa
  `invoices.issue`, `invoices.revise`, `jobitems.*`, `catalog.manage`, `costs.view`, dan `settings.billing`, sehingga
  izin yang diberikan lewat matriks (termasuk hasil migrasi `120002`) hilang dan kembali ke default. Kalau terlanjur,
  simpan ulang matriksnya setelah swap.

**Rollback B4–B6:**
- Prosedur "Rollback" umum di bawah dan "Rollback B3" **tidak berlaku**. `migrate:rollback` juga bukan jalan kembali
  (database privat, image tanpa sshd; `down()` migrasi `120001` hanya membuat ulang tabel lama yang **kosong**).
- Pilihan pertama: fix-forward. Kalau harus mundur, **urutannya penting** (image lama terhadap skema baru menjawab 500;
  restore tanpa mengosongkan database meninggalkan tabel yang tidak ada di dump):
  1. **Hentikan app:** `az webapp stop -g rg-init-bt-apps -n as-api-agency-bt-apps`
  2. **Kosongkan schema `public` sebagai `pgadmin`**, terhubung ke `db_agency` (bukan `postgres`). Jangan
     `pg_restore --clean`: ia hanya menghapus objek yang ada di dump, jadi `service_items`, `service_item_prices`,
     `job_order_items`, `job_order_item_attachments`, dan `bank_accounts` tertinggal dan deploy berikutnya mati di
     `relation "service_items" already exists`. Jangan pula `DROP DATABASE`: itu membuka lagi `CONNECT` untuk `PUBLIC`
     dan menghapus hak `agency_app`.

     ```sql
     -- cek dulu: pgadmin pemilik database; schema public milik pg_database_owner atau pgadmin
     SELECT pg_get_userbyid(datdba) AS db_owner FROM pg_database WHERE datname = 'db_agency';
     SELECT pg_get_userbyid(nspowner) AS schema_owner FROM pg_namespace WHERE nspname = 'public';

     BEGIN;
     SET LOCAL lock_timeout = '10s';       -- gagal keras bila ada sesi lain (mis. pgAdmin 4) yang masih memegang tabel
     DROP SCHEMA public CASCADE;
     CREATE SCHEMA public;
     GRANT USAGE, CREATE ON SCHEMA public TO agency_app;
     COMMIT;
     ```

     Hak tingkat database `agency_app` (`CONNECT`, `TEMPORARY`) tidak tersentuh karena menempel pada database, bukan
     schema. Semua perintah ini hanya butuh pemilik database; tidak ada yang butuh superuser. Kalau `DROP SCHEMA`
     ditolak, alternatifnya (belum dicoba): sebagai `agency_app`, hapus setiap tabel `public` satu per satu
     (`DROP TABLE … CASCADE` lewat blok `DO` atas `pg_tables`); schema dan hak tidak tersentuh.
  3. **Restore dengan kepemilikan `agency_app`.** Jangan restore sebagai `pgadmin` tanpa `--role`: semua tabel menjadi
     milik `pgadmin`, image B3 menjawab "permission denied for table users", dan deploy B4–B6 berikutnya mati di
     `must be owner of table …` (juga melanggar invarian yang dicek `infra/db/verify-app-role.sql`).

     ```bash
     export PGPASSWORD='<password pgadmin>'; export PGSSLMODE=require
     pg_restore --no-owner --no-acl --role=agency_app --single-transaction --exit-on-error \
                --host psq-bt-apps.postgres.database.azure.com --username pgadmin --dbname db_agency \
                db_agency-preB4B6-<…>.dump
     ```

     Atau langsung sebagai `agency_app` (`--username agency_app`, tanpa `--role`): tabelnya otomatis miliknya, dan
     `agency_app` sudah punya `CREATE` pada schema. Yang kedua mengandalkan satu asumsi lebih sedikit.
  4. **Verifikasi sebagai `agency_app`:**
     `psql -X -v ON_ERROR_STOP=1 --host psq-bt-apps.postgres.database.azure.com --username agency_app --dbname db_agency -f D:\INIT-ASL\infra\db\verify-app-role.sql`
     (`tables_visible` = `tables_owned`; DDL dan DML probe berhasil dan dibatalkan), lalu:

     ```sql
     SELECT migration FROM migrations ORDER BY id DESC LIMIT 1;   -- 2026_10_29_100005_add_pics_currency_and_actual_times
     SELECT to_regclass('public.service_items') IS NULL AS no_catalog, to_regclass('public.bank_accounts') IS NULL AS no_bank;
     SELECT count(*) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'invoices' AND column_name = 'total';  -- 1
     ```
  5. **Baru sekarang** arahkan container ke image lama dan nyalakan:
     `az webapp config container set -g rg-init-bt-apps -n as-api-agency-bt-apps --container-image-name acrbtapps.azurecr.io/agency-api:<sha-sebelumnya>`,
     lalu `az webapp start -g rg-init-bt-apps -n as-api-agency-bt-apps`; `GET <SWA>/api/v1/health` harus
     `"build":"<sha-sebelumnya>"` dan `"status":"ok"`.
  6. **SPA kembali:** di `agency-web-react`, buka run workflow SPA terakhir yang hijau sebelum B4 (prasyarat 3), lalu
     "Re-run all jobs".
  7. **Akibatnya, beri tahu pengguna:**
     - Semua penulisan sesudah dump hilang (JO, item, invoice, pengguna, sesi).
     - Nomor invoice yang sempat terbit sesudah dump akan terbit lagi untuk invoice lain saat B4–B6 di-deploy ulang
       (dump tidak memuat penghitung `invoice`; migrasi menanamnya dari nomor lama). Tarik kembali nomor yang sudah
       dikirim ke klien. Nomor JO yang terbit sesudah dump juga terbit lagi (penghitung kembali ke nilai dump).
     - Branch `production` masih memuat `4f0c0fd`, jadi push berikutnya men-deploy B4–B6 lagi, dan karena dump
       memuat invoice `sent`/`paid`, **`INVOICE_REBUILD_ACK` harus dipasang lagi** sebelum itu (langkah 10 sudah
       menghapusnya). Jangan push sampai perbaikannya siap.
- **Jalur kedua: PITR.** Kalau dump rusak atau tak terbaca: `az postgres flexible-server restore` dari `psq-bt-apps`
  ke server baru pada waktu UTC sebelum push, tambahkan aturan firewall untuk IP kantor di server baru, `pg_dump`
  `db_agency` dari sana (login `pgadmin` server baru), lalu lanjut dari langkah 2 di atas terhadap produksi. Hapus
  server sementara sesudahnya (kunci `lock-psq-bt-apps` hanya menempel pada server aslinya).

**Sesudah rilis:** alias `port-calls` dan `portCallId` sudah hilang di rilis ini (rencana B3). Catatan lanjutan yang tidak
menghalangi rilis ada di `Agency/docs/plan/REMAINING-WORK.md` (baris 73 dan seterusnya).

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
   **Basi sejak 2026-11-26:** app kini login sebagai `agency_app`, pemilik semua tabel `db_agency`. Restore harus
   memakai `--role=agency_app` (atau login `agency_app`), bukan `GRANT` sesudahnya, dan jangan pernah
   `REASSIGN OWNED BY pgadmin`. Ikuti langkah di *Rollback B4–B6* (di atas) untuk urutan yang benar.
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

**Sesudah rilis:** di B4, hapus alias `port-calls`, input `portCallId`, dan `JobOrderRouteAliasTest` (dilakukan di B4, belum ter-deploy).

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
dengan cara ini saja (lihat bagian rilisnya). Prosedur di bagian ini **tidak berlaku untuk B3 maupun B4–B6**; lihat
"Rollback B3" di Rilis B3 dan "Rollback B4–B6" di Rilis B4–B6. Baca log dulu:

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

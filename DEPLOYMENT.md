# Deployment — Agency API

Target: **Azure App Service** `as-api-agency-bt-apps` (Linux, container), dijangkau lewat Static
Web App `swa-agency-bt-apps` — `https://ashy-river-0ddc1fa00.5.azurestaticapps.net`. Resource
dibuat 2026-09-14 dengan `D:\INIT-ASL\infra\az\provision-crewing-agency.ps1`; identitas dan ID
ada di `D:\INIT-ASL\.claude\azure-session-handoff.md` §0.

## Alur CI/CD

Push ke `production` menjalankan `.github/workflows/deploy.yml`:

1. **Quality** (`quality.yml`): `composer audit`, Pint, PHPUnit. Gagal di sini = tidak ada deploy.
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

Akun operator (`admin@agency.local`, `ops@`, `finance@`, `pr@`) dibuat oleh `AgencySeeder`:

1. Tambahkan `RUN_SEED=1` hanya untuk boot pertama.
2. Setelah akun ada, hapus setting itu. Seeder create-only, jadi menyala ulang tidak mereset
   password — tapi tidak ada alasan membiarkannya.
3. Password awal ada di Key Vault (`agency-seed-user-password`); ganti lewat aplikasi segera
   setelah login pertama.

## Data demo

Untuk walkthrough, bukan data asli. **Tidak** dipanggil `DatabaseSeeder` maupun entrypoint;
hanya lewat perintah manual:

```bash
php artisan agency:seed-demo            # 3 port call dari sample-invoice + akun pr@ bila belum ada
php artisan agency:purge-demo --dry-run # lihat apa yang akan dihapus
php artisan agency:purge-demo           # hapus permanen sebelum go-live
```

- Di `APP_ENV=production` keduanya menolak tanpa `--force`, lalu tetap minta konfirmasi `yes`.
- Idempotent: job yang sudah ada dilewati. Penanda: `created_by = demo-seed`; nomor invoice
  berawalan `DEMO-`, jadi tidak bentrok dengan penomoran AST.INV asli.
- `agency:purge-demo` menghapus port call demo beserta semua yang menempel padanya (invoice,
  line, lampiran + filenya, follow-up, activity log), termasuk yang ditambahkan selama demo.
  Client/vessel demo yang sudah dipakai data asli dibiarkan dan dilaporkan. Kategori dan akun
  user tidak disentuh.
- Akun `pr@agency.local` yang dibuat `agency:seed-demo` mendapat password acak yang hanya
  dicetak sekali di output perintah.

## Rollback

Tidak ada rollback otomatis: saat gerbang health gagal, migrasi biasanya sudah jalan, dan image
lama di atas skema baru sering lebih buruk. Baca log dulu:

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

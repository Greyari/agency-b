<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * ============================================================================
 * Class AgencySeeder
 * ============================================================================
 * Deskripsi: Membuat akun pengguna awal agensi secara aman tanpa kata sandi
 * hardcoded di git, dengan pemisahan perilaku antara lingkungan produksi
 * (satu admin dari `SEED_ADMIN_EMAIL`) dan pengembangan/pengujian lokal.
 *
 * ALUR KERJA (SEEDER FLOW):
 * 1. Validasi keberadaan `SEED_USER_PASSWORD` dari environment; gagalkan keras
 *    bila kosong atau tidak disetel.
 * 2. Tentukan daftar akun target berdasarkan environment (`production` vs lokal).
 * 3. Buat akun hanya jika email belum ada (`firstOrCreate`) agar kata sandi
 *    operator yang sudah diubah tidak tertimpa saat seeding ulang.
 * ============================================================================
 */
class AgencySeeder extends Seeder
{
    // ========================================================================
    // 1. EKSEKUSI SEEDER
    // ========================================================================

    /**
     * Membuat akun operator atau administrator awal sesuai environment.
     *
     * @throws RuntimeException Jika `SEED_USER_PASSWORD` atau `SEED_ADMIN_EMAIL` (di produksi) tidak disetel.
     */
    public function run(): void
    {
        // [Tahap 1] Ambil dan validasi kata sandi awal tanpa nilai fallback hardcoded
        $password = env('SEED_USER_PASSWORD');

        if (! is_string($password) || $password === '') {
            throw new RuntimeException(
                'SEED_USER_PASSWORD is not set. AgencySeeder refuses to create operator accounts '
                .'with a built-in password. Set it in the environment (an app setting on Azure, '
                .'.env locally) and run db:seed again.'
            );
        }

        // [Tahap 2] Buat akun secara idempoten (tidak menimpa akun yang sudah ada)
        foreach ($this->accounts() as [$email, $name, $role]) {
            User::firstOrCreate(
                ['email' => $email],
                ['name' => $name, 'role' => $role, 'password' => $password, 'is_active' => true],
            );
        }
    }

    // ========================================================================
    // 2. RESOLUSI DAFTAR AKUN TARGET
    // ========================================================================

    /**
     * Mengembalikan daftar akun awal: satu admin di produksi (`SEED_ADMIN_EMAIL`),
     * atau satu set akun per tim untuk pengembangan dan pengujian lokal.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function accounts(): array
    {
        // [Tahap 1] Mode produksi hanya membuat satu akun Admin dari environment
        if (app()->isProduction()) {
            $email = env('SEED_ADMIN_EMAIL');

            if (! is_string($email) || $email === '') {
                throw new RuntimeException(
                    'SEED_ADMIN_EMAIL is not set. In production AgencySeeder creates one administrator '
                    .'account at that address; set it as an app setting and run db:seed again.'
                );
            }

            return [[$email, 'Agency Administrator', 'Admin']];
        }

        // [Tahap 2] Mode non-produksi menyediakan akun contoh untuk setiap peran
        return [
            ['admin@agency.local', 'Agency Administrator', 'Admin'],
            ['ops@agency.local', 'Agency Ops (Ships & Marketing)', 'Ops'],
            ['finance@agency.local', 'Agency Finance (Invoicing)', 'Finance'],
            ['pr@agency.local', 'Agency PR (Public Relations)', 'PR'],
        ];
    }
}

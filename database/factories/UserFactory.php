<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * Class UserFactory
 * ============================================================================
 * Deskripsi: Factory Eloquent untuk menghasilkan model `User` pada pengujian
 * otomatis dengan kata sandi ter-hash sekali per proses.
 *
 * ALUR KERJA (FACTORY FLOW):
 * 1. Definisikan atribut standar pengguna aktif (`name`, `email`, `password`).
 * 2. Sediakan state helper `unverified()` untuk skenario email belum terverifikasi.
 * ============================================================================
 *
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    // ========================================================================
    // 1. KONFIGURASI CACHE KATA SANDI
    // ========================================================================

    /**
     * Kata sandi bawaan yang di-cache selama siklus factory.
     */
    protected static ?string $password;

    // ========================================================================
    // 2. DEFINISI & STATE FACTORY
    // ========================================================================

    /**
     * Mendefinisikan state atribut bawaan model `User`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // [Tahap 1] Bangkitkan identitas acak dengan hash kata sandi ter-cache
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Menandai alamat email pengguna sebagai belum terverifikasi.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}

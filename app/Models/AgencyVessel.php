<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * ============================================================================
 * Class AgencyVessel
 * ============================================================================
 * Deskripsi: Model Eloquent untuk registri kapal eksternal yang berkunjung
 *            (dikelola lokal di Agency berdasarkan keputusan owner).
 *
 * FITUR ARSITEKTUR:
 * 1. Mewarisi `BaseModel` (Primary Key UUID v7).
 * 2. Menggunakan `SoftDeletes` agar riwayat kapal pada job order historis terjaga.
 * 3. `parseNumericGrt()` mengekstrak angka GRT terstruktur untuk rumus tarif maritim.
 * ============================================================================
 */
class AgencyVessel extends BaseModel
{
    use SoftDeletes;

    // ============================================================================
    // 1. KONFIGURASI ATRIBUT, CASTING & PARSER GRT (ATTRIBUTES & CASTS)
    // ============================================================================

    /** Jenis perdagangan pelayaran yang valid untuk tabel tarif BP Batam. */
    public const TRADE_TYPES = ['foreign', 'domestic'];

    /** @var list<string> */
    protected $fillable = [
        'name', 'flag', 'grt', 'grt_numeric', 'loa_meters', 'trade_type', 'ex_vessel_name', 'default_client_id', 'is_active',
    ];

    /**
     * Perusahaan default (`Bill To`) yang ditautkan ke kapal ini (Option B).
     *
     * @return BelongsTo<Client, $this>
     */
    public function defaultClient(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'default_client_id')->withTrashed();
    }

    /**
     * Daftar kunjungan kapal (job order) di mana kapal ini menjadi kapal utama.
     *
     * @return HasMany<JobOrder, $this>
     */
    public function jobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class, 'agency_vessel_id');
    }

    /**
     * Daftar kunjungan kapal di mana kapal ini bertindak sebagai tongkang kedua (tug + barge).
     *
     * @return HasMany<JobOrder, $this>
     */
    public function secondaryJobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class, 'secondary_vessel_id');
    }

    /**
     * Konversi tipe data atribut otomatis.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'grt_numeric' => 'decimal:2',
            'loa_meters' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Mengonversi string teks GRT (mis. `"4,956"`, `"295 GT"`) menjadi desimal 2 digit
     * untuk keperluan perhitungan tarif otomatis, atau `null` bila bukan angka murni.
     *
     * @param  string|null  $grt  Nilai string GRT
     * @return string|null String desimal `BigDecimal` skala 2 atau `null`
     */
    public static function parseNumericGrt(?string $grt): ?string
    {
        if ($grt === null) {
            return null;
        }

        if (! preg_match('/^\s*([0-9][0-9,]*(?:\.[0-9]+)?)\s*(?:GT|GRT|GR)?\s*$/i', $grt, $matches)) {
            return null;
        }

        $normalized = str_replace(',', '', $matches[1]);

        return (string) BigDecimal::of($normalized)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * Mengembalikan nilai GR (Gross Ton) numerik efektif kapal: memprioritaskan
     * kolom `grt_numeric`, lalu jatuh balik mem-parsing string `grt` (termasuk format
     * penjumlahan tug+barge seperti `"253 + 2834"`).
     *
     * @return string|null String desimal `BigDecimal` skala 2 atau `null`
     */
    public function effectiveGrtNumeric(): ?string
    {
        if ($this->grt_numeric !== null) {
            return (string) $this->grt_numeric;
        }

        $parsed = self::parseNumericGrt($this->grt);
        if ($parsed !== null) {
            return $parsed;
        }

        if ($this->grt !== null && str_contains($this->grt, '+')) {
            $parts = explode('+', $this->grt);
            $sum = BigDecimal::zero();
            $found = 0;

            foreach ($parts as $part) {
                $val = self::parseNumericGrt($part);
                if ($val === null) {
                    return null;
                }
                $sum = $sum->plus($val);
                $found++;
            }

            if ($found > 0) {
                return (string) $sum->toScale(2, RoundingMode::HalfUp);
            }
        }

        return null;
    }
}

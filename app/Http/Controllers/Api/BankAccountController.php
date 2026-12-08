<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Invoice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class BankAccountController
 * ============================================================================
 * Deskripsi: Pengelola rekening bank tujuan pembayaran invoice (spec §4.4).
 *            Semua role terautentikasi dapat membaca daftarnya; operasi tulis
 *            memerlukan kapabilitas `settings.billing`. Maksimal satu rekening
 *            default aktif per mata uang (dijaga oleh lock transaksi & partial unique index).
 *
 * ALUR KERJA (REQUEST FLOW):
 * 1. `index()`   : Mengembalikan daftar rekening dengan `invoices_count` (filter `currency` & `activeOnly`).
 * 2. `store()`   : Validasi camelCase, cek konsistensi default-aktif, lalu simpan via `write()`.
 * 3. `update()`  : Pembaruan parsial (mata uang `prohibited` setelah dibuat) via `write()`.
 * 4. `destroy()` : Hanya menghapus rekening yang belum pernah dipakai di invoice mana pun.
 * 5. `write()`   : Mengunci baris rekening mata uang yang sama berurutan ID, mempromosikan
 *                  rekening aktif pertama sebagai default, dan menangani race unique index (422).
 * ============================================================================
 */
class BankAccountController extends Controller
{
    // ============================================================================
    // 1. KONSTANTA VALIDASI & PESAN KONKURENSI (CONSTANTS)
    // ============================================================================

    /** PostgreSQL menolak byte NUL dan UTF-8 rusak pada kolom teks. */
    private const CLEAN_TEXT = 'regex:/^[^\x00]*$/u';

    /** Pesan 422 ketika dua request bersamaan menetapkan rekening default pada mata uang yang sama. */
    private const RACE = 'Another default was set at the same moment; try again.';

    // ============================================================================
    // 2. ENDPOINT DAFTAR & CRUD REKENING (HTTP HANDLERS)
    // ============================================================================

    /**
     * Menampilkan daftar seluruh rekening bank (tanpa paginasi) dengan filter opsional.
     *
     * @param  Request  $request  Query parameter (`currency`, `activeOnly`)
     * @return JsonResponse Respons JSON `{ data: [...] }`
     */
    public function index(Request $request): JsonResponse
    {
        // A browser sends true and false as words; the boolean rule accepts only 1 and 0.
        $word = $request->query('activeOnly');

        if (is_string($word) && in_array(strtolower($word), ['true', 'false'], true)) {
            $request->merge(['activeOnly' => strtolower($word) === 'true']);
        }

        $filters = $request->validate([
            'currency' => ['nullable', Rule::in(Invoice::CURRENCIES)],
            'activeOnly' => ['nullable', 'boolean'],
        ]);

        $accounts = BankAccount::query()
            ->withCount('invoices')
            ->when($filters['currency'] ?? null, fn ($query, $currency) => $query->where('currency', $currency))
            ->when($request->boolean('activeOnly'), fn ($query) => $query->where('is_active', true))
            ->orderBy('currency')->orderByDesc('is_default')->orderBy('bank_name')->orderBy('id')
            ->get();

        return response()->json(['data' => $accounts]);
    }

    /**
     * Menyimpan rekening bank baru.
     *
     * @param  Request  $request  Payload camelCase rekening baru
     * @return JsonResponse Respons JSON `{ data: ... }` (201 Created)
     */
    public function store(Request $request): JsonResponse
    {
        // [Tahap 1] Validasi payload camelCase dari klien
        $data = $request->validate([
            'currency' => ['required', Rule::in(Invoice::CURRENCIES)],
            'bankName' => ['required', 'string', 'max:255', self::CLEAN_TEXT],
            'accountName' => ['required', 'string', 'max:255', self::CLEAN_TEXT],
            'accountNumber' => ['required', 'string', 'max:64', self::CLEAN_TEXT],
            'swiftCode' => ['nullable', 'string', 'max:34', self::CLEAN_TEXT],
            'branch' => ['nullable', 'string', 'max:255', self::CLEAN_TEXT],
            'location' => ['nullable', 'string', 'max:120', self::CLEAN_TEXT],
            'isDefault' => ['nullable', 'boolean'],
            'isActive' => ['nullable', 'boolean'],
        ]);

        // [Tahap 2] Bangun model dan tolak kombinasi default + non-aktif
        $account = new BankAccount([
            'currency' => $data['currency'],
            'bank_name' => $data['bankName'],
            'account_name' => $data['accountName'],
            'account_number' => $data['accountNumber'],
            'swift_code' => $data['swiftCode'] ?? null,
            'branch' => $data['branch'] ?? null,
            'location' => filled($data['location'] ?? null) ? trim((string) $data['location']) : 'Indonesia',
            'is_default' => (bool) ($data['isDefault'] ?? false),
            'is_active' => (bool) ($data['isActive'] ?? true),
        ]);

        $this->assertDefaultIsActive($account);

        // [Tahap 3] Simpan secara atomik dan kembalikan 201 Created
        return response()->json(['data' => $this->write($account)], 201);
    }

    /**
     * Memperbarui rekening bank secara parsial (mata uang tidak dapat diubah).
     *
     * @param  Request  $request  Payload pembaruan camelCase
     * @param  BankAccount  $bankAccount  Model rekening target
     * @return JsonResponse Respons JSON `{ data: ... }`
     */
    public function update(Request $request, BankAccount $bankAccount): JsonResponse
    {
        // [Tahap 1] Validasi parsial sesuai kunci yang dikirim pada payload
        $input = $request->all();
        $sent = fn (string $key) => array_key_exists($key, $input);

        $data = $request->validate([
            'currency' => ['prohibited'],
            'bankName' => [...($sent('bankName') ? ['required'] : ['sometimes']), 'string', 'max:255', self::CLEAN_TEXT],
            'accountName' => [...($sent('accountName') ? ['required'] : ['sometimes']), 'string', 'max:255', self::CLEAN_TEXT],
            'accountNumber' => [...($sent('accountNumber') ? ['required'] : ['sometimes']), 'string', 'max:64', self::CLEAN_TEXT],
            'swiftCode' => ['sometimes', 'nullable', 'string', 'max:34', self::CLEAN_TEXT],
            'branch' => ['sometimes', 'nullable', 'string', 'max:255', self::CLEAN_TEXT],
            'location' => ['sometimes', 'nullable', 'string', 'max:120', self::CLEAN_TEXT],
            'isDefault' => [...($sent('isDefault') ? ['required'] : ['sometimes']), 'boolean'],
            'isActive' => [...($sent('isActive') ? ['required'] : ['sometimes']), 'boolean'],
        ]);

        // [Tahap 2] Terapkan perubahan ke atribut model dan validasi konsistensi default-aktif
        $columns = [
            'bankName' => 'bank_name', 'accountName' => 'account_name', 'accountNumber' => 'account_number',
            'swiftCode' => 'swift_code', 'branch' => 'branch', 'location' => 'location',
            'isDefault' => 'is_default', 'isActive' => 'is_active',
        ];

        foreach ($columns as $key => $column) {
            if (array_key_exists($key, $data)) {
                $bankAccount->{$column} = match (true) {
                    in_array($column, ['is_default', 'is_active'], true) => (bool) $data[$key],
                    $column === 'location' => filled($data[$key]) ? trim((string) $data[$key]) : 'Indonesia',
                    default => $data[$key],
                };
            }
        }

        $this->assertDefaultIsActive($bankAccount, array_key_exists('isDefault', $data) && (bool) $data['isDefault']);

        // [Tahap 3] Simpan secara atomik bersama rotasi flag default
        return response()->json(['data' => $this->write($bankAccount)]);
    }

    /**
     * Menghapus rekening bank bila belum terhubung ke invoice mana pun.
     *
     * @param  BankAccount  $bankAccount  Model rekening target
     * @return Response 204 No Content
     *
     * @throws ValidationException Jika rekening sudah digunakan pada invoice
     */
    public function destroy(BankAccount $bankAccount): Response
    {
        if ($bankAccount->invoices()->exists()) {
            throw ValidationException::withMessages(['bankAccount' => ['This account is on an invoice; deactivate it instead.']]);
        }

        $bankAccount->delete();

        return response()->noContent();
    }

    // ============================================================================
    // 3. HELPER VALIDASI DEFAULT & TRANSAKSI KONKURENSI (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memastikan permintaan tidak menandai rekening non-aktif sebagai default sekaligus.
     *
     * @param  BankAccount  $account  Model rekening
     * @param  bool  $defaultAsked  Apakah pemanggil secara eksplisit meminta `isDefault = true`
     *
     * @throws ValidationException Jika `is_default` true sementara `is_active` false
     */
    private function assertDefaultIsActive(BankAccount $account, bool $defaultAsked = true): void
    {
        if ($defaultAsked && $account->is_default && ! $account->is_active) {
            throw ValidationException::withMessages(['isDefault' => ['An inactive account cannot be the default.']]);
        }
    }

    /**
     * Menyimpan rekening dalam transaksi dengan mengunci seluruh rekening mata uang yang sama
     * secara berurutan ID (D49). Penangkapan `UniqueConstraintViolationException` berada di luar
     * transaksi agar aman di PostgreSQL (menghindari status 25P02 aborted transaction).
     *
     * @param  BankAccount  $account  Model rekening yang akan dibuat/diperbarui
     * @return BankAccount Model tersimpan lengkap dengan `invoices_count`
     *
     * @throws ValidationException Jika terjadi race condition pada partial unique index
     */
    private function write(BankAccount $account): BankAccount
    {
        try {
            DB::transaction(function () use ($account) {
                $others = BankAccount::where('currency', $account->currency)->orderBy('id')->lockForUpdate()->get()
                    ->reject(fn (BankAccount $peer) => $peer->id === $account->id);

                if (! $account->is_active) {
                    $account->is_default = false;
                } elseif (! $account->exists && $others->where('is_active', true)->isEmpty()) {
                    $account->is_default = true;
                }

                if ($account->is_default) {
                    // One by one, so each unset is on the trail. Before the save: the unique index is checked at once.
                    $others->where('is_default', true)->each->update(['is_default' => false]);
                }

                $account->save();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['isDefault' => [self::RACE]]);
        }

        return $account->loadCount('invoices');
    }
}

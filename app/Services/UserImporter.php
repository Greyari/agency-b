<?php

namespace App\Services;

use App\Models\User;
use App\Support\Audit;
use App\Support\TemporaryPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * Class UserImporter
 * ============================================================================
 * Deskripsi: Layanan impor massal akun operator dari spreadsheet (`name`, `email`,
 *            `role`, dan opsional `phone`). Mendukung mode pratinjau (`dryRun`)
 *            dan pembuatan transaksi atomik dengan password sementara unik.
 *
 * ALUR KERJA (SPREADSHEET IMPORT FLOW):
 * 1. `splitHeader()` : Mencocokkan kolom header secara fleksibel via alias dan
 *                      membatasi maksimal `UserAdmin::MAX_ROWS` (500 baris).
 * 2. Validasi baris  : Memvalidasi format field, menolak email yang sudah ada
 *                      di database, dan menolak email duplikat di dalam file.
 * 3. `create()`      : Jika bukan `dryRun`, membuat seluruh akun valid dalam satu
 *                      transaksi dengan `must_change_password = true`, mengembalikan
 *                      `temporaryPassword` satu kali kepada admin, dan mencatat audit.
 * ============================================================================
 */
class UserImporter
{
    // ============================================================================
    // 1. KONSTANTA ALIAS HEADER & KONSTRUKTOR (CONSTANTS & CONSTRUCTOR)
    // ============================================================================

    /** Peta nama kolom header (huruf kecil tanpa tanda baca) ke nama kolom kanonik. */
    private const ALIASES = [
        'name' => 'name', 'fullname' => 'name', 'displayname' => 'name',
        'email' => 'email', 'emailaddress' => 'email', 'mail' => 'email',
        'role' => 'role', 'team' => 'role',
        'phone' => 'phone', 'telephone' => 'phone', 'mobile' => 'phone', 'phonenumber' => 'phone',
    ];

    /**
     * Inisialisasi layanan impor dengan helper administrasi pengguna.
     *
     * @param  UserAdmin  $admin  Layanan pencatat audit pembuatan akun
     */
    public function __construct(private readonly UserAdmin $admin) {}

    // ============================================================================
    // 2. EKSEKUTOR IMPOR PUBLIK (PUBLIC API)
    // ============================================================================

    /**
     * Memvalidasi seluruh baris spreadsheet dan membuat akun baru bila `$dryRun = false`.
     *
     * @param  array<int, list<string>>  $sheet  Baris bernomor 1-based dengan header di awal (`SpreadsheetRows`)
     * @param  bool  $dryRun  True untuk pratinjau tanpa menulis ke database
     * @param  User  $actor  Administrator pengimpor
     * @return array{summary: array<string, int>, rows: list<array<string, mixed>>}
     *
     * @throws ValidationException Jika file kosong, kolom wajib hilang, atau melebihi batas baris
     */
    public function run(array $sheet, bool $dryRun, User $actor): array
    {
        // [Tahap 1] Pisahkan header dan parse setiap baris ke struktur kolom kanonik
        [$columns, $lines] = $this->splitHeader($sheet);

        $parsed = [];
        foreach ($lines as $line => $cells) {
            $parsed[$line] = $this->readRow($columns, $cells);
        }

        // [Tahap 2] Validasi setiap baris serta deteksi duplikasi email terhadap DB & antarbaris file
        $known = $this->existingEmails(array_column($parsed, 'email'));
        $seen = [];
        $rows = [];

        foreach ($parsed as $line => $row) {
            $errors = $this->validate($row);
            $key = mb_strtolower($row['email']);

            if ($key !== '' && ! isset($errors['email'])) {
                if (isset($known[$key])) {
                    $errors['email'] = ['An account with this e-mail address already exists.'];
                } elseif (isset($seen[$key])) {
                    $errors['email'] = ["This e-mail address is repeated in the file (first on row {$seen[$key]})."];
                } else {
                    $seen[$key] = $line;
                }
            }

            $rows[] = $row + ['row' => $line, 'status' => $errors === [] ? 'valid' : 'failed', 'errors' => $errors];
        }

        // [Tahap 3] Simpan akun valid dalam transaksi atomik bila bukan mode pratinjau
        if (! $dryRun) {
            $this->create($rows, $actor);
        }

        // [Tahap 4] Hitung ringkasan hasil impor dan catat event audit admin
        $count = fn (string $status) => count(array_filter($rows, fn ($r) => $r['status'] === $status));
        $result = [
            'summary' => ['total' => count($rows), 'created' => $count('created'), 'valid' => $count('valid'), 'failed' => $count('failed')],
            'rows' => $rows,
        ];

        if (! $dryRun) {
            Audit::record(Audit::ADMIN, 'users.imported', 'Imported users from a file', null, [
                'total' => $result['summary']['total'],
                'created' => $result['summary']['created'],
                'failed' => $result['summary']['failed'],
            ], $actor);
        }

        return $result;
    }

    // ============================================================================
    // 3. PARSING, VALIDASI & PENYIMPANAN TRANSAKSIONAL (PRIVATE HELPERS)
    // ============================================================================

    /**
     * Memisahkan baris header, memetakan indeks kolom via `ALIASES`, dan memeriksa batas baris.
     *
     * @param  array<int, list<string>>  $sheet  Baris spreadsheet mentah
     * @return array{0: array<string, int>, 1: array<int, list<string>>} Peta indeks kolom dan sisa baris data
     */
    private function splitHeader(array $sheet): array
    {
        if ($sheet === []) {
            throw ValidationException::withMessages(['file' => ['The file is empty.']]);
        }

        $headerLine = array_key_first($sheet);
        $header = $sheet[$headerLine];
        unset($sheet[$headerLine]);

        $columns = [];
        foreach ($header as $index => $text) {
            $canonical = self::ALIASES[preg_replace('/[^a-z]/', '', mb_strtolower($text))] ?? null;
            if ($canonical !== null && ! isset($columns[$canonical])) {
                $columns[$canonical] = $index;
            }
        }

        $missing = array_values(array_diff(['name', 'email', 'role'], array_keys($columns)));
        if ($missing !== []) {
            throw ValidationException::withMessages(['file' => ['The first row must name the columns name, email and role (phone is optional). Missing: '.implode(', ', $missing).'.']]);
        }

        if ($sheet === []) {
            throw ValidationException::withMessages(['file' => ['The file has a header but no rows to import.']]);
        }

        if (count($sheet) > UserAdmin::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => ['At most '.UserAdmin::MAX_ROWS.' rows can be imported at once; this file has '.count($sheet).'. Split it into smaller files.']]);
        }

        return [$columns, $sheet];
    }

    /**
     * Membaca dan menormalisasi satu baris spreadsheet (termasuk case role dan lowercase email).
     *
     * @param  array<string, int>  $columns  Peta nama kolom -> indeks
     * @param  list<string>  $cells  Nilai sel baris
     * @return array{name: string, email: string, role: string, phone: string} Baris ternormalisasi
     */
    private function readRow(array $columns, array $cells): array
    {
        $cell = fn (string $column) => trim((string) ($cells[$columns[$column] ?? -1] ?? ''));

        // "finance", "FINANCE" and "Finance" are all Finance.
        $role = $cell('role');
        foreach (User::ROLES as $known) {
            if (strcasecmp($known, $role) === 0) {
                $role = $known;
            }
        }

        return ['name' => $cell('name'), 'email' => mb_strtolower($cell('email')), 'role' => $role, 'phone' => $cell('phone')];
    }

    /**
     * Memvalidasi aturan atribut satu baris pengguna.
     *
     * @param  array{name: string, email: string, role: string, phone: string}  $row  Data baris
     * @return array<string, list<string>> Daftar error per field
     */
    private function validate(array $row): array
    {
        return Validator::make($row, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(User::ROLES)],
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^[0-9+()\-.\s]{5,50}$/'],
        ])->errors()->toArray();
    }

    /**
     * Mengambil himpunan email yang sudah terdaftar (case-insensitive) di tabel `users`.
     *
     * @param  list<string>  $emails  Daftar email kandidat
     * @return array<string, true> Peta email huruf kecil -> true
     */
    private function existingEmails(array $emails): array
    {
        $emails = array_values(array_filter(array_unique($emails)));

        return DB::table('users')
            ->whereIn(DB::raw('LOWER(email)'), $emails)
            ->pluck('email')
            ->mapWithKeys(fn ($email) => [mb_strtolower($email) => true])
            ->all();
    }

    /**
     * Membuat akun untuk setiap baris berstatus `valid` dalam satu transaksi, memperbarui
     * status baris menjadi `created` beserta `temporaryPassword` sekali pakai.
     *
     * @param  list<array<string, mixed>>  $rows  Daftar baris hasil validasi (dimutasi in-place)
     * @param  User  $actor  Administrator pengimpor
     */
    private function create(array &$rows, User $actor): void
    {
        DB::transaction(function () use (&$rows, $actor) {
            foreach ($rows as &$row) {
                if ($row['status'] !== 'valid') {
                    continue;
                }

                $password = TemporaryPassword::make();
                $user = User::create([
                    'name' => $row['name'],
                    'email' => $row['email'],
                    'role' => $row['role'],
                    'password' => $password,
                    'is_active' => true,
                ]);
                $user->forceFill(['phone' => $row['phone'] !== '' ? $row['phone'] : null, 'must_change_password' => true])->save();

                $this->admin->audit($actor, 'user.created', $user, 'Created account', ['role' => $user->role, 'source' => 'import']);

                $row['status'] = 'created';
                $row['temporaryPassword'] = $password;
            }
        });
    }
}

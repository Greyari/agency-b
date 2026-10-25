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
 * Creates accounts from the rows of an uploaded sheet: name, email, role, optional phone.
 *
 * - Header names are matched loosely (E-mail / email / Email address …) and in any order; extra columns are ignored.
 * - An address that already belongs to an account, or repeats inside the file, is reported and skipped — an import
 *   never updates or duplicates anyone.
 * - A preview (dry run) validates every row exactly as the commit will and writes nothing.
 * - The accepted rows are created in ONE transaction, each with its own temporary password and
 *   must_change_password set; those passwords are returned once, to the administrator, and recorded nowhere.
 */
class UserImporter
{
    /** header text (lower-cased, letters only) → canonical column */
    private const ALIASES = [
        'name' => 'name', 'fullname' => 'name', 'displayname' => 'name',
        'email' => 'email', 'emailaddress' => 'email', 'mail' => 'email',
        'role' => 'role', 'team' => 'role',
        'phone' => 'phone', 'telephone' => 'phone', 'mobile' => 'phone', 'phonenumber' => 'phone',
    ];

    public function __construct(private readonly UserAdmin $admin) {}

    /**
     * @param  array<int, list<string>>  $sheet  line number => cells, header first (see SpreadsheetRows)
     * @return array{summary: array<string, int>, rows: list<array<string, mixed>>}
     */
    public function run(array $sheet, bool $dryRun, User $actor): array
    {
        [$columns, $lines] = $this->splitHeader($sheet);

        $parsed = [];
        foreach ($lines as $line => $cells) {
            $parsed[$line] = $this->readRow($columns, $cells);
        }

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

        if (! $dryRun) {
            $this->create($rows, $actor);
        }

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

    /**
     * @param  array<int, list<string>>  $sheet
     * @return array{0: array<string, int>, 1: array<int, list<string>>}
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
     * @param  array<string, int>  $columns
     * @param  list<string>  $cells
     * @return array{name: string, email: string, role: string, phone: string}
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

    /** @param  array{name: string, email: string, role: string, phone: string}  $row  @return array<string, list<string>> */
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
     * @param  list<string>  $emails
     * @return array<string, true> lower-cased addresses that already belong to an account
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

    /** @param  list<array<string, mixed>>  $rows  (modified in place: valid → created + temporaryPassword) */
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

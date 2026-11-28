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
 * The accounts an invoice is paid into (spec §4.4). Every signed-in role reads them, because the account is printed on every
 * invoice and Finance has to see which one an issue will use; writing needs `settings.billing`.
 *
 * At most one default per currency, and the default is what an issue freezes on the invoice. Editing an account never rewrites an
 * issued invoice: the PDF reads the snapshot.
 *
 * Payload keys are camelCase and so are the keys of a 422; responses are snake_case. PUT is partial: an absent key keeps its value,
 * and an explicit null clears only what may be empty (`swiftCode`, `branch`).
 */
class BankAccountController extends Controller
{
    private const CLEAN_TEXT = 'regex:/^[^\x00]*$/u';

    private const RACE = 'Another default was set at the same moment; try again.';

    /** GET bank-accounts — not paginated: a company has a handful. */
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

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currency' => ['required', Rule::in(Invoice::CURRENCIES)],
            'bankName' => ['required', 'string', 'max:255', self::CLEAN_TEXT],
            'accountName' => ['required', 'string', 'max:255', self::CLEAN_TEXT],
            'accountNumber' => ['required', 'string', 'max:64', self::CLEAN_TEXT],
            'swiftCode' => ['nullable', 'string', 'max:34', self::CLEAN_TEXT],
            'branch' => ['nullable', 'string', 'max:255', self::CLEAN_TEXT],
            'isDefault' => ['nullable', 'boolean'],
            'isActive' => ['nullable', 'boolean'],
        ]);

        $account = new BankAccount([
            'currency' => $data['currency'],
            'bank_name' => $data['bankName'],
            'account_name' => $data['accountName'],
            'account_number' => $data['accountNumber'],
            'swift_code' => $data['swiftCode'] ?? null,
            'branch' => $data['branch'] ?? null,
            'is_default' => (bool) ($data['isDefault'] ?? false),
            'is_active' => (bool) ($data['isActive'] ?? true),
        ]);

        $this->assertDefaultIsActive($account);

        return response()->json(['data' => $this->write($account)], 201);
    }

    public function update(Request $request, BankAccount $bankAccount): JsonResponse
    {
        $input = $request->all();
        $sent = fn (string $key) => array_key_exists($key, $input);

        $data = $request->validate([
            'currency' => ['prohibited'],
            'bankName' => [...($sent('bankName') ? ['required'] : ['sometimes']), 'string', 'max:255', self::CLEAN_TEXT],
            'accountName' => [...($sent('accountName') ? ['required'] : ['sometimes']), 'string', 'max:255', self::CLEAN_TEXT],
            'accountNumber' => [...($sent('accountNumber') ? ['required'] : ['sometimes']), 'string', 'max:64', self::CLEAN_TEXT],
            'swiftCode' => ['sometimes', 'nullable', 'string', 'max:34', self::CLEAN_TEXT],
            'branch' => ['sometimes', 'nullable', 'string', 'max:255', self::CLEAN_TEXT],
            'isDefault' => [...($sent('isDefault') ? ['required'] : ['sometimes']), 'boolean'],
            'isActive' => [...($sent('isActive') ? ['required'] : ['sometimes']), 'boolean'],
        ]);

        $columns = [
            'bankName' => 'bank_name', 'accountName' => 'account_name', 'accountNumber' => 'account_number',
            'swiftCode' => 'swift_code', 'branch' => 'branch', 'isDefault' => 'is_default', 'isActive' => 'is_active',
        ];

        foreach ($columns as $key => $column) {
            if (array_key_exists($key, $data)) {
                $bankAccount->{$column} = in_array($column, ['is_default', 'is_active'], true) ? (bool) $data[$key] : $data[$key];
            }
        }

        $this->assertDefaultIsActive($bankAccount, array_key_exists('isDefault', $data) && (bool) $data['isDefault']);

        return response()->json(['data' => $this->write($bankAccount)]);
    }

    /** DELETE — only an account no invoice names. One that has been used is deactivated instead, so its history stays whole. */
    public function destroy(BankAccount $bankAccount): Response
    {
        if ($bankAccount->invoices()->exists()) {
            throw ValidationException::withMessages(['bankAccount' => ['This account is on an invoice; deactivate it instead.']]);
        }

        $bankAccount->delete();

        return response()->noContent();
    }

    /**
     * A default must be active. Asking for both a default and an inactive account in one request is a contradiction, refused
     * before anything is written. (Deactivating an account that already is the default simply clears the flag, in write().)
     */
    private function assertDefaultIsActive(BankAccount $account, bool $defaultAsked = true): void
    {
        if ($defaultAsked && $account->is_default && ! $account->is_active) {
            throw ValidationException::withMessages(['isDefault' => ['An inactive account cannot be the default.']]);
        }
    }

    /**
     * The write rule (D49). The accounts of the currency are locked in id order first, so two requests that move the default
     * meet here instead of on the index. The first active account of a currency becomes its default whatever was asked.
     *
     * The unique index is the backstop. The first account of a currency has no row to lock, so two requests can both find the
     * currency empty; the second insert then fails, and that is a 422 here. The catch is OUTSIDE the transaction: on PostgreSQL a
     * failed statement aborts the transaction (25P02), and nothing inside it can answer once that has happened.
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

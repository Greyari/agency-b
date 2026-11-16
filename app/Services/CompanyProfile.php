<?php

namespace App\Services;

/** The company as it is printed on an invoice (app_settings). Issuing freezes a copy of it on the invoice (`issue_snapshot`). */
final class CompanyProfile
{
    public const SETTING = 'company_profile';

    public const FIELDS = ['name', 'address', 'npwp', 'phone', 'email'];

    public function __construct(private readonly AppSettings $settings) {}

    /** @return array<string, string|null> every field present, null when not set */
    public function get(): array
    {
        $saved = $this->settings->get(self::SETTING, []);

        return array_map(fn (string $field) => $saved[$field] ?? null, array_combine(self::FIELDS, self::FIELDS));
    }

    /**
     * Merges `$changes` into what is saved: a field that is not named keeps its value, a null clears it, a key that is not a
     * field is ignored. Nothing is written when nothing changes.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, array{old: ?string, new: ?string}> the fields that really changed, for the audit trail
     */
    public function put(array $changes, ?string $by): array
    {
        $before = $this->get();
        $after = array_merge($before, array_intersect_key($changes, array_flip(self::FIELDS)));
        $pairs = [];

        foreach (self::FIELDS as $field) {
            if ($before[$field] !== $after[$field]) {
                $pairs[$field] = ['old' => $before[$field], 'new' => $after[$field]];
            }
        }

        if ($pairs !== []) {
            $this->settings->put(self::SETTING, $after, $by);
        }

        return $pairs;
    }
}

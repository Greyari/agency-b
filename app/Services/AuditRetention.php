<?php

namespace App\Services;

/**
 * How long audit rows stay in the database before `audit:archive` moves them to a file. Editable by an
 * administrator (app_settings), with the config values as the starting point.
 */
class AuditRetention
{
    public const SETTING = 'audit.retention';

    public const MIN_ACTIVITY_DAYS = 30;

    public const MIN_ADMIN_DAYS = 90;

    public const MAX_DAYS = 3650;

    public function __construct(private readonly AppSettings $settings) {}

    /** @return array{activity_days: int, admin_days: int} */
    public function get(): array
    {
        $saved = (array) $this->settings->get(self::SETTING, []);

        return [
            'activity_days' => (int) ($saved['activity_days'] ?? config('agency.audit.retention_days')),
            'admin_days' => (int) ($saved['admin_days'] ?? config('agency.audit.admin_retention_days')),
        ];
    }

    public function set(int $activityDays, int $adminDays, ?string $by): void
    {
        $this->settings->put(self::SETTING, ['activity_days' => $activityDays, 'admin_days' => $adminDays], $by);
    }

    /** @return array{activity_days: int, admin_days: int} */
    public function defaults(): array
    {
        return ['activity_days' => (int) config('agency.audit.retention_days'), 'admin_days' => (int) config('agency.audit.admin_retention_days')];
    }
}

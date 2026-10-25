<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

/**
 * The one door into the audit trail (spatie/laravel-activitylog table `activity_log`).
 *
 * Modules (`log_name`): auth (sign-in/out, failures, password), data (record changes), export (downloads,
 * exports, imports) and admin (user / role / permission administration). Rows written by the models' own
 * LogsActivity trait before this existed are named 'default' and are treated as 'data'.
 *
 * Two guarantees live here so no caller has to remember them:
 *  - the caller's address and browser are stamped on EVERY row (see requestContext(), used by the Activity
 *    `creating` hook in AppServiceProvider as well, so model-driven rows are covered too);
 *  - nothing that looks like a secret ever reaches the table (sanitize()).
 */
final class Audit
{
    public const AUTH = 'auth';

    public const DATA = 'data';

    public const EXPORT = 'export';

    public const ADMIN = 'admin';

    /** Log names that count as ordinary activity; the admin trail is kept apart. */
    public const ACTIVITY_LOGS = ['auth', 'data', 'export', 'default'];

    /** Property keys whose value must never be stored. */
    private const SECRET_KEY = '/pass(word)?|secret|token|authorization|api[-_]?key|credential|cookie|otp/i';

    /**
     * @param  array<string, mixed>  $properties
     */
    public static function record(
        string $log,
        string $event,
        string $description,
        ?Model $subject = null,
        array $properties = [],
        ?Model $causer = null,
    ): ?Activity {
        $logger = activity($log)
            ->event($event)
            ->causedBy($causer)
            ->withProperties(self::sanitize($properties));

        if ($subject !== null) {
            $logger->performedOn($subject);
        }

        $activity = $logger->log($description);

        return $activity instanceof Activity ? $activity : null;
    }

    /**
     * Address and browser of the current HTTP request, or [null, null] outside one. A scheduled command or an
     * artisan call has no caller; stamping it with 127.0.0.1 would be a false statement.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function requestContext(): array
    {
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return [null, null];
        }

        $request = request();
        $agent = $request->userAgent();

        return [$request->ip(), $agent === null ? null : mb_substr($agent, 0, 500)];
    }

    public static function isSecretKey(string $key): bool
    {
        return (bool) preg_match(self::SECRET_KEY, $key);
    }

    /**
     * Recursively replace the value of every secret-looking key with a marker.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function sanitize(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSecretKey($key)) {
                $clean[$key] = '[redacted]';

                continue;
            }

            $clean[$key] = is_array($value) ? self::sanitize($value) : $value;
        }

        return $clean;
    }
}

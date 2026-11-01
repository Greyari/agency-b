<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Who may do what. Defaults come from config/permissions.php; an administrator's saved matrix (app_settings
 * key `role_permissions`) overrides them. See that config file for the two rules nothing can break.
 */
class PermissionRegistry
{
    public const SETTING = 'role_permissions';

    private const CACHE_KEY = 'agency.permissions.matrix';

    /** @var array<string, list<string>>|null */
    private ?array $memo = null;

    public function __construct(private readonly AppSettings $settings) {}

    /** Whether `$role` holds `$capability`. An unknown capability is denied for everyone but never silently allowed. */
    public function allows(?string $role, string $capability): bool
    {
        if ($role === null) {
            return false;
        }

        if ($role === 'Admin') {
            return array_key_exists($capability, config('permissions.capabilities'));
        }

        return in_array($role, $this->matrix()[$capability] ?? [], true);
    }

    /** @return list<string> capability keys the role holds */
    public function forRole(?string $role): array
    {
        return collect(array_keys(config('permissions.capabilities')))
            ->filter(fn (string $capability) => $this->allows($role, $capability))
            ->values()
            ->all();
    }

    /**
     * Effective matrix: capability => roles holding it (Admin always included).
     *
     * @return array<string, list<string>>
     */
    public function matrix(): array
    {
        return $this->memo ??= Cache::rememberForever($this->cacheKey(), fn () => $this->build());
    }

    /**
     * What the Roles screen renders: every capability with its group, label, lock flag and holders.
     *
     * @return array{roles: list<string>, capabilities: list<array<string, mixed>>}
     */
    public function describe(): array
    {
        $matrix = $this->matrix();

        return [
            'roles' => config('permissions.roles'),
            'capabilities' => collect(config('permissions.capabilities'))->map(fn (array $def, string $key) => [
                'key' => $key,
                'group' => $def['group'],
                'label' => $def['label'],
                'locked' => (bool) ($def['locked'] ?? false),
                'roles' => $matrix[$key],
            ])->values()->all(),
        ];
    }

    /**
     * Save a new matrix. Validated here, not in the controller, so no caller can bypass the guard rails.
     *
     * @param  array<string, mixed>  $submitted  capability => list of roles
     * @return array<string, array{added: list<string>, removed: list<string>}> what changed, for the audit trail
     */
    public function update(array $submitted, ?string $by): array
    {
        $capabilities = config('permissions.capabilities');
        $validRoles = config('permissions.roles');
        $errors = [];
        $next = [];

        foreach ($capabilities as $key => $def) {
            $roles = $submitted[$key] ?? null;

            if (! is_array($roles) || array_diff($roles, $validRoles) !== []) {
                $errors["permissions.$key"] = ["Capability $key needs a list of valid roles."];

                continue;
            }

            $roles = array_values(array_unique(['Admin', ...$roles]));

            if (($def['locked'] ?? false) && array_diff($roles, ['Admin']) !== []) {
                $errors["permissions.$key"] = ["$key is administrator-only and cannot be granted to another role."];

                continue;
            }

            $next[$key] = $roles;
        }

        if (array_diff(array_keys($submitted), array_keys($capabilities)) !== []) {
            $errors['permissions'] = ['Unknown capability in the matrix.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $before = $this->matrix();
        $changes = [];

        foreach ($next as $key => $roles) {
            $added = array_values(array_diff($roles, $before[$key]));
            $removed = array_values(array_diff($before[$key], $roles));

            if ($added !== [] || $removed !== []) {
                $changes[$key] = ['added' => $added, 'removed' => $removed];
            }
        }

        $this->settings->put(self::SETTING, $next, $by);
        $this->flush();

        return $changes;
    }

    public function flush(): void
    {
        $this->memo = null;
        Cache::forget($this->cacheKey());
    }

    /**
     * The key names the capability definitions the matrix was built from: every key with its default roles and its
     * locked flag (build() reads all three). A deploy that adds, renames, regrants by default or locks a capability
     * therefore starts from a fresh matrix. A cached one would lack a new key, which 403s every non-Admin on it and
     * 500s the Roles screen (undefined array key), or keep an old default forever, until someone flushed the cache.
     * The old container still serving during the swap keeps writing under its own key, never under this one.
     */
    private function cacheKey(): string
    {
        return self::CACHE_KEY.'.'.substr(sha1(json_encode(config('permissions.capabilities'), JSON_THROW_ON_ERROR)), 0, 12);
    }

    /** @return array<string, list<string>> */
    private function build(): array
    {
        $saved = $this->settings->get(self::SETTING, []);
        $matrix = [];

        foreach (config('permissions.capabilities') as $key => $def) {
            $roles = ($def['locked'] ?? false) ? $def['roles'] : ($saved[$key] ?? $def['roles']);
            $matrix[$key] = array_values(array_unique(['Admin', ...$roles]));
        }

        return $matrix;
    }
}

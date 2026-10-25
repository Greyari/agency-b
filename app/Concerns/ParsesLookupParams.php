<?php

namespace App\Concerns;

use Illuminate\Http\Request;

/**
 * Query-string parsing shared by the list endpoints that back searchable dropdowns.
 */
trait ParsesLookupParams
{
    /**
     * Page size from `perPage` (the project's name) or `per_page`. Anything that is not a positive
     * integer falls back to the default instead of reaching paginate() — `?perPage=abc` used to mean 0.
     */
    protected function perPage(Request $request, int $default = 25, int $max = 100): int
    {
        $n = filter_var($request->input('perPage', $request->input('per_page')), FILTER_VALIDATE_INT);

        return ($n === false || $n < 1) ? $default : min($n, $max);
    }

    /**
     * `ids[]=a&ids[]=b` or `ids=a,b` → ['a', 'b'], or null when the parameter is absent. The dropdown uses it to
     * resolve the label of a value that is not on the page it has loaded (an edited record's saved client).
     *
     * @return list<string>|null
     */
    protected function idList(Request $request): ?array
    {
        if (! $request->has('ids')) {
            return null;
        }

        $raw = $request->input('ids');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_filter(array_map(fn ($v) => trim((string) $v), $parts), fn ($v) => $v !== ''));
    }

    /** True when the caller asked for paging; callers that send neither keep their legacy response shape. */
    protected function wantsPaging(Request $request): bool
    {
        return $request->has('perPage') || $request->has('per_page') || $request->has('page');
    }
}

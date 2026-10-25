<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditExport extends BaseModel
{
    protected $fillable = ['user_id', 'format', 'scope', 'filters', 'status', 'row_count', 'path', 'error'];

    protected function casts(): array
    {
        return ['filters' => 'array', 'row_count' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, mixed> */
    public function toStatus(): array
    {
        return [
            'id' => $this->id,
            'format' => $this->format,
            'scope' => $this->scope,
            'status' => $this->status,
            'rows' => $this->row_count,
            'error' => $this->error,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

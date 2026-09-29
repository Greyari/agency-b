<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * External visiting vessel (agency-local by owner decision).
 */
class AgencyVessel extends BaseModel
{
    use SoftDeletes;

    protected $fillable = ['name', 'flag', 'grt', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}

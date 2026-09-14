<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * External visiting vessel (agency-local by owner decision); optional link to
 * the master fleet registry via master_ship_id when a caller is group-owned.
 */
class AgencyVessel extends BaseModel
{
    use SoftDeletes;

    protected $fillable = ['name', 'flag', 'grt', 'master_ship_id', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}

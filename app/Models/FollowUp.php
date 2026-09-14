<?php

namespace App\Models;

class FollowUp extends BaseModel
{
    protected $fillable = ['port_call_id', 'follow_up_date', 'note'];

    protected function casts(): array
    {
        return ['follow_up_date' => 'date:Y-m-d'];
    }
}

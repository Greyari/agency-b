<?php

namespace App\Models;

class InvoiceLine extends BaseModel
{
    protected $fillable = ['invoice_id', 'description', 'amount', 'sort_order'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'sort_order' => 'integer'];
    }
}

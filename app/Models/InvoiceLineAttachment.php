<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceLineAttachment extends BaseModel
{
    protected $fillable = [
        'invoice_line_id',
        'file_path',
        'file_name',
        'mime_type',
        'size',
    ];

    public function invoiceLine()
    {
        return $this->belongsTo(InvoiceLine::class);
    }
}

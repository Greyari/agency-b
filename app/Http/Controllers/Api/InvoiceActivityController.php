<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use Spatie\Activitylog\Models\Activity;

class InvoiceActivityController extends Controller
{
    public function index(Invoice $invoice)
    {
        $lineIds = $invoice->lines()->pluck('id')->toArray();
        
        $activities = Activity::where(function ($query) use ($invoice) {
                $query->where('subject_type', Invoice::class)
                      ->where('subject_id', $invoice->id);
            })
            ->orWhere(function ($query) use ($lineIds) {
                $query->where('subject_type', \App\Models\InvoiceLine::class)
                      ->whereIn('subject_id', $lineIds);
            })
            ->with('causer')
            ->orderBy('created_at', 'desc')
            ->get();
            
        return response()->json(['data' => $activities]);
    }
}

<?php

use App\Models\AgencyVessel;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PortCall;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';
$app = require_once 'bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

try {
    $v = AgencyVessel::create(['name' => 'test']);
    $p = PortCall::create(['vessel_name' => 'test', 'status' => 'ongoing', 'agency_vessel_id' => $v->id]);
    $i = Invoice::create(['port_call_id' => $p->id, 'invoice_number' => 'INV-1', 'type' => 'proforma', 'currency' => 'USD', 'total' => 100]);
    InvoiceLine::create(['invoice_id' => $i->id, 'description' => 'Test', 'amount' => 100]);
    echo "Success\n";
} catch (Throwable $e) {
    echo $e;
}

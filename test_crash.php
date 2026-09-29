<?php
require 'vendor/autoload.php';
$app = require_once 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

try {
    $v = \App\Models\AgencyVessel::create(['name' => 'test']);
    $p = \App\Models\PortCall::create(['vessel_name' => 'test', 'status' => 'ongoing', 'agency_vessel_id' => $v->id]);
    $i = \App\Models\Invoice::create(['port_call_id' => $p->id, 'invoice_number' => 'INV-1', 'type' => 'proforma', 'currency' => 'USD', 'total' => 100]);
    \App\Models\InvoiceLine::create(['invoice_id' => $i->id, 'description' => 'Test', 'amount' => 100]);
    echo "Success\n";
} catch (\Throwable $e) {
    echo $e;
}

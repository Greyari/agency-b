<?php

/**
 * ============================================================================
 *
 * @file routes/web.php
 *
 * @description Definisi rute web dasar aplikasi backend Laravel.
 *
 * ALUR KERJA (WEB ROUTING FLOW):
 * 1. Rute root (`/`) merender halaman `welcome` standar Laravel untuk verifikasi layanan web.
 * ============================================================================
 */

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

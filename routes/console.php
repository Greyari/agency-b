<?php

/**
 * ============================================================================
 *
 * @file routes/console.php
 *
 * @description Definisi perintah Artisan berbasis closure dan jadwal cron aplikasi.
 *
 * ALUR KERJA (CONSOLE & SCHEDULER FLOW):
 * 1. Perintah `inspire` menampilkan kutipan inspiratif di CLI Artisan.
 * 2. Penjadwalan harian `audit:archive` pukul 02:30 (`withoutOverlapping`) untuk
 *    mengarsipkan dan membersihkan baris audit log yang melewati masa retensi.
 * ============================================================================
 */

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// ============================================================================
// 1. PERINTAH ARTISAN & JADWAL OTOMATIS (COMMANDS & SCHEDULE)
// ============================================================================

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Audit retention: archive rows past the configured age to a file, then remove them (needs `schedule:work`
// in the container; see docker/supervisord.conf).
Schedule::command('audit:archive')->dailyAt('02:30')->withoutOverlapping();

<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('capihouse:generate-monthly-recap')
    ->timezone('America/Sao_Paulo')
    ->dailyAt('00:05')
    ->when(fn () => now('America/Sao_Paulo')->isSameDay(now('America/Sao_Paulo')->endOfMonth()))
    ->name('capihouse-monthly-feeling-recap');

Schedule::command('capihouse:generate-birthday-posts')
    ->timezone('America/Sao_Paulo')
    ->dailyAt('08:00')
    ->name('capihouse-daily-birthday-posts');

Schedule::command('letterboxd:sync')
    ->hourly()
    ->name('capihouse-hourly-letterboxd-sync');

Schedule::command('xbox:sync')
    ->hourly()
    ->name('capihouse-hourly-xbox-sync');

Schedule::command('capystock:check-low-stock')
    ->timezone('America/Sao_Paulo')
    ->dailyAt('09:00')
    ->name('capystock-daily-low-stock-alerts');

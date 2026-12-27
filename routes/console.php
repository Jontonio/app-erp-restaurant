<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('sunat:enviar')->everyMinute()->withoutOverlapping(10)->onOneServer();

// Señal de vida de las tareas y de la cola; en producción, además, avisa lo que falle.
Schedule::command('sistema:latido')->everyMinute()->onOneServer();
Schedule::command('sistema:vigilar')->everyFiveMinutes()->environments(['production'])->withoutOverlapping(10)->onOneServer()->runInBackground();

// Cuentas del día anterior de cada local, antes de abrir.
Schedule::command('piloto:revisar')->dailyAt('06:00')->environments(['production'])->withoutOverlapping(60)->onOneServer()->runInBackground();

// Copias de seguridad: solo en el servidor real. Aparte, para no demorar el envío a SUNAT.
Schedule::environments(['production'])->withoutOverlapping(180)->onOneServer()->runInBackground()->group(function () {
    Schedule::command('respaldo:crear')->dailyAt('04:00');
    Schedule::command('respaldo:probar')->monthlyOn(1, '05:00');
    Schedule::command('respaldo:vigilar')->dailyAt('09:00');
});

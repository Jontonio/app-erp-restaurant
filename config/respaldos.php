<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Copias de seguridad
    |--------------------------------------------------------------------------
    |
    | El disco debe estar fuera del servidor. La clave cifra cada copia: se crea con
    | "php artisan respaldo:clave" y se guarda también fuera del servidor, junto con
    | APP_KEY. Sin las dos no se puede recuperar todo.
    |
    */

    'disco' => env('RESPALDO_DISCO', 'respaldos'),

    'clave' => env('RESPALDO_CLAVE'),

    'dias' => (int) env('RESPALDO_DIAS', 30),

    // A quién se le escribe si una copia falla o falta.
    'correo' => env('RESPALDO_CORREO'),

    // Carpeta de mysql y mysqldump. Vacía: se buscan en el PATH.
    'carpeta_mysql' => env('RESPALDO_CARPETA_MYSQL', PHP_OS_FAMILY === 'Windows' ? 'C:/xampp/mysql/bin' : ''),

];

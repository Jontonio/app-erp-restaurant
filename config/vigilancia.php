<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Vigilancia del sistema
    |--------------------------------------------------------------------------
    |
    | A quién se le escribe si algo se detiene, y cuánto espacio libre debe quedar en el
    | disco. Un monitor externo puede consultar /api/estado: avisa aunque el servidor
    | esté apagado y no pueda mandar correos.
    |
    */

    'correo' => env('SOPORTE_CORREO'),

    'disco_minimo_gb' => (float) env('VIGILANCIA_DISCO_MINIMO_GB', 5),

];

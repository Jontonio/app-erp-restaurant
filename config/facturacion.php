<?php

return [

    /*
    | En falso, cada comprobante se marca como documento de prueba, sin valor tributario.
    | Actívalo solo cuando SUNAT haya aceptado los casos de prueba.
    */
    'produccion' => (bool) env('FACTURACION_PRODUCCION', false),

];

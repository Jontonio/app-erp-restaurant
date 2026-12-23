<?php

return [
    'Entradas y sopas' => [
        ['nombre' => 'Wantán frito', 'estacion' => 'cocina', 'sinonimos' => ['wantan']],
        ['nombre' => 'Sopa wantán', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente'], 'sinonimos' => ['wantan']],
        ['nombre' => 'Sopa fuchifú', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente']],
    ],
    'Arroces' => [
        ['nombre' => 'Chaufa de pollo', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente'], 'sinonimos' => ['arroz chaufa']],
        ['nombre' => 'Chaufa de chancho', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente'], 'sinonimos' => ['arroz chaufa']],
        ['nombre' => 'Chaufa especial', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente'], 'sinonimos' => ['arroz chaufa']],
        ['nombre' => 'Aeropuerto', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente']],
    ],
    'Tallarines' => [
        ['nombre' => 'Tallarín saltado de pollo', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente']],
        ['nombre' => 'Tallarín saltado especial', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente']],
    ],
    'Platos con pollo y chancho' => [
        ['nombre' => 'Pollo chijaukay', 'estacion' => 'cocina', 'sinonimos' => ['chi jau kay']],
        ['nombre' => 'Pollo tipakay', 'estacion' => 'cocina', 'sinonimos' => ['ti pa kay']],
        ['nombre' => 'Kamlu wantán', 'estacion' => 'cocina', 'sinonimos' => ['kam lu wantan']],
        ['nombre' => 'Chancho con tamarindo', 'estacion' => 'cocina'],
    ],
    'Bebidas' => [
        ['nombre' => 'Gaseosa', 'estacion' => 'bar', 'presentaciones' => ['Personal', '1 litro', '1.5 litros'], 'sinonimos' => ['soda']],
        ['nombre' => 'Chicha morada', 'estacion' => 'bar', 'presentaciones' => ['Vaso', 'Jarra']],
        ['nombre' => 'Limonada', 'estacion' => 'bar', 'presentaciones' => ['Vaso', 'Jarra']],
        ['nombre' => 'Agua mineral', 'estacion' => 'bar', 'grupos' => [['Tipo', 1, 1, ['Sin gas', 'Con gas']]]],
        ['nombre' => 'Té jazmín', 'estacion' => 'bar', 'presentaciones' => ['Taza', 'Tetera']],
    ],
];

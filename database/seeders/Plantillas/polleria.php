<?php

return [
    'Pollos a la brasa' => [
        ['nombre' => 'Pollo a la brasa', 'estacion' => 'horno', 'presentaciones' => ['1/8', '1/4', '1/2', 'Entero'], 'sinonimos' => ['brasa', 'pollito'], 'grupos' => [['Parte', 0, 1, ['Pecho', 'Pierna']], ['Cremas', 0, 3, ['Mayonesa', 'Ají', 'Mostaza']]]],
        ['nombre' => 'Mostrito', 'estacion' => 'horno', 'grupos' => [['Parte', 1, 1, ['Pecho', 'Pierna']]]],
    ],
    'Parrillas' => [
        ['nombre' => 'Anticuchos', 'estacion' => 'parrilla'],
        ['nombre' => 'Pechuga a la parrilla', 'estacion' => 'parrilla'],
        ['nombre' => 'Chuleta a la parrilla', 'estacion' => 'parrilla'],
    ],
    'Guarniciones' => [
        ['nombre' => 'Papas fritas', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Familiar']],
        ['nombre' => 'Ensalada', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Familiar'], 'grupos' => [['Tipo', 1, 1, ['Fresca', 'Cocida']]]],
        ['nombre' => 'Arroz chaufa', 'estacion' => 'cocina'],
        ['nombre' => 'Salchipapa', 'estacion' => 'cocina'],
    ],
    'Bebidas' => [
        ['nombre' => 'Gaseosa', 'estacion' => 'bar', 'presentaciones' => ['Personal', '1 litro', '1.5 litros'], 'sinonimos' => ['soda']],
        ['nombre' => 'Chicha morada', 'estacion' => 'bar', 'presentaciones' => ['Vaso', 'Jarra']],
        ['nombre' => 'Limonada', 'estacion' => 'bar', 'presentaciones' => ['Vaso', 'Jarra']],
        ['nombre' => 'Agua mineral', 'estacion' => 'bar', 'grupos' => [['Tipo', 1, 1, ['Sin gas', 'Con gas']]]],
    ],
];

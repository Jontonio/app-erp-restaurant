<?php

return [
    'Entradas' => [
        ['nombre' => 'Papa a la huancaína', 'estacion' => 'cocina'],
        ['nombre' => 'Causa limeña', 'estacion' => 'cocina'],
        ['nombre' => 'Tequeños', 'estacion' => 'cocina'],
    ],
    'Sopas' => [
        ['nombre' => 'Dieta de pollo', 'estacion' => 'cocina'],
        ['nombre' => 'Sopa a la minuta', 'estacion' => 'cocina'],
    ],
    'Platos de fondo' => [
        ['nombre' => 'Lomo saltado', 'estacion' => 'cocina', 'sinonimos' => ['lomito'], 'grupos' => [['Término', 0, 1, ['Medio', 'Tres cuartos', 'Bien cocido']]]],
        ['nombre' => 'Ají de gallina', 'estacion' => 'cocina'],
        ['nombre' => 'Arroz con pollo', 'estacion' => 'cocina'],
        ['nombre' => 'Seco de res con frejoles', 'estacion' => 'cocina', 'sinonimos' => ['seco']],
        ['nombre' => 'Tallarines verdes con bistec', 'estacion' => 'cocina', 'sinonimos' => ['tallarin verde']],
        ['nombre' => 'Milanesa de pollo', 'estacion' => 'cocina'],
    ],
    'Bebidas' => [
        ['nombre' => 'Gaseosa', 'estacion' => 'bar', 'presentaciones' => ['Personal', '1 litro', '1.5 litros'], 'sinonimos' => ['soda']],
        ['nombre' => 'Chicha morada', 'estacion' => 'bar', 'presentaciones' => ['Vaso', 'Jarra']],
        ['nombre' => 'Limonada', 'estacion' => 'bar', 'presentaciones' => ['Vaso', 'Jarra']],
        ['nombre' => 'Agua mineral', 'estacion' => 'bar', 'grupos' => [['Tipo', 1, 1, ['Sin gas', 'Con gas']]]],
    ],
];

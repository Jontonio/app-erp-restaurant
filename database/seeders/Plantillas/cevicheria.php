<?php

return [
    'Ceviches' => [
        ['nombre' => 'Ceviche de pescado', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente'], 'sinonimos' => ['cebiche'], 'grupos' => [['Picante', 0, 1, ['Sin picante', 'Poco picante', 'Picante']]]],
        ['nombre' => 'Ceviche mixto', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente'], 'sinonimos' => ['cebiche'], 'grupos' => [['Picante', 0, 1, ['Sin picante', 'Poco picante', 'Picante']]]],
        ['nombre' => 'Leche de tigre', 'estacion' => 'cocina'],
        ['nombre' => 'Tiradito', 'estacion' => 'cocina'],
    ],
    'Calientes' => [
        ['nombre' => 'Arroz con mariscos', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente']],
        ['nombre' => 'Jalea mixta', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente']],
        ['nombre' => 'Chicharrón de pescado', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente']],
        ['nombre' => 'Chaufa de mariscos', 'estacion' => 'cocina', 'presentaciones' => ['Personal', 'Fuente']],
        ['nombre' => 'Sudado de pescado', 'estacion' => 'cocina'],
        ['nombre' => 'Parihuela', 'estacion' => 'cocina'],
    ],
    'Bebidas' => [
        ['nombre' => 'Gaseosa', 'estacion' => 'bar', 'presentaciones' => ['Personal', '1 litro', '1.5 litros'], 'sinonimos' => ['soda']],
        ['nombre' => 'Chicha morada', 'estacion' => 'bar', 'presentaciones' => ['Vaso', 'Jarra']],
        ['nombre' => 'Limonada', 'estacion' => 'bar', 'presentaciones' => ['Vaso', 'Jarra']],
        ['nombre' => 'Agua mineral', 'estacion' => 'bar', 'grupos' => [['Tipo', 1, 1, ['Sin gas', 'Con gas']]]],
        ['nombre' => 'Cerveza', 'estacion' => 'bar'],
    ],
];

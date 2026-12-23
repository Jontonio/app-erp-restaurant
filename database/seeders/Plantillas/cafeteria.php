<?php

return [
    'Cafés' => [
        ['nombre' => 'Café americano', 'estacion' => 'bar', 'presentaciones' => ['Chico', 'Grande']],
        ['nombre' => 'Café expreso', 'estacion' => 'bar', 'sinonimos' => ['espresso']],
        ['nombre' => 'Capuchino', 'estacion' => 'bar', 'presentaciones' => ['Chico', 'Grande'], 'sinonimos' => ['cappuccino'], 'grupos' => [['Leche', 0, 1, ['Entera', 'Deslactosada', 'Vegetal']]]],
        ['nombre' => 'Café con leche', 'estacion' => 'bar', 'presentaciones' => ['Chico', 'Grande'], 'sinonimos' => ['latte'], 'grupos' => [['Leche', 0, 1, ['Entera', 'Deslactosada', 'Vegetal']]]],
    ],
    'Bebidas' => [
        ['nombre' => 'Chocolate caliente', 'estacion' => 'bar'],
        ['nombre' => 'Infusión', 'estacion' => 'bar', 'grupos' => [['Sabor', 1, 1, ['Manzanilla', 'Anís', 'Té', 'Hierba luisa']]]],
        ['nombre' => 'Jugo de fruta', 'estacion' => 'bar', 'grupos' => [['Fruta', 1, 1, ['Papaya', 'Piña', 'Naranja', 'Fresa']]]],
        ['nombre' => 'Agua mineral', 'estacion' => 'bar', 'grupos' => [['Tipo', 1, 1, ['Sin gas', 'Con gas']]]],
    ],
    'Sánguches' => [
        ['nombre' => 'Triple', 'estacion' => 'cocina'],
        ['nombre' => 'Butifarra', 'estacion' => 'cocina'],
        ['nombre' => 'Sánguche de pollo', 'estacion' => 'cocina', 'sinonimos' => ['sandwich']],
        ['nombre' => 'Sánguche mixto', 'estacion' => 'cocina', 'sinonimos' => ['sandwich'], 'grupos' => [['Preparación', 0, 1, ['Frío', 'Caliente']]]],
    ],
    'Postres' => [
        ['nombre' => 'Torta de chocolate', 'estacion' => 'bar', 'presentaciones' => ['Porción', 'Entera']],
        ['nombre' => 'Cheesecake', 'estacion' => 'bar', 'presentaciones' => ['Porción', 'Entera']],
        ['nombre' => 'Empanada', 'estacion' => 'bar', 'grupos' => [['Relleno', 1, 1, ['Carne', 'Pollo', 'Queso']]]],
    ],
];

<?php

namespace App\Support;

use App\Enums\Permiso;
use App\Models\User;

/**
 * Menú de una empresa, agrupado por área y limitado a los permisos del usuario.
 */
class Menu
{
    /** Grupo, permiso, ruta, texto, icono y otras rutas que también lo marcan como activo. */
    private const ENLACES = [
        ['Servicio', Permiso::VerMesas, 'mesas', 'Mesas', 'mesa', []],
        ['Servicio', Permiso::VerMesas, 'pedidos', 'Pedidos', 'pedido', ['pedido', 'pedido.nuevo']],
        ['Servicio', Permiso::VerCocina, 'cocina', 'Cocina', 'cocina', ['cocina.estacion']],
        ['Servicio', Permiso::MarcarAgotados, 'agotados', 'Agotados', 'agotado', []],
        ['Caja', Permiso::OperarCaja, 'caja', 'Caja', 'caja', ['caja.corregir']],
        ['Caja', Permiso::OperarCaja, 'impresion', 'Impresión', 'impresora', []],
        ['Caja', Permiso::GestionarCajas, 'cierre', 'Cierre del día', 'candado', []],
        ['Caja', Permiso::VerComprobantes, 'control', 'Comprobantes', 'comprobante', []],
        ['Caja', Permiso::VerComprobantes, 'sunat', 'SUNAT', 'envio', []],
        ['Almacén', Permiso::GestionarStock, 'stock', 'Stock', 'stock', []],
        ['Almacén', Permiso::GestionarStock, 'insumos', 'Insumos', 'insumo', []],
        ['Almacén', Permiso::GestionarStock, 'compras', 'Compras', 'compra', []],
        ['Almacén', Permiso::GestionarStock, 'proveedores', 'Proveedores', 'proveedor', []],
        ['Almacén', Permiso::GestionarStock, 'kardex', 'Kardex', 'kardex', []],
        ['Carta', Permiso::VerCarta, 'carta', 'Carta', 'carta', []],
        ['Carta', Permiso::GestionarCarta, 'admin.carta', 'Editar carta', 'editar', ['admin.producto', 'admin.producto.nuevo', 'admin.importar']],
        ['Carta', Permiso::GestionarCarta, 'recetas', 'Recetas', 'receta', []],
        ['Carta', Permiso::GestionarCarta, 'admin.promociones', 'Promociones', 'promocion', []],
        ['Carta', Permiso::GestionarCarta, 'admin.estaciones', 'Estaciones', 'estacion', []],
        ['Gestión', Permiso::VerReportes, 'reportes', 'Reportes', 'reporte', []],
        ['Gestión', Permiso::GestionarCajas, 'piloto', 'Piloto', 'piloto', []],
        ['Gestión', Permiso::GestionarSalones, 'admin.salones', 'Salones', 'salon', []],
        ['Gestión', Permiso::GestionarUsuarios, 'admin.usuarios', 'Usuarios', 'usuarios', []],
        ['Gestión', Permiso::GestionarDispositivos, 'admin.dispositivos', 'Equipos', 'equipo', []],
        ['Gestión', Permiso::GestionarDispositivos, 'admin.app', 'App móvil', 'celular', []],
        ['Gestión', Permiso::GestionarDispositivos, 'admin.impresoras', 'Impresoras', 'impresora', []],
        ['Gestión', Permiso::ConfigurarFacturacion, 'admin.facturacion', 'Facturación', 'ajustes', []],
    ];

    /** Lo que se administra para la app de pedido y cobro. Lo demás se oculta con MENU_SOLO_APP. */
    private const PARA_LA_APP = [
        'agotados', 'caja', 'control', 'sunat', 'admin.carta', 'admin.promociones',
        'reportes', 'admin.usuarios', 'admin.dispositivos', 'admin.app', 'admin.facturacion',
    ];

    /**
     * Solo quita enlaces: las pantallas ocultas siguen existiendo, con sus permisos.
     */
    public static function soloApp(): bool
    {
        return (bool) config('app.menu_solo_app');
    }

    /**
     * @return array<string, list<array{ruta: string, texto: string, icono: string, activo: bool}>>
     */
    public function grupos(User $usuario): array
    {
        $grupos = [];

        foreach (self::ENLACES as [$grupo, $permiso, $ruta, $texto, $icono, $otras]) {
            if ((! self::soloApp() || in_array($ruta, self::PARA_LA_APP, true)) && $usuario->can($permiso->value)) {
                $grupos[$grupo][] = $this->enlace($ruta, $texto, $icono, $otras);
            }
        }

        return $grupos;
    }

    /**
     * @return list<array{ruta: string, texto: string, icono: string, activo: bool}>
     */
    public function personales(User $usuario): array
    {
        return array_values(array_filter([
            $usuario->rol() && ! self::soloApp() ? $this->enlace('guia', 'Guía', 'guia') : null,
            $usuario->rol()?->entraConPin() ? null : $this->enlace('cuenta', 'Mi cuenta', 'usuario'),
        ]));
    }

    /**
     * @return list<array{ruta: string, texto: string, icono: string, activo: bool}>
     */
    public function plataforma(): array
    {
        return [
            $this->enlace('plataforma.empresas', 'Empresas', 'salon'),
            $this->enlace('plataforma.vigilancia', 'Vigilancia', 'piloto'),
        ];
    }

    /**
     * @param  list<string>  $otras
     * @return array{ruta: string, texto: string, icono: string, activo: bool}
     */
    public function enlace(string $ruta, string $texto, string $icono, array $otras = []): array
    {
        return ['ruta' => $ruta, 'texto' => $texto, 'icono' => $icono, 'activo' => request()->routeIs($ruta, ...$otras)];
    }
}

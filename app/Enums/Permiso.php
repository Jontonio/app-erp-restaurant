<?php

namespace App\Enums;

enum Permiso: string
{
    case GestionarUsuarios = 'usuarios.gestionar';
    case GestionarDispositivos = 'dispositivos.gestionar';
    case GestionarCarta = 'carta.gestionar';
    case VerCarta = 'carta.ver';
    case GestionarSalones = 'salones.gestionar';
    case VerMesas = 'mesas.ver';
    case AtenderMesas = 'mesas.atender';
    /** Tomar pedidos para llevar y delivery, sin atender mesas. */
    case TomarSinMesa = 'pedidos.tomar-sin-mesa';
    case AnularPlatos = 'pedidos.anular-platos';
    case VerCocina = 'cocina.ver';
    case MarcarAgotados = 'carta.agotados';
    case GestionarStock = 'stock.gestionar';
    /** Abrir y cerrar su turno, cobrar, registrar gastos y retiros. */
    case OperarCaja = 'caja.operar';
    /** Crear cajas, ver y cerrar turnos de otros, descontar sin límite y cerrar el día. */
    case GestionarCajas = 'caja.gestionar';
    /** Ver, descargar y reenviar los comprobantes electrónicos. */
    case VerComprobantes = 'comprobantes.ver';
    /** Reportes de ventas, anulaciones, descuentos, caja, stock, costos y márgenes. */
    case VerReportes = 'reportes.ver';
    /** Régimen de IGV, clave SOL, certificado y series. Solo el dueño y el contador. */
    case ConfigurarFacturacion = 'facturacion.configurar';
}

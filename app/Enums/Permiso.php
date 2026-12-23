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
    case CerrarProvisional = 'pedidos.cerrar-provisional';
    case AnularPlatos = 'pedidos.anular-platos';
    case VerCocina = 'cocina.ver';
    case MarcarAgotados = 'carta.agotados';
}

<?php

namespace App\Enums;

use App\Support\Menu;

enum Rol: string
{
    case Dueno = 'dueno';
    case Contador = 'contador';
    case Administrador = 'administrador';
    case Cajero = 'cajero';
    case Mozo = 'mozo';
    case Cocina = 'cocina';
    case Almacenero = 'almacenero';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Dueno => 'Dueño',
            self::Contador => 'Contador',
            self::Administrador => 'Administrador de local',
            self::Cajero => 'Cajero',
            self::Mozo => 'Mozo',
            self::Cocina => 'Cocina, horno o bar',
            self::Almacenero => 'Almacenero',
        };
    }

    /**
     * El personal entra con PIN en un equipo vinculado; dueño, contador y administradores, con correo.
     */
    public function entraConPin(): bool
    {
        return ! in_array($this, [self::Dueno, self::Contador, self::Administrador], true);
    }

    /**
     * Con el sistema solo para la app, el local trabaja en el celular y al panel entran el dueño y el contador.
     */
    public function entraAlPanel(): bool
    {
        return ! Menu::soloApp() || in_array($this, [self::Dueno, self::Contador], true);
    }

    /**
     * Con el sistema solo para la app no se ofrecen los roles de cocina, almacén ni administrador de local.
     */
    public function seOfrece(): bool
    {
        return ! Menu::soloApp() || in_array($this, [self::Dueno, self::Contador, self::Cajero, self::Mozo], true);
    }

    /**
     * @return list<self>
     */
    public static function personal(): array
    {
        return array_values(array_filter(self::cases(), fn (self $rol): bool => $rol->entraConPin()));
    }

    /**
     * Roles que este rol puede dar a otros usuarios y cuyos usuarios puede editar.
     *
     * @return list<self>
     */
    public function rolesQueGestiona(): array
    {
        return match ($this) {
            self::Dueno => [self::Contador, self::Administrador, ...self::personal()],
            self::Administrador => self::personal(),
            default => [],
        };
    }

    /**
     * @return list<Permiso>
     */
    public function permisos(): array
    {
        return match ($this) {
            self::Dueno => [...self::Administrador->permisos(), Permiso::ConfigurarFacturacion],
            self::Administrador => [
                Permiso::GestionarUsuarios,
                Permiso::GestionarDispositivos,
                Permiso::GestionarCarta,
                Permiso::VerCarta,
                Permiso::GestionarSalones,
                Permiso::VerMesas,
                Permiso::AtenderMesas,
                Permiso::TomarSinMesa,
                Permiso::AnularPlatos,
                Permiso::VerCocina,
                Permiso::MarcarAgotados,
                Permiso::GestionarStock,
                Permiso::OperarCaja,
                Permiso::GestionarCajas,
                Permiso::VerComprobantes,
                Permiso::VerReportes,
            ],
            self::Contador => [Permiso::VerReportes, Permiso::VerComprobantes, Permiso::ConfigurarFacturacion],
            // La carta y las mesas muestran importes: cocina y almacén no las ven.
            self::Mozo => [Permiso::VerCarta, Permiso::VerMesas, Permiso::AtenderMesas],
            self::Cajero => [Permiso::VerCarta, Permiso::VerMesas, Permiso::TomarSinMesa, Permiso::OperarCaja],
            self::Cocina => [Permiso::VerCocina, Permiso::MarcarAgotados],
            self::Almacenero => [Permiso::GestionarStock],
        };
    }
}

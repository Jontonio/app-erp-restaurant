<?php

namespace App\Enums;

enum Rol: string
{
    case Dueno = 'dueno';
    case Administrador = 'administrador';
    case Cajero = 'cajero';
    case Mozo = 'mozo';
    case Cocina = 'cocina';
    case Almacenero = 'almacenero';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Dueno => 'Dueño',
            self::Administrador => 'Administrador de local',
            self::Cajero => 'Cajero',
            self::Mozo => 'Mozo',
            self::Cocina => 'Cocina, horno o bar',
            self::Almacenero => 'Almacenero',
        };
    }

    /**
     * El personal entra con PIN en un equipo vinculado; dueños y administradores, con correo.
     */
    public function entraConPin(): bool
    {
        return ! in_array($this, [self::Dueno, self::Administrador], true);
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
            self::Dueno => [self::Administrador, ...self::personal()],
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
                Permiso::VerReportes,
            ],
            // La carta y las mesas muestran importes: cocina y almacén no las ven.
            self::Mozo => [Permiso::VerCarta, Permiso::VerMesas, Permiso::AtenderMesas],
            self::Cajero => [Permiso::VerCarta, Permiso::VerMesas, Permiso::TomarSinMesa, Permiso::OperarCaja],
            self::Cocina => [Permiso::VerCocina, Permiso::MarcarAgotados],
            self::Almacenero => [Permiso::GestionarStock],
        };
    }
}

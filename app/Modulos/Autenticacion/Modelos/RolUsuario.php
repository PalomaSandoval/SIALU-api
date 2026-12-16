<?php

declare(strict_types=1);

namespace App\Modulos\Autenticacion\Modelos;

use InvalidArgumentException;

/**
 * Roles vigentes de SIALU (catcTiposUsuarios.Descripcion).
 *
 * - ADMINISTRADOR: acceso completo, incluida la administración de catálogos.
 * - LECTURA: solo lectura de la información operativa; requiere además el permiso
 *   READ_PERMISSION vigente en catdTiposUsuariosPermisos.
 */
final class RolUsuario
{
    public const ADMINISTRATOR = 'ADMINISTRADOR';

    public const READ_ONLY = 'LECTURA';

    /** Clave del permiso que habilita el acceso de consulta (catcPermisos.Clave, sin distinguir mayúsculas). */
    public const READ_PERMISSION = 'USUARIO_LECTURA';

    private function __construct() {}

    public static function normalize(
        string $role
    ): string {
        $role = strtoupper(
            trim($role)
        );

        // Mantiene válidas las sesiones iniciadas antes del cambio de clave en la BD.
        return $role === 'CONSULTA' ? self::READ_ONLY : $role;
    }

    public static function isValid(
        string $role
    ): bool {
        return in_array(
            self::normalize($role),
            self::all(),
            true
        );
    }

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [
            self::ADMINISTRATOR,
            self::READ_ONLY,
        ];
    }

    public static function ensureValid(
        string $role
    ): string {
        $role = self::normalize($role);

        if (! self::isValid($role)) {
            throw new InvalidArgumentException(
                sprintf(
                    'El rol "%s" no es válido.',
                    $role
                )
            );
        }

        return $role;
    }
}

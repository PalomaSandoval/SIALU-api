<?php

declare(strict_types=1);

namespace App\Models;

use InvalidArgumentException;

/**
 * Roles vigentes de SIALU (catcTiposUsuarios.Descripcion).
 *
 * - ADMINISTRADOR: acceso completo, incluida la administración de catálogos.
 * - CONSULTA: solo lectura de la información operativa; requiere además el permiso
 *   READ_PERMISSION vigente en catdTiposUsuariosPermisos.
 */
final class UserRole
{
    public const ADMINISTRATOR = 'ADMINISTRADOR';

    public const READ_ONLY = 'CONSULTA';

    /** Clave del permiso que habilita el acceso de consulta (catcPermisos.Clave, sin distinguir mayúsculas). */
    public const READ_PERMISSION = 'USUARIO_LECTURA';

    private function __construct() {}

    public static function normalize(
        string $role
    ): string {
        return strtoupper(
            trim($role)
        );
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

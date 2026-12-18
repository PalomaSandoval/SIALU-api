<?php

namespace App\Modulos\Catalogos\Referencias;

use App\Modulos\Autenticacion\Modelos\RolUsuario;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * SIALU must keep at least one administrator able to sign in (vigente, not blocked, with the ADMINISTRADOR role
 * vigente): without one, roles, permissions and users can only be repaired directly in SQL Server.
 *
 * An administrator cannot deactivate or demote their own account, but two administrators could deactivate or demote
 * each other at the same time (two API workers): both checks would see the other one still active. Every change that
 * can remove an administrator therefore takes the same exclusive application lock, inside the caller's transaction,
 * before reading the current state.
 */
class GuardiaAdministradores
{
    private const LOCK = 'SIALU:administradores';

    /** Must be called inside a transaction on the sqlsrv connection, before reading the user being changed. */
    public function lock(): void
    {
        $lock = DB::connection('sqlsrv')->selectOne("DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=?, @LockMode='Exclusive', @LockOwner='Transaction', @LockTimeout=10000; SELECT @r AS result", [self::LOCK]);
        if ((int) ($lock->result ?? -1) < 0) {
            throw new RuntimeException('No fue posible reservar la verificación de administradores.');
        }
    }

    /** True when the user currently counts as an active administrator. */
    public function isActiveAdministrator(array $user): bool
    {
        return (bool) ($user['Vigente'] ?? false) && ! (bool) ($user['Bloqueado'] ?? false)
            && $this->administratorRoleIds()->contains((int) ($user['IdTipoUsuario'] ?? 0));
    }

    /** Refuses (409) when no other active administrator would remain without $idUsuario. Call after lock(). */
    public function assertAnotherAdministrator(int $idUsuario): void
    {
        $others = DB::connection('sqlsrv')->table('dbo.catcUsuarios')
            ->whereIn('IdTipoUsuario', $this->administratorRoleIds()->all())
            ->where('Vigente', 1)->where('Bloqueado', 0)->where('IdUsuario', '<>', $idUsuario)
            ->count();
        abort_if($others < 1, 409, 'Debe quedar al menos un administrador vigente y no bloqueado.');
    }

    private function administratorRoleIds()
    {
        return DB::connection('sqlsrv')->table('dbo.catcTiposUsuarios')
            ->whereRaw('UPPER(LTRIM(RTRIM(Descripcion))) = ?', [RolUsuario::ADMINISTRATOR])->where('Vigente', 1)
            ->pluck('IdTipoUsuario')->map(fn ($id) => (int) $id);
    }
}

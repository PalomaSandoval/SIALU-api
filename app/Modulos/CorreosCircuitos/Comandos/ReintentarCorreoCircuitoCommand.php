<?php

namespace App\Modulos\CorreosCircuitos\Comandos;

use App\Modulos\CorreosCircuitos\ConfiguracionCorreos;
use App\Modulos\Integraciones\Ingesta\BaseDatosIngesta;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Devuelve un aviso FALLIDO o INCIERTO a la cola. El siguiente sialu:circuit-mail:notify lo envía (o lo concilia). */
class ReintentarCorreoCircuitoCommand extends Command
{
    protected $signature = 'sialu:circuit-mail:retry {id : IdCorreoSaliente} {--force : Permite reintentar un INCIERTO sin buzón para conciliar (puede duplicar el aviso)}';

    protected $description = 'Circuitos: vuelve a poner en cola un aviso fallido o incierto.';

    public function handle(ConfiguracionCorreos $config): int
    {
        $db = DB::connection(BaseDatosIngesta::name());
        $row = $db->table('dbo.movdCorreoSaliente')->where('IdCorreoSaliente', (int) $this->argument('id'))->first();
        if (! $row) {
            $this->error('No existe ese aviso.');

            return self::FAILURE;
        }
        if (! in_array($row->Estado, ['FALLIDO', 'INCIERTO'], true)) {
            $this->error("El aviso está {$row->Estado}; solo se reintentan FALLIDO o INCIERTO.");

            return self::FAILURE;
        }
        if ($row->Estado === 'INCIERTO' && ! $config->inboxEnabled() && ! $this->option('force')) {
            $this->error('Sin buzón habilitado no se puede comprobar si el envío anterior salió. Revise la carpeta Enviados de la cuenta y, si no está, use --force.');

            return self::FAILURE;
        }
        // Con el buzón habilitado, un aviso con intentos previos se busca primero en el buzón antes de reenviarse.
        $n = $db->update("UPDATE dbo.movdCorreoSaliente SET Estado = 'REINTENTO', ProximoIntento = SYSUTCDATETIME(),
                                 UltimoError = LEFT(CONCAT(N'Reintento manual. ', UltimoError), 1000)
                           WHERE IdCorreoSaliente = ? AND Estado = ?", [$row->IdCorreoSaliente, $row->Estado]);
        $this->info($n === 1 ? 'Aviso en cola de reintento.' : 'El aviso cambió de estado mientras tanto; no se modificó.');

        return $n === 1 ? self::SUCCESS : self::FAILURE;
    }
}

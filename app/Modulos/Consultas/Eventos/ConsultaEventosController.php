<?php
namespace App\Modulos\Consultas\Eventos;

use App\Http\Controllers\Controller;
use App\Modulos\Monitoreo\Amenazas\SeveridadAmenazas;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConsultaEventosController extends Controller
{
    public function index(Request $request, DescubrimientoZonasRed $discovery)
    {
        $data = $request->validate([
            'fuente_id' => ['sometimes', 'required', 'integer', 'min:1'], 'serial' => ['sometimes', 'required', 'string', 'max:100'],
            'vsys' => ['sometimes','required','string','max:100'],
            'zona' => ['sometimes', 'required', 'string', 'max:100'], 'tipo' => ['sometimes', 'required', 'in:THREAT,TRAFFIC'],
            'severidad' => ['sometimes', 'required', 'in:'.implode(',', SeveridadAmenazas::keys())], 'page' => ['sometimes', 'integer', 'min:1'],
            'subtipo' => ['sometimes', 'nullable', 'string', 'max:200'], 'amenaza' => ['sometimes', 'required', 'string', 'max:310'],
            'ip' => ['nullable', 'ip'], 'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => array_merge(['nullable', 'date_format:Y-m-d'], $request->filled('desde') ? ['after_or_equal:desde'] : []),
        ]);
        $to = ! empty($data['hasta'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', $data['hasta'], 'UTC')
            : CarbonImmutable::today('UTC');
        $from = ! empty($data['desde'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', $data['desde'], 'UTC')
            : $to->subDays(365);
        if ($from->greaterThan($to) || $from->diffInDays($to) > 365) {
            throw ValidationException::withMessages(['hasta' => 'El rango máximo es de 366 días.']);
        }
        $q = DB::connection('sqlsrv')->query()->fromSub($discovery->events(), 'v')
            ->leftJoin('dbo.catcAcciones as a', 'a.IdAccion', '=', 'v.IdAccion');
        foreach (['fuente_id' => 'v.IdFuente', 'serial' => 'v.Serial', 'vsys'=>'v.Vsys'] as $key => $column) {
            if (isset($data[$key])) $q->where($column, $data[$key]);
        }
        if (isset($data['tipo'])) $q->where('v.TipoEventoOrigen', $data['tipo']);
        if (isset($data['severidad'])) SeveridadAmenazas::filter($q, $data['severidad']);
        // An empty subtipo (stored as null) selects events without a subtype, as the threat view lists them.
        if (array_key_exists('subtipo', $data)) SeveridadAmenazas::filterSubtype($q, $data['subtipo']);
        if (isset($data['amenaza']) && !SeveridadAmenazas::filterThreat(SeveridadAmenazas::joinThreat($q), $data['amenaza'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['amenaza' => 'El identificador de amenaza no es válido.']);
        }
        if (isset($data['zona'])) $q->where(fn ($query) => $query->where('v.ZonaOrigen', $data['zona'])->orWhere('v.ZonaDestino', $data['zona']));
        if (!empty($data['ip'])) $q->where(fn ($query) => $query->where('v.IPOrigen', $data['ip'])->orWhere('v.IPDestino', $data['ip']));
        $q->where('v.FechaEvento', '>=', $from->format('Y-m-d').' 00:00:00');
        $q->where('v.FechaEvento', '<', $to->addDay()->format('Y-m-d'));
        $rows = $q->orderByDesc('v.FechaEvento')->orderByDesc('v.IdEvento')->paginate(50, ['v.*', 'a.Nombre as Accion'], 'page', $data['page'] ?? 1);
        return response()->json(['data' => $rows->items(), 'total' => $rows->total(), 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]);
    }
}

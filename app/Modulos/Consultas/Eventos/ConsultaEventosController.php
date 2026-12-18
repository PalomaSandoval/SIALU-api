<?php
namespace App\Modulos\Consultas\Eventos;

use App\Http\Controllers\Controller;
use App\Modulos\Monitoreo\Amenazas\SeveridadAmenazas;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Event query. Dates are whole UTC days and every query is bounded (at most MAX_DAYS days), so the range actually
 * applied is always returned in `rango`:
 * - desde and hasta: that range;
 * - only desde: from desde to desde + 365 days (never past today), so any valid historical period can be browsed;
 * - only hasta: the MAX_DAYS days ending on hasta;
 * - neither: the MAX_DAYS days ending today (`origen` = por_defecto).
 * Dates before MIN_DATE or after tomorrow (UTC) are rejected before SQL Server is queried, and only the first
 * MAX_PAGE pages (MAX_PAGE × PER_PAGE rows) can be browsed: deeper offsets cost as much as the whole range.
 */
class ConsultaEventosController extends Controller
{
    public const MIN_DATE = '2000-01-01';

    public const MAX_DAYS = 366;

    public const PER_PAGE = 50;

    public const MAX_PAGE = 200;

    /** Validation rules of an optional UTC day (desde/hasta) within the dates SIALU can hold. */
    public static function dayRules(): array
    {
        return ['nullable', 'date_format:Y-m-d', 'after:'.CarbonImmutable::createFromFormat('!Y-m-d', self::MIN_DATE, 'UTC')->subDay()->format('Y-m-d'),
            'before_or_equal:'.CarbonImmutable::today('UTC')->addDay()->format('Y-m-d')];
    }

    public static function dayMessages(): array
    {
        $latest = CarbonImmutable::today('UTC')->addDay()->format('Y-m-d');

        return [
            'desde.after' => 'La fecha inicial debe ser igual o posterior al '.self::MIN_DATE.'.',
            'hasta.after' => 'La fecha final debe ser igual o posterior al '.self::MIN_DATE.'.',
            'desde.before_or_equal' => "La fecha inicial no puede ser posterior al {$latest} (UTC).",
            'hasta.before_or_equal' => "La fecha final no puede ser posterior al {$latest} (UTC).",
            'hasta.after_or_equal' => 'La fecha final debe ser igual o posterior a la inicial.',
            'page.max' => 'Solo se pueden recorrer las primeras '.self::MAX_PAGE.' páginas. Acota el rango de fechas o agrega filtros.',
        ];
    }

    /**
     * @return array{desde: CarbonImmutable, hasta: CarbonImmutable, origen: string}
     *
     * @throws ValidationException when the range exceeds MAX_DAYS days
     */
    public static function range(?string $desde, ?string $hasta): array
    {
        $today = CarbonImmutable::today('UTC');
        $from = $desde ? CarbonImmutable::createFromFormat('!Y-m-d', $desde, 'UTC') : null;
        $to = $hasta ? CarbonImmutable::createFromFormat('!Y-m-d', $hasta, 'UTC') : null;
        $origin = $from && $to ? 'solicitado' : ($from || $to ? 'completado' : 'por_defecto');
        if ($from === null && $to === null) {
            $to = $today;
        }
        if ($to === null) {
            $to = $from->addDays(self::MAX_DAYS - 1)->min($today->max($from));
        }
        $from ??= $to->subDays(self::MAX_DAYS - 1);
        if ($from->greaterThan($to) || $from->diffInDays($to) > self::MAX_DAYS - 1) {
            throw ValidationException::withMessages(['hasta' => 'El rango máximo es de '.self::MAX_DAYS.' días.']);
        }

        return ['desde' => $from, 'hasta' => $to, 'origen' => $origin];
    }

    public function index(Request $request, DescubrimientoZonasRed $discovery)
    {
        $data = $request->validate([
            'fuente_id' => ['sometimes', 'required', 'integer', 'min:1'], 'serial' => ['sometimes', 'required', 'string', 'max:100'],
            'vsys' => ['sometimes','required','string','max:100'],
            'zona' => ['sometimes', 'required', 'string', 'max:100'], 'tipo' => ['sometimes', 'required', 'in:THREAT,TRAFFIC'],
            'severidad' => ['sometimes', 'required', 'in:'.implode(',', SeveridadAmenazas::keys())], 'page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PAGE],
            'subtipo' => ['sometimes', 'nullable', 'string', 'max:200'], 'amenaza' => ['sometimes', 'required', 'string', 'max:310'],
            'ip' => ['nullable', 'ip'], 'desde' => self::dayRules(),
            'hasta' => array_merge(self::dayRules(), $request->filled('desde') ? ['after_or_equal:desde'] : []),
        ], self::dayMessages());
        ['desde' => $from, 'hasta' => $to, 'origen' => $origin] = self::range($data['desde'] ?? null, $data['hasta'] ?? null);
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
        $rows = $q->orderByDesc('v.FechaEvento')->orderByDesc('v.IdEvento')->paginate(self::PER_PAGE, ['v.*', 'a.Nombre as Accion'], 'page', $data['page'] ?? 1);
        return response()->json(['data' => $rows->items(), 'total' => $rows->total(), 'page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(), 'max_page' => self::MAX_PAGE,
            'rango' => ['desde' => $from->format('Y-m-d'), 'hasta' => $to->format('Y-m-d'), 'origen' => $origin, 'max_dias' => self::MAX_DAYS]]);
    }
}

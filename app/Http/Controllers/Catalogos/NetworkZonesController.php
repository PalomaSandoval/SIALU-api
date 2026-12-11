<?php
namespace App\Http\Controllers\Catalogos;

use App\Http\Controllers\Controller;
use App\Services\Catalogos\NetworkZoneDiscovery;

class NetworkZonesController extends Controller
{
    public function index(NetworkZoneDiscovery $discovery)
    {
        $rows = $discovery->zones()->orderBy('Fuente')->orderBy('z.Serial')->orderBy('z.Zona')
            ->get(['z.IdFuente', 'z.Fuente', 'z.Serial', 'z.Vsys', 'z.Zona']);
        return response()->json(['data' => $rows->map(fn ($row) => [
            'fuente_id' => (int) $row->IdFuente, 'fuente' => $row->Fuente, 'serial' => $row->Serial,
            'vsys' => $row->Vsys, 'zona' => $row->Zona, 'nombre' => $row->Zona, 'descripcion' => '',
        ])->all()]);
    }
}

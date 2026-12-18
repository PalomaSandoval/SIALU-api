<?php
namespace App\Modulos\Catalogos\Activos;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class IdentidadesRedController extends Controller
{
    private const DEFINITIONS=[
        'identificadores-activo'=>['table'=>'catdActivoIdentificadorFuente','id'=>'IdActivoIdentificador','fields'=>['activo_id'=>'IdActivo','fuente_id'=>'IdFuente','tipo'=>'TipoIdentificador','valor'=>'ValorIdentificador','inicio'=>'FechaInicio','fin'=>'FechaFin']],
        'asignaciones-ip'=>['table'=>'catdActivoIP','id'=>'IdActivoIP','fields'=>['activo_id'=>'IdActivo','ip'=>'DireccionIP','inicio'=>'FechaInicio','fin'=>'FechaFin']],
    ];
    private function stored(mixed $date): ?string { return $date===null?null:\Carbon\CarbonImmutable::parse($date,'UTC')->format('Y-m-d H:i:s.v'); }
    private function definition(string $identity): array { abort_unless(isset(self::DEFINITIONS[$identity]),404); return self::DEFINITIONS[$identity]; }
    private function present(string $identity, object $row): array {
        $def=$this->definition($identity); $result=['id'=>(int)$row->{$def['id']},'vigente'=>isset($row->Vigente)?(bool)$row->Vigente:true];
        foreach($def['fields'] as $field=>$column) $result[$field]=str_ends_with($field,'_id') ? ($row->$column===null?null:(int)$row->$column) : ($row->$column ?? '');
        return $result;
    }
    public function index(string $identity) {
        $def=$this->definition($identity);
        return response()->json(['data'=>DB::connection('sqlsrv')->table('dbo.'.$def['table'])->orderBy($def['id'])->get()->map(fn($r)=>$this->present($identity,$r))->all()]);
    }
    public function store(Request $request,string $identity) { return $this->save($request,$identity); }
    public function update(Request $request,int $id,string $identity) { return $this->save($request,$identity,$id); }
    private function save(Request $request,string $identity,?int $id=null) {
        $def=$this->definition($identity);
        $rules=match($identity) {
            'identificadores-activo'=>['activo_id'=>['required','integer','min:1'],'fuente_id'=>['required','integer','min:1'],'tipo'=>['required','string','max:30'],'valor'=>['required','string','max:200'],'inicio'=>['nullable','date'],'fin'=>array_merge(['nullable','date'],$request->filled('inicio')?['after:inicio']:[])],
            'asignaciones-ip'=>['activo_id'=>['required','integer','min:1'],'ip'=>['required','ip'],'inicio'=>['required','date'],'fin'=>['nullable','date','after:inicio']],
        };
        $data=$request->validate($rules); $db=DB::connection('sqlsrv');
        $result=$db->transaction(function() use($def,$data,$db,$identity,$id) {
            $lock=$db->selectOne("DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource='SIALU:network-identities', @LockMode='Exclusive', @LockOwner='Transaction', @LockTimeout=10000; SELECT @r result");
            abort_if((int)$lock->result<0,503);
            $old=$id===null?null:$db->table('dbo.'.$def['table'])->where($def['id'],$id)->lockForUpdate()->first();
            abort_if($id!==null&&!$old,404);
            $values=[];
            foreach($def['fields'] as $field=>$column) $values[$column]=isset($data[$field])&&is_string($data[$field])?trim($data[$field]):($data[$field]??null);
            foreach($values as $column=>$value) if(is_string($value) && $value==='' && !in_array($column,['Descripcion','FechaInicio','FechaFin'],true)) throw ValidationException::withMessages(['nombre'=>'Los campos obligatorios no pueden contener solo espacios.']);
            foreach(['fuente_id'=>['catcFuentes','IdFuente'],'activo_id'=>['catdActivos','IdActivo']] as $field=>[$table,$column]) {
                if (!isset($data[$field])) continue;
                $related=$db->table('dbo.'.$table)->where($column,$data[$field])->sharedLock()->first();
                if (!$related || (!$related->Vigente && (int)($old->$column??0)!==(int)$data[$field])) throw ValidationException::withMessages([$field=>'Selecciona un registro vigente.']);
            }
            if($identity==='identificadores-activo') {
                // Update: an omitted inicio/fin keeps the stored date (it never reopens a closed interval); an explicit
                // null or "" clears it.
                foreach(['FechaInicio'=>'inicio','FechaFin'=>'fin'] as $column=>$field)$values[$column]=$old&&!array_key_exists($field,$data)?$this->stored($old->$column):(empty($data[$field])?null:\Carbon\CarbonImmutable::parse($data[$field],'UTC')->utc()->format('Y-m-d H:i:s.v'));
                if($values['FechaInicio']!==null&&$values['FechaFin']!==null&&$values['FechaFin']<=$values['FechaInicio'])throw ValidationException::withMessages(['fin'=>'La fecha final debe ser posterior a la inicial.']);
                if($old) foreach(['IdActivo','IdFuente','TipoIdentificador','ValorIdentificador'] as $column)if((string)$old->$column!==(string)$values[$column])abort(409,'Cierra el intervalo y crea otra asociación para cambiar la identidad.');
                $q=$db->table('dbo.catdActivoIdentificadorFuente')->where('IdFuente',$values['IdFuente'])->where('TipoIdentificador',$values['TipoIdentificador'])->where('ValorIdentificador',$values['ValorIdentificador']);
                if($id!==null)$q->where('IdActivoIdentificador','<>',$id);
                if($values['FechaFin']!==null)$q->where(fn($q)=>$q->whereNull('FechaInicio')->orWhere('FechaInicio','<',$values['FechaFin']));
                if($values['FechaInicio']!==null)$q->where(fn($q)=>$q->whereNull('FechaFin')->orWhere('FechaFin','>',$values['FechaInicio']));
                if($q->lockForUpdate()->exists())throw ValidationException::withMessages(['valor'=>'El identificador tiene una asociación superpuesta.']);
                $values['Vigente']=$values['FechaFin']===null?1:0;
            }
            if ($identity==='asignaciones-ip') {
                $values['DireccionIP']=inet_ntop(inet_pton($data['ip']));
                $hex=bin2hex(inet_pton($data['ip']));
                $values['IPBin']=DB::raw("CONVERT(varbinary(16),'".$hex."',2)");
                $values['FechaInicio']=\Carbon\CarbonImmutable::parse($data['inicio'],'UTC')->utc()->format('Y-m-d H:i:s.v');
                $values['FechaFin']=$old&&!array_key_exists('fin',$data)?$this->stored($old->FechaFin):(empty($data['fin'])?null:\Carbon\CarbonImmutable::parse($data['fin'],'UTC')->utc()->format('Y-m-d H:i:s.v'));
                // Existing historical identity is immutable; only close an interval or assign a previously unknown context.
                if ($old && ((int)$old->IdActivo!==(int)$data['activo_id'] || inet_pton($old->DireccionIP)!==inet_pton($data['ip']) || \Carbon\CarbonImmutable::parse($old->FechaInicio,'UTC')->format('Y-m-d H:i:s.v')!==$values['FechaInicio'] || ($old->FechaFin!==null&&\Carbon\CarbonImmutable::parse($old->FechaFin,'UTC')->format('Y-m-d H:i:s.v')!==$values['FechaFin']))) abort(409,'La identidad histórica no se sobrescribe. Cierra el intervalo y crea una nueva asignación.');
                $overlap=$db->table('dbo.catdActivoIP')->whereRaw('IPBin=CONVERT(varbinary(16),?,2)',[$hex]);
                if($id!==null)$overlap->where('IdActivoIP','<>',$id);
                if($values['FechaFin']!==null)$overlap->where('FechaInicio','<',$values['FechaFin']);
                $overlap->where(fn($q)=>$q->whereNull('FechaFin')->orWhere('FechaFin','>',$values['FechaInicio']));
                if($overlap->lockForUpdate()->exists()) throw ValidationException::withMessages(['ip'=>'La IP tiene una asignación superpuesta.']);
                if($id===null)$values+=['EsPrincipal'=>0,'Vigente'=>1];
            }
            if($id===null)$id=$db->table('dbo.'.$def['table'])->insertGetId($values,$def['id']);
            else $db->table('dbo.'.$def['table'])->where($def['id'],$id)->update($values);
            return $this->present($identity,$db->table('dbo.'.$def['table'])->where($def['id'],$id)->first());
        });
        return response()->json(['data'=>$result],$id===null?201:200);
    }
}

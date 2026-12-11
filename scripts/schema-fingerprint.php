<?php

/**
 * Huella del esquema de una base SIALU, de solo lectura. Sirve para comprobar que un esquema inicial reconstruido
 * reproduce la base real (ver database/README.md).
 *
 *   php scripts/schema-fingerprint.php [--database=SIALU_VERIFY] [--json=archivo.json]
 *
 * Sin --database usa la conexión de .env. Imprime un SHA-256 por objeto y uno global; dos bases con el mismo esquema
 * dan la misma huella global. Con --json guarda el detalle para compararlo con `fc` o `diff`.
 */
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$options = getopt('', ['database::', 'json::']);
try {
    if (! empty($options['database'])) {
        if (! preg_match('/^[A-Za-z0-9_]{1,128}$/', $options['database'])) throw new InvalidArgumentException('Nombre de base inválido.');
        config(['database.connections.sqlsrv.database' => $options['database']]);
    }
    $db = Illuminate\Support\Facades\DB::connection('sqlsrv');
    // Filas por posición: las expresiones sin alias no deben colapsar en una sola clave.
    $rows = fn (string $sql) => array_map(fn ($r) => array_map(fn ($v) => $v === null ? null : (string) $v, $r),
        $db->getPdo()->query($sql)->fetchAll(PDO::FETCH_NUM));
    // Sin fechas ni nombres generados por el sistema (PK__/DF__…): solo lo que define el esquema.
    $sections = [
        'columnas' => "SELECT OBJECT_SCHEMA_NAME(c.object_id)+'.'+OBJECT_NAME(c.object_id), c.column_id, c.name, TYPE_NAME(c.user_type_id), c.max_length, c.precision, c.scale,
            c.is_nullable, c.is_identity, c.collation_name, cc.definition, dc.definition
            FROM sys.columns c JOIN sys.tables t ON t.object_id=c.object_id AND t.is_ms_shipped=0
            LEFT JOIN sys.computed_columns cc ON cc.object_id=c.object_id AND cc.column_id=c.column_id
            LEFT JOIN sys.default_constraints dc ON dc.object_id=c.default_object_id
            WHERE OBJECT_NAME(c.object_id)<>'sysdiagrams' ORDER BY 1,2",
        'indices' => "SELECT OBJECT_NAME(i.object_id), CASE WHEN EXISTS (SELECT 1 FROM sys.key_constraints k WHERE k.parent_object_id=i.object_id AND k.unique_index_id=i.index_id AND k.is_system_named=1) THEN '(nombre del sistema)' ELSE i.name END, i.type_desc, i.is_unique, i.is_primary_key, i.has_filter, i.filter_definition, ds.name,
            (SELECT STRING_AGG(COL_NAME(ic.object_id, ic.column_id)+CASE WHEN ic.is_descending_key=1 THEN ' DESC' ELSE '' END+CASE WHEN ic.is_included_column=1 THEN ' INC' ELSE '' END, ',') WITHIN GROUP (ORDER BY ic.is_included_column, ic.key_ordinal, ic.column_id)
             FROM sys.index_columns ic WHERE ic.object_id=i.object_id AND ic.index_id=i.index_id)
            FROM sys.indexes i JOIN sys.tables t ON t.object_id=i.object_id AND t.is_ms_shipped=0 JOIN sys.data_spaces ds ON ds.data_space_id=i.data_space_id
            WHERE i.type>0 AND OBJECT_NAME(i.object_id)<>'sysdiagrams' ORDER BY 1,2",
        'restricciones' => "SELECT OBJECT_NAME(o.parent_object_id), CASE WHEN COALESCE(k.is_system_named, ck.is_system_named, f.is_system_named, 0)=1 THEN '(nombre del sistema)' ELSE o.name END, o.type_desc, COALESCE(ck.definition, ''),
            COALESCE((SELECT OBJECT_NAME(fk.referenced_object_id)+':'+fk.delete_referential_action_desc+':'+fk.update_referential_action_desc+':'+CAST(fk.is_disabled AS varchar)
             FROM sys.foreign_keys fk WHERE fk.object_id=o.object_id), '')
            FROM sys.objects o LEFT JOIN sys.check_constraints ck ON ck.object_id=o.object_id
            LEFT JOIN sys.key_constraints k ON k.object_id=o.object_id LEFT JOIN sys.foreign_keys f ON f.object_id=o.object_id
            WHERE o.type IN ('C','F','UQ','PK') AND o.is_ms_shipped=0 AND OBJECT_NAME(o.parent_object_id)<>'sysdiagrams' ORDER BY 1,2",
        'modulos' => "SELECT o.name, o.type_desc, CONVERT(char(64), HASHBYTES('SHA2_256', REPLACE(REPLACE(m.definition, CHAR(13), ''), CHAR(10), '')), 2), m.uses_ansi_nulls, m.uses_quoted_identifier
            FROM sys.sql_modules m JOIN sys.objects o ON o.object_id=m.object_id WHERE o.is_ms_shipped=0 AND o.name NOT LIKE 'sp_%diagram%' AND o.name<>'fn_diagramobjects' ORDER BY 1",
        'particiones' => "SELECT pf.name, pf.boundary_value_on_right, (SELECT STRING_AGG(CONVERT(varchar(30), rv.value, 126), ',') WITHIN GROUP (ORDER BY rv.boundary_id) FROM sys.partition_range_values rv WHERE rv.function_id=pf.function_id),
            (SELECT STRING_AGG(ps.name, ',') FROM sys.partition_schemes ps WHERE ps.function_id=pf.function_id) FROM sys.partition_functions pf ORDER BY 1",
        'principales_y_permisos' => "SELECT pr.name, pr.type_desc, COALESCE(p.permission_name, ''), COALESCE(p.state_desc, ''), COALESCE(OBJECT_NAME(p.major_id), ''), COALESCE(COL_NAME(p.major_id, p.minor_id), '')
            FROM sys.database_principals pr LEFT JOIN sys.database_permissions p ON p.grantee_principal_id=pr.principal_id AND p.class=1
            WHERE pr.principal_id>4 AND pr.is_fixed_role=0 AND pr.name NOT LIKE '##%' ORDER BY 1,3,5,6",
        'versiones' => 'SELECT Version FROM dbo.SialuSchemaChanges ORDER BY Version',
    ];
    $detail = [];
    foreach ($sections as $name => $sql) {
        $detail[$name] = $rows($sql);
    }
    $total = hash('sha256', json_encode($detail, JSON_THROW_ON_ERROR));
    echo 'Base: '.$db->selectOne('SELECT @@SERVERNAME s')->s.'/'.$db->getDatabaseName().PHP_EOL;
    foreach ($detail as $name => $data) {
        printf("%-24s %5d  %s\n", $name, count($data), hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)));
    }
    echo 'Huella global: '.$total.PHP_EOL;
    if (! empty($options['json'])) {
        file_put_contents($options['json'], json_encode($detail, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        echo 'Detalle: '.$options['json'].PHP_EOL;
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}

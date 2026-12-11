<?php

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$db = Illuminate\Support\Facades\DB::connection('sqlsrv');
$db->getPdo()->setAttribute(PDO::SQLSRV_ATTR_QUERY_TIMEOUT, 180);
$columns = $db->select(<<<'SQL'
SELECT s.name AS schema_name, t.name AS table_name, c.name AS column_name,
       c.is_nullable, c.is_computed, ty.name AS type_name,
       CASE WHEN dc.object_id IS NULL THEN 0 ELSE 1 END AS has_default
FROM sys.tables t
JOIN sys.schemas s ON s.schema_id = t.schema_id
JOIN sys.columns c ON c.object_id = t.object_id
JOIN sys.types ty ON ty.user_type_id = c.user_type_id
LEFT JOIN sys.default_constraints dc ON dc.object_id = c.default_object_id
WHERE t.is_ms_shipped = 0
ORDER BY s.name, t.name, c.column_id
SQL);

$tables = [];
foreach ($columns as $column) {
    $tables[$column->schema_name.'.'.$column->table_name][] = $column;
}
$result = [];
foreach ($tables as $table => $cols) {
    [$schema, $name] = explode('.', $table, 2);
    $quote = static fn (string $v): string => '['.str_replace(']', ']]', $v).']';
    $nullable = array_values(array_filter($cols, static fn ($c): bool => (bool) $c->is_nullable && ! (bool) $c->is_computed));
    $expressions = ['COUNT_BIG(*) AS row_count'];
    foreach ($nullable as $i => $column) {
        $expressions[] = 'MAX(CASE WHEN '.$quote($column->column_name).' IS NOT NULL THEN 1 ELSE 0 END) AS '.$quote('c'.$i);
    }
    $sql = 'SELECT '.implode(', ', $expressions).' FROM '.$quote($schema).'.'.$quote($name);
    $counts = (array) $db->selectOne($sql);
    $result[$table] = [
        'rows' => (int) $counts['row_count'],
        'nullable' => count($nullable),
        'all_null' => array_values(array_map(
            static fn ($i): array => ['column' => $nullable[$i]->column_name, 'type' => $nullable[$i]->type_name, 'default' => (bool) $nullable[$i]->has_default],
            array_filter(array_keys($nullable), static fn ($i): bool => $counts['c'.$i] === null || (int) $counts['c'.$i] === 0)
        )),
    ];
    fwrite(STDERR, $table.' done'.PHP_EOL);
}
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;

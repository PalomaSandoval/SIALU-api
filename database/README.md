# Esquema de SIALU

Los archivos numerados de `migrations/` describen cambios incrementales de SQL Server. Cada migración aplicada tiene su script correspondiente en `scripts/`. No vuelva a ejecutar migraciones antiguas sobre una base que ya las recibió.

Para el módulo de avisos de circuitos, aplique en orden:

```powershell
php scripts/migrate-circuit-mail.php --check
php scripts/migrate-circuit-mail.php --apply
php scripts/migrate-circuit-mail-html.php --check
php scripts/migrate-circuit-mail-html.php --apply
php scripts/migrate-circuit-mail-outbound-only.php --check
php scripts/migrate-circuit-mail-outbound-only.php --apply
```

`--check` valida dentro de una transacción que se revierte. La migración 047 crea las tablas originales, incluida la recepción de mensajes; la 048 añade `movdCorreoSaliente.CuerpoHtml`; la 049 exige que `movdCorreoEntrante` esté vacía y retira esa tabla y `movdCorreoBuzon`. El código actual solo requiere las tablas salientes.

Para mostrar y guardar el nombre de responsable y la dirección de cada circuito, y copiarlos a los avisos de caída y recuperación, aplique la migración 051 antes de usar la versión nueva de la API:

```powershell
php scripts/migrate-circuit-responsible-address.php --check
php scripts/migrate-circuit-responsible-address.php --apply
```

La migración conserva los registros existentes. Si las columnas ya se agregaron manualmente a `catdCircuitos`, añade únicamente las que falten y actualiza los procedimientos. También agrega esos campos opcionales a `movdIncidenteCircuitoDetalle` para conservar los datos del circuito tal como estaban cuando se detectó el incidente.

Después de aplicar el esquema en una instalación que ejecuta `SialuScheduler`, revise `scripts/windows-service/grant-scheduler-sql.sql` para conceder a la cuenta del servicio acceso a las tablas salientes. Compruebe el módulo con `php artisan sialu:circuit-mail:check --no-smtp --no-imap` antes de habilitar el envío.

La migración 050 retira la tabla de alertas de Orion y su equivalencia de severidad, que no participan en los eventos DOWN/UP ni en los correos de circuitos. `php scripts/migrate-retire-orion-alerts.php --check` ensaya el cambio con `ROLLBACK`; `--apply` guarda las filas en `storage/app/audit-backups` antes de eliminar la tabla. La migración 016 permanece como registro histórico del esquema original; no debe repetirse tras aplicar la 050.

# Base de datos SIALU

SQL Server (`DESKTOP-36O2DIJ/SIALU`, nivel de compatibilidad 170). No se usan migraciones de Laravel: los cambios de
esquema son archivos `.sql` numerados en `migrations/`; los que necesitan comprobaciones o un contexto de sesión se
ejecutan con un script de `scripts/`. `dbo.SialuSchemaChanges` registra solo las versiones que declara cada script.

Estado al 2026-12-11: 001–042 aplicadas en la única base conocida, con 13 versiones registradas en
`SialuSchemaChanges`. Huella del esquema: `php scripts/schema-fingerprint.php`.

## Por qué hoy no se puede instalar una base nueva desde el repositorio

1. **No existe un esquema base.** Las migraciones parten de tablas, funciones, procedimientos, la partición
   `pfEventosFecha`/`psEventosFecha`, los roles y los datos de catálogo que ya existían en SQL Server. El instalador
   (`database/instalar_catalogos.sql`, `database/schema/BD_SIALU_2026-10-21.sql` y `database/procedures/`) se retiró
   en el commit `99d1f00` y era anterior a la mitad de las migraciones.
2. **La base cambió fuera de las migraciones.** Ninguna migración elimina `catdZonaPresentacion` (creada en 008) ni las
   columnas `VersionFuente`, `Responsable`, `DiasRetencionRaw` y `DiasRetencionEventos` de `catcFuentes`, y aun así
   no existen. Ejecutar 001–042 en orden no llega al estado real.
3. **Hay migraciones que solo valían para esta base en un momento dado.** 015, 017 y 018 exigen un inventario cerrado de
   objetos, y `scripts/migrate-asset-types.php` exige exactamente 168 activos. 015 a 021 abortan fuera de la
   transacción de su script, y 016 y 019 requieren `SESSION_CONTEXT(N'SialuOrionSourceId')`.
4. **Algunas migraciones crean algo que una posterior borra.** Por ejemplo: 006/008/012/014 contra 029/033, 020 contra
   034 (034 borra datos históricos) y 009 contra 035.
5. **El registro de versiones está incompleto.** 001, 006, 007, 011, 022–038 y 040 no dejan versión propia, así que no se puede saber
   desde la base qué archivos se aplicaron.
6. **Faltan los datos mínimos.** El volcado de esquema no lleva datos, y ninguna migración carga fuentes, severidades,
   equivalencias, acciones, tipos de usuario, permisos ni el primer administrador.

Las migraciones 001–037 se conservan como historial hasta que el esquema inicial esté verificado (ver el plan más
abajo). Para una base nueva no sirven, y la única base conocida ya las tiene aplicadas.

## Inventario de migraciones

| Archivos | Cómo se aplicaban | Versión registrada | Situación |
|---|---|---|---|
| 001, 006, 007, 011 | `sqlcmd` | — | Aplicadas; lo que crean 006 y 007 se retiró después |
| 008–010, 012 | Versión anterior de `scripts/migrate-catalogs.php` (commit `4ce9b04`) | `catalog-integrity-2026-10-26-v1` | Aplicadas; lo que crean 008 y 012 se retiró después |
| 013–015 | `scripts/migrate-catalogs.php` | `catalog-canonical-ip-v2`, `catalog-interfaces-v3`, `catalog-retire-institutional-units-v4` | Aplicadas; el script exige la versión de 009 |
| 016 | `scripts/migrate-orion-alerts.php` | `orion-alerts-v1` | Aplicada |
| 017 | `scripts/migrate-asset-criticality.php` | `retire-asset-criticality-v1` | Aplicada (respaldo en `storage/app/audit-backups`) |
| 018 | `scripts/migrate-asset-types.php` | `retire-asset-types-v1` | Aplicada; exige 168 activos |
| 019 | `scripts/migrate-orion-status.php` | `orion-node-status-v1` | Aplicada |
| 020 | `scripts/migrate-monthly-availability.php` | `orion-monthly-availability-v1` | Aplicada; tablas retiradas en 034 |
| 021 | `scripts/migrate-monthly-availability-v2.php` | `orion-monthly-availability-v2` | Aplicada; tablas vigentes |
| 022, 024–027 | `scripts/install-orion-*.php` | — | Aplicadas; definen los procedimientos vigentes de circuitos |
| 028–038 | `sqlcmd` | — | Aplicadas |
| 039 | `scripts/migrate-asset-metadata-cleanup.php` | `asset-metadata-cleanup-2026-12-11-v1` | Aplicada |
| 040 | `sqlcmd` (transacción propia) | — | Aplicada; idempotente |
| 041 | `scripts/migrate-unused-catalog-fields.php` | `retire-unused-catalog-fields-2026-12-11-v1` | Aplicada; reescribe `sp_catcFuentes` y `sp_catcUsuarios` |
| 042 | `scripts/migrate-user-extension.php` | `retire-user-extension-2026-12-11-v1` | Aplicada; reescribe `sp_catcUsuarios` |
| 043 | `scripts/migrate-role-display-name.php` | `role-display-name-2026-12-14-v1` | Aplicada; agrega `catcTiposUsuarios.NombreVisible` y reescribe `sp_catcTiposUsuarios` |

No hay archivo 002–005 ni 023.

### Revisión de 038–042

- **Orden:** 038 → 039 → 040 → 041 → 042. 042 exige que `catcUsuarios.IdArea` ya no exista, es decir, que 041 esté
  aplicada.
- **Reaplicación:** 039, 041 y 042 rechazan una segunda ejecución con `THROW` antes de cambiar nada. 038 aborta
  porque las columnas ya no existen. 040 solo completa usuarios sin último acceso.
- **Validación del 2026-12-11** (dentro de una transacción con ROLLBACK):
  - Las columnas, claves e índices retirados ya no existen.
  - `sp_refreshsqlmodule` compila `sp_catcFuentes`, `sp_catcUsuarios`, `sp_catdActivos`,
    `sp_MantenerProveedorServicio`, `sp_movcSesiones` y `vwEventosDetalle`.
  - `sp_catcFuentes` ya no referencia columnas inexistentes: el catálogo de fuentes lista, consulta, actualiza y
    rechaza altas inactivas.
  - El catálogo de usuarios, el inicio de sesión (`sp_catcUsuarios` acción 7), los activos y las sesiones responden.
- **Observación sobre 042:** a diferencia de 038, 039 y 041, no comprueba que la columna esté vacía ni guarda un
  respaldo antes de borrar `catcUsuarios.Extension`, que era `NOT NULL`. Los valores de extensión se perdieron al
  aplicarla. Las próximas migraciones que borren columnas con datos deben respaldarlos o comprobar que están vacías.

## Actualizar una instalación existente

1. Respaldar la base (`BACKUP DATABASE`).
2. Ver qué versiones tiene: `SELECT Version FROM dbo.SialuSchemaChanges`.
3. Aplicar en orden solo lo pendiente; cada script admite `--check` (ROLLBACK) antes de `--apply`:
   - 038: `sqlcmd -S <servidor> -E -d SIALU -b -i database\migrations\038_retirar_columnas_sin_datos.sql`
   - 039: `php scripts/migrate-asset-metadata-cleanup.php --check`, luego `--apply`
   - 040: `sqlcmd … -i database\migrations\040_completar_ultimo_acceso_desde_sesiones.sql`
   - 041: `php scripts/migrate-unused-catalog-fields.php --check`, luego `--apply`
   - 042: `php scripts/migrate-user-extension.php --check`, luego `--apply`
   - 043: `php scripts/migrate-role-display-name.php --check`, luego `--apply`. Después,
     `php tests/Catalogos/RoleDisplayNameTest.php` y `php tests/Auth/ReadOnlyRoleTest.php`.

### 043: nombre visible de los roles

`catcTiposUsuarios.Descripcion` es la clave técnica (`ADMINISTRADOR`, `CONSULTA`): la devuelve `sp_catcUsuarios`
(acción 7) al iniciar sesión y de ella dependen los middleware de rol y la autorización. 043 agrega `NombreVisible`
(`varchar(50) NULL`), lo inicializa con `Descripcion` y cambia `sp_catcTiposUsuarios`: el alta recibe
`@NombreVisible` (si falta, usa la clave) y la acción 3 solo modifica `NombreVisible`; la clave ya no cambia después
del alta. La interfaz muestra `NombreVisible` y, si está vacío, `Descripcion`. La API y la aplicación nueva necesitan
043 aplicada: sin la columna, `/catalogos/usuarios` y la edición de roles fallan.
4. Ejecutar `scripts/windows-service/grant-scheduler-sql.sql`, que es idempotente. Una tabla o columna nueva que
   escriba el programador necesita su `GRANT` en ese archivo.

## Plan: esquema inicial generado desde la base real

**Objetivo:** un `database/schema/000_esquema_inicial.sql` y un `database/schema/001_datos_iniciales.sql` que, sobre
una instancia vacía, den la misma huella que `SIALU`. Las migraciones nuevas seguirían a partir de la última incluida en ese esquema.

1. **Confirmar el alcance.** `DESKTOP-36O2DIJ/SIALU` debe ser la única instalación; si hay otra, compararla antes con
   `scripts/schema-fingerprint.php --database=…`.
2. **Respaldar y congelar.** `BACKUP DATABASE SIALU … WITH CHECKSUM`. Detener el servicio `SialuScheduler` mientras
   se extrae, para que no cambie la partición ni se inserten filas durante la extracción.
3. **Extraer el esquema.** Instalar la herramienta (`dotnet tool install -g microsoft.sqlpackage`) y ejecutar
   `sqlpackage /Action:Extract /SourceServerName:DESKTOP-36O2DIJ /SourceDatabaseName:SIALU /SourceTrustServerCertificate:True /TargetFile:SIALU.dacpac /p:ExtractAllTableData=false`,
   y después `sqlpackage /Action:Script /SourceFile:SIALU.dacpac /TargetServerName:… /TargetDatabaseName:SIALU_VERIFY /OutputPath:000_esquema_inicial.sql`.
   Alternativa: SSMS, *Generar scripts*, con «solo esquema», permisos, propiedades extendidas, desencadenadores e
   índices, y sin `CREATE DATABASE` ni rutas de archivos. En cualquier caso, quitar `sysdiagrams` y los
   `sp_*diagram*`, y comprobar que la partición conserva todos sus límites (hoy hasta `2027-12-01`;
   `spParticionesEventosAgregarMes` la extiende).
4. **Datos iniciales.** Generar `INSERT` con `SET IDENTITY_INSERT ON` para `catcFuentes`, `catcSeveridad`,
   `catcAcciones`, `catdTipoEventos`, `catdMapeoSeveridad`, `catdMapeoTipoEvento`, `catdMapeoAccion`,
   `catcTiposUsuarios`, `catcPermisos` y `catdTiposUsuariosPermisos`, más un usuario administrador parametrizado.
   Añadir a `SialuSchemaChanges` las 13 versiones actuales más `baseline-AAAA-MM-DD-v1`. Las áreas, grupos, activos,
   circuitos y contactos son datos de operación: se importan de Orion (`sialu:orion-locations`,
   `sialu:orion-asset-metadata`) o desde un respaldo, no forman parte del esquema inicial.
5. **Verificar en una base desechable**, en la misma instancia o en una de desarrollo:
   1. `CREATE DATABASE SIALU_VERIFY`; ejecutar `000`, `001` y `grant-scheduler-sql.sql` (cambiando `USE`).
   2. `php scripts/schema-fingerprint.php --database=SIALU_VERIFY --json=verify.json` y lo mismo contra `SIALU`. La
      huella global debe coincidir, y si no, se compara el detalle de los dos JSON.
   3. Además: `sqlpackage /Action:DeployReport /SourceFile:SIALU.dacpac /TargetDatabaseName:SIALU_VERIFY …` no debe
      proponer cambios.
   4. Con `DB_DATABASE=SIALU_VERIFY` en una copia de `.env`: `php artisan sialu:check --catalogs`, las pruebas de
      `tests/` y un inicio de sesión real.
   5. `DROP DATABASE SIALU_VERIFY`.
6. **Retirar el historial.** Con la huella verificada, borrar 001–042 y sus scripts (`scripts/migrate-*.php`,
   `scripts/install-orion-*.php`). Quedan en git, en el commit anterior al retiro. Actualizar este archivo.

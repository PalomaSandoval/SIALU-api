# Avisos de circuitos

SIALU detecta caídas y recuperaciones a partir de los intervalos de disponibilidad que ya registró la ingesta de Orion. El programador ejecuta `sialu:circuit-mail:notify` cada minuto cuando `CIRCUIT_MAIL_ENABLED` y `CIRCUIT_MAIL_SCHEDULE_ENABLED` están activos. `CIRCUIT_MAIL_SEND_ENABLED` controla el envío.

## Destinatarios y contenido

- Solo se crean avisos para las direcciones de `CIRCUIT_MAIL_TO`. Los contactos del proveedor se muestran como información dentro del aviso de caída; no se añaden como destinatarios, copias ni copias ocultas.
- `CIRCUIT_MAIL_PROVIDERS=Bestel` limita la detección a ese proveedor. `CIRCUIT_MAIL_START_AT` fija desde cuándo se aceptan eventos procesados, en UTC.
- El asunto usa enlace y CID, sin token de incidente. Las respuestas recibidas en la cuenta no se leen, asocian ni guardan en SIALU.
- Desde la migración 048, el texto y el HTML se guardan juntos en `movdCorreoSaliente` al crear el aviso. Un cambio posterior de contactos o plantillas no modifica el contenido de ese aviso pendiente o en reintento.

## Envío y conciliación

Cada aviso tiene un `Message-ID` estable. Antes de reintentar un envío dudoso, `LocalizadorEnviados` busca ese identificador por IMAP en las carpetas especiales Enviados y Todos. Esta consulta no lee cuerpos ni guarda mensajes entrantes. Se controla con `CIRCUIT_MAIL_RECONCILE_ENABLED` y las credenciales `CIRCUIT_MAIL_IMAP_*` o, si no se configuran, `MAIL_USERNAME` y `MAIL_PASSWORD`.

La conciliación requiere que la cuenta IMAP conserve una copia localizable de los avisos SMTP. Una conexión IMAP exitosa por sí sola no demuestra que esas copias existan; hay que comprobar la búsqueda por `Message-ID` con un aviso realmente enviado. Si no puede verificarse un envío incierto, revíselo en la cuenta antes de forzar un reintento.

## Comandos

```powershell
php artisan sialu:circuit-mail:check
php artisan sialu:circuit-mail:status --limit=20
php artisan sialu:circuit-mail:status --incident=15
php artisan sialu:circuit-mail:notify
```

`check` no envía correos ni modifica el buzón. `status` solo consulta la base. `notify` crea incidentes y avisos y, si el envío está habilitado, los envía. Su opción `--detect-only` **también escribe** incidentes y avisos pendientes; úsela solo sobre datos de prueba controlados.

## Base de datos

La migración histórica 047 crea el módulo original; la 048 añade el HTML guardado y la 049 retira las tablas de correos entrantes. En una instalación nueva deben aplicarse las tres en ese orden. Consulte [database/README.md](../database/README.md).

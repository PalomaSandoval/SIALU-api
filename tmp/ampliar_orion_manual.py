from pathlib import Path
from docx import Document
from docx.oxml import OxmlElement
from docx.text.paragraph import Paragraph

source = Path(r'C:\xampp\htdocs\SIALU\SIALU-api\SIALU_Manual_Tecnico_Completo.docx')
path = Path(r'C:\xampp\htdocs\SIALU\SIALU-api\SIALU_Manual_Tecnico_Completo_v2.docx')
doc = Document(source)
target = next(p for p in doc.paragraphs if p.text.startswith('SIALU no conecta directamente a la base de Orion.'))
target.text = ('SIALU consulta Orion a través de SolarWinds Information Service (SWIS), la interfaz de consulta publicada por Orion. '
               'No abre una conexión SQL hacia la base interna de SolarWinds ni necesita conocer sus tablas físicas. '
               'SWIS recibe una consulta SWQL, la ejecuta contra las entidades que expone Orion y devuelve los resultados a SIALU.')

def after(prev, text, style=None):
    node = OxmlElement('w:p')
    prev._p.addnext(node)
    paragraph = Paragraph(node, prev._parent)
    if style:
        paragraph.style = style
    paragraph.add_run(text)
    return paragraph

cur = target
for text, style in [
    ('Recorrido de una consulta', 'Heading 3'),
    ('1. Un proceso de SIALU, por ejemplo la sincronización de eventos, solicita datos a OrionEventSource. Este componente construye una consulta SWQL sobre una entidad lógica como Orion.Nodes, Orion.Events, Orion.AlertHistory u Orion.ResponseTime. SWQL se parece a SQL, pero es el lenguaje de consulta de SWIS; la consulta no se envía a SQL Server de SIALU.', 'Normal'),
    ('2. OrionClient toma ORION_HOST y ORION_PORT (17778 por defecto) y construye la URL https://<host>:<puerto>/SolarWinds/InformationService/v3/Json/Query. PHP cURL envía un POST con Content-Type: application/json, Accept: application/json y un cuerpo como {"query":"SELECT TOP 1 NodeID FROM Orion.Nodes"}. El ejemplo consulta un identificador de nodo; el texto exacto cambia según el flujo.', 'Normal'),
    ('3. La petición usa HTTP Basic con ORION_USERNAME y ORION_PASSWORD. Basic transmite usuario y contraseña como parte de la solicitud HTTP, de modo que la protección de esa información depende de establecer primero el canal HTTPS. Las credenciales deben pertenecer a una cuenta de Orion con los permisos de lectura necesarios y mantenerse en .env, fuera del frontend y del repositorio.', 'Normal'),
    ('4. SWIS responde por HTTPS. OrionClient exige un código HTTP 2xx, interpreta el cuerpo como JSON y comprueba que exista results como lista. Devuelve esa lista al componente que la llamó; allí se validan campos, fechas y orden, se preparan lotes y, cuando corresponde, se escriben los datos procesados en la base SQL Server de SIALU. Una respuesta HTTP no exitosa, JSON inválido o results ausente detiene la consulta.', 'Normal'),
    ('Seguridad de la conexión TLS', 'Heading 3'),
    ('OrionClient solicita TLS 1.2 y, por defecto, verifica la cadena de confianza del certificado y que el nombre del certificado coincida con ORION_HOST (ORION_SSL_VERIFY=true). Si el certificado de SWIS fue emitido por una autoridad interna que PHP no conoce, ORION_CA_FILE debe apuntar a un archivo de CA legible por la cuenta que ejecuta PHP. Ese archivo sirve para confiar en el servidor; no es una llave ni un certificado de cliente. La solución normal a un error de certificado es corregir la cadena, el nombre o la CA, manteniendo la verificación activa.', 'Normal'),
    ('ORION_LEGACY_TLS=true cambia la lista de cifrados de OpenSSL a DEFAULT:@SECLEVEL=0 para tolerar un certificado antiguo de SWIS. Reduce las exigencias criptográficas y el código lo rechaza salvo con APP_ENV=local. Es una medida de diagnóstico local, no una configuración de despliegue. ORION_SSL_VERIFY=false también desactiva las comprobaciones del certificado y del nombre, por lo que debe evitarse en producción.', 'Normal'),
    ('Errores y comprobación', 'Heading 3'),
    ('La conexión tiene 15 segundos de espera inicial y 60 segundos de tiempo total. Si Orion corta la negociación TLS antes de que se establezca el canal, el cliente informa que el handshake falló antes de autenticar: en ese caso las credenciales no llegaron a enviarse. Otros fallos pueden deberse a red, puerto, certificado, credenciales, permisos o formato de respuesta. Para probar la conexión sin importar registros: php artisan sialu:integrations-check --database. Ese comando realiza una lectura SELECT TOP 1 NodeID FROM Orion.Nodes y comprueba también que la fuente Orion configurada en SIALU esté vigente y use UTC.', 'Normal'),
    ('Ejemplo de configuración (valores ilustrativos): ORION_HOST=orion.interno; ORION_PORT=17778; ORION_USERNAME=cuenta_lectura; ORION_PASSWORD=<secreto>; ORION_SSL_VERIFY=true; ORION_CA_FILE=C:\\ruta\\ca-institucional.pem; ORION_LEGACY_TLS=false. La contraseña y la ruta reales deben definirse en el servidor donde corre la API.', 'Normal'),
]:
    cur = after(cur, text, style)

doc.save(path)
print(path)

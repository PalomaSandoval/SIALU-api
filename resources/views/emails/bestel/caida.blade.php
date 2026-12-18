<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Aviso de caída</title>
</head>
<body style="margin:0;padding:0;background:#f3f3f3;font-family:Arial,Helvetica,sans-serif;color:#202124;">
  <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background:#f3f3f3;">
    <tr><td align="center" style="padding:48px 16px;">
      <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:760px;background:#ffffff;border-radius:12px;">
        <tr><td style="padding:48px 56px 40px;">
          <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
            <tr>
              <td valign="middle"><img src="cid:uach-logo" width="80" alt="Universidad Autónoma de Chihuahua" style="display:inline-block;width:80px;height:auto;vertical-align:middle;border:0;"><img src="cid:cert-logo" width="58" alt="CERT UACH" style="display:inline-block;width:58px;height:auto;vertical-align:middle;margin-left:22px;border:0;"></td>
            </tr>
          </table>
          <div style="border-top:1px solid #d9dde1;margin:28px 0 30px;"></div>
          <p style="margin:0 0 10px;font-size:15px;color:#59636d;">Aviso automático de monitoreo SIALU</p>
          <h1 style="margin:0 0 18px;font-size:27px;line-height:1.25;font-weight:600;color:#202124;">Caída de circuito {{ $provider }}</h1>
          <p style="margin:0 0 28px;font-size:16px;line-height:1.6;">Se detectó una interrupción en {{ count($circuits) === 1 ? 'el circuito que se detalla' : 'los circuitos que se detallan' }} a continuación.</p>
          @foreach ($circuits as $circuit)
          <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border:1px solid #e3e6e9;border-radius:8px;border-collapse:separate;background:#fafbfc;">
            <tr><td colspan="2" style="padding:18px 20px 12px;font-size:14px;font-weight:bold;color:#a02a32;">Nodo caído</td></tr>
            <tr><td style="padding:7px 20px;width:38%;font-size:14px;color:#64707b;">CID</td><td style="padding:7px 20px;font-size:14px;font-weight:bold;">{{ $circuit['cid'] }}</td></tr>
            <tr><td style="padding:7px 20px;font-size:14px;color:#64707b;">Enlace</td><td style="padding:7px 20px;font-size:14px;">{{ $circuit['enlace'] }}</td></tr>
            <tr><td style="padding:7px 20px;font-size:14px;color:#64707b;">Switch</td><td style="padding:7px 20px;font-size:14px;">{{ $circuit['switch'] }}</td></tr>
            @if (!empty($circuit['nombre_responsable']))
            <tr><td style="padding:7px 20px;font-size:14px;color:#64707b;">Nombre de responsable</td><td style="padding:7px 20px;font-size:14px;">{{ $circuit['nombre_responsable'] }}</td></tr>
            @endif
            @if (!empty($circuit['direccion']))
            <tr><td style="padding:7px 20px;font-size:14px;color:#64707b;">Dirección</td><td style="padding:7px 20px;font-size:14px;">{{ $circuit['direccion'] }}</td></tr>
            @endif
            @if ($circuit['capacidad'] !== null)
            <tr><td style="padding:7px 20px;font-size:14px;color:#64707b;">Capacidad</td><td style="padding:7px 20px;font-size:14px;">{{ $circuit['capacidad'] }} Mbps</td></tr>
            @endif
            <tr><td style="padding:7px 20px;font-size:14px;color:#64707b;">Proveedor</td><td style="padding:7px 20px;font-size:14px;">{{ $provider }}</td></tr>
            <tr><td style="padding:7px 20px 18px;font-size:14px;color:#64707b;">Hora de caída</td><td style="padding:7px 20px 18px;font-size:14px;">{{ $downAt }}</td></tr>
          </table>
          @endforeach
          @if (count($contacts) > 0)
          <h2 style="margin:28px 0 12px;font-size:17px;line-height:1.4;font-weight:600;color:#202124;">Datos de contacto</h2>
          @foreach ($contacts as $contact)
            <table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin-bottom:10px;border:1px solid #e3e6e9;border-radius:8px;border-collapse:separate;background:#ffffff;">
              <tr><td style="padding:16px 20px 8px;font-size:14px;font-weight:bold;">{{ $contact['name'] }}</td></tr>
              @foreach ($contact['phones'] as $phone)
                <tr><td style="padding:6px 20px;font-size:14px;line-height:1.5;"><span style="color:#64707b;">Teléfono:</span> {{ $phone }}</td></tr>
              @endforeach
              @foreach ($contact['emails'] as $email)
                <tr><td style="padding:6px 20px 18px;font-size:14px;line-height:1.5;"><span style="color:#64707b;">Correo:</span> {{ $email }}</td></tr>
              @endforeach
            </table>
          @endforeach
          @endif
          <div style="border-top:1px solid #d9dde1;margin:36px 0 26px;"></div>
          <p style="margin:0;font-size:13px;line-height:1.5;color:#69717a;">© Universidad Autónoma de Chihuahua<br>CERT UACH</p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>

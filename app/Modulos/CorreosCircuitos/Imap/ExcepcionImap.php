<?php

namespace App\Modulos\CorreosCircuitos\Imap;

use RuntimeException;

/** Error de conexión o de protocolo IMAP. El mensaje nunca incluye el comando enviado (puede llevar credenciales). */
class ExcepcionImap extends RuntimeException {}

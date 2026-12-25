<?php

namespace App\Exceptions;

use DomainException;

/**
 * Falta o no sirve un dato para emitir comprobantes. El mensaje se muestra al usuario.
 */
class FacturacionRechazada extends DomainException {}

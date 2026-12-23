<?php

namespace App\Exceptions;

use DomainException;

/**
 * La mesa cambió o no admite la operación. El mensaje se muestra al usuario.
 */
class OperacionDeMesaRechazada extends DomainException {}

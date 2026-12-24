<?php

namespace App\Exceptions;

use DomainException;

/**
 * La caja no admite la operación o el cobro no cuadra. El mensaje se muestra al usuario.
 */
class CajaRechazada extends DomainException {}

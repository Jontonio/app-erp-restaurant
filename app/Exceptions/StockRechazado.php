<?php

namespace App\Exceptions;

use DomainException;

/**
 * El movimiento de stock no se puede registrar. El mensaje se muestra al usuario.
 */
class StockRechazado extends DomainException {}

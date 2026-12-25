<?php

namespace App\Exceptions;

use DomainException;

/**
 * La cola no permite la operación. El mensaje se muestra a quien la pidió.
 */
class ImpresionRechazada extends DomainException {}

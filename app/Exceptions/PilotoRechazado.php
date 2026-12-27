<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * El control de un día del piloto no se puede registrar. El mensaje es para el usuario.
 */
class PilotoRechazado extends RuntimeException {}

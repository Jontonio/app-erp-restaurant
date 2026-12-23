<?php

namespace App\Exceptions;

use DomainException;

/**
 * El pedido no se puede registrar o cambiar. El mensaje se muestra al usuario.
 */
class PedidoRechazado extends DomainException {}

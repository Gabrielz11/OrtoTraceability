<?php

namespace App\Modules\Billing\Domain\Exceptions;

use DomainException;

/** A gravação substituiria uma revisão vigente que quem confirmou não autorizou. */
class UnauthorizedReplacement extends DomainException {}

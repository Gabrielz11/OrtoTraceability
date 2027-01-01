<?php

namespace App\Modules\Stock\Domain\Exceptions;

use DomainException;

/** Entrada recusada por causa de um campo informado. */
class StockReceiptRefused extends DomainException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}

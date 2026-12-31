<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/** Proposta de resolução devolvida pelo POST, com os mesmos campos usados dentro do achado. */
class FindingResolutionResource extends FindingResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resolution($this->resource);
    }
}

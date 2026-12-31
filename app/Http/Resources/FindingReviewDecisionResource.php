<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/** Decisão de revisão devolvida pelo POST, com os mesmos campos usados dentro do achado. */
class FindingReviewDecisionResource extends FindingResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->decision($this->resource);
    }
}

<?php

namespace App\Modules\Stock\Domain;

use App\Modules\Stock\Domain\Models\ProductTemplate;
use Illuminate\Support\Str;

/**
 * Localiza produtos de um tenant pelo código, ignorando maiúsculas e espaços nas pontas.
 *
 * A comparação é feita em PHP: no banco, o MySQL também ignoraria acentos e o SQLite não.
 */
final class CatalogCodeIndex
{
    /** @var array<string, list<ProductTemplate>> */
    private array $byCode = [];

    /** @param iterable<ProductTemplate> $products produtos de um único tenant */
    public function __construct(iterable $products)
    {
        foreach ($products as $product) {
            $this->byCode[self::normalize($product->codigo)][] = $product;
        }
    }

    public static function forTenant(int $tenantId): self
    {
        return new self(ProductTemplate::forTenant($tenantId)->orderBy('id')->get(['id', 'codigo']));
    }

    public function contains(?string $code): bool
    {
        return $this->candidates($code) !== [];
    }

    /** Produtos que só diferem por maiúsculas ou espaços: vale o código idêntico; sem ele, nenhum é escolhido. */
    public function match(?string $code): ?ProductTemplate
    {
        $candidates = $this->candidates($code);

        if (count($candidates) < 2) {
            return $candidates[0] ?? null;
        }

        foreach ($candidates as $product) {
            if ($product->codigo === $code) {
                return $product;
            }
        }

        return null;
    }

    /** @return list<ProductTemplate> */
    private function candidates(?string $code): array
    {
        $normalized = self::normalize($code);

        return $normalized === '' ? [] : ($this->byCode[$normalized] ?? []);
    }

    private static function normalize(?string $code): string
    {
        return mb_strtolower(Str::trim((string) $code));
    }
}

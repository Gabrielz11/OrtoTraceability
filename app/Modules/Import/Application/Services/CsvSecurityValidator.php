<?php

namespace App\Modules\Import\Application\Services;

use DomainException;

/**
 * Security validator & sanitizer for CSV uploads and future CSV exports (P0-12, P0-13, BR-021, BR-024).
 * Blocks binary/executable payloads, webshells, null bytes, DoS oversizing, path traversal,
 * and CSV/Formula Injection payloads (=, +, @, control characters).
 */
class CsvSecurityValidator
{
    public const MAX_BYTES = 5 * 1024 * 1024; // 5 MB
    public const MAX_ROWS  = 5000;

    private const ALLOWED_EXTENSIONS = ['csv', 'txt'];

    private const DANGEROUS_PREFIXES = [
        'MZ',               // Windows PE / EXE / DLL
        "\x7fELF",          // Linux ELF executable
        "PK\x03\x04",       // ZIP / XLSX / JAR / Office macro container
        '%PDF-',            // PDF masquerading as CSV
        "\x1f\x8b",         // GZIP
        "\x89PNG",          // PNG
        "\xff\xd8\xff",     // JPEG
        '#!/',              // Shell script shebang
    ];

    public function assertSafeFile(string $rawContent, string $originalFilename): void
    {
        $this->assertSafeFilename($originalFilename);

        $ext = mb_strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new DomainException("Extensão de arquivo não permitida para importação CSV: '.{$ext}'.");
        }

        $size = strlen($rawContent);
        if ($size === 0 || $size > self::MAX_BYTES) {
            throw new DomainException('Arquivo CSV vazio ou acima do limite máximo permitido (5 MB).');
        }

        if (str_contains($rawContent, "\0")) {
            throw new DomainException('Arquivo rejeitado: contém bytes nulos ou conteúdo binário.');
        }

        foreach (self::DANGEROUS_PREFIXES as $prefix) {
            if (str_starts_with($rawContent, $prefix)) {
                throw new DomainException('Arquivo rejeitado: assinatura binária ou executável não permitida em CSV.');
            }
        }

        $sample = substr($rawContent, 0, 8192);
        if (preg_match('/<\?php|<\?=|<script\b|<iframe\b|javascript:/i', $sample) === 1) {
            throw new DomainException('Arquivo rejeitado: payload executável ou script embutido detectado.');
        }
    }

    public function assertSafeFilename(string $filename): void
    {
        if (
            trim($filename) === ''
            || str_contains($filename, '..')
            || str_contains($filename, '/')
            || str_contains($filename, '\\')
            || str_contains($filename, "\0")
        ) {
            throw new DomainException('Nome de arquivo inválido ou suspeito (proteção contra path traversal).');
        }
    }

    /**
     * Checks whether a text cell starts with a spreadsheet formula trigger (=, +, @, tab, CR)
     * or a minus sign followed by non-numeric formula syntax.
     */
    public function hasFormulaInjection(string $value): bool
    {
        $trimmed = ltrim($value, " ");
        if ($trimmed === '') {
            return false;
        }

        $first = $trimmed[0];
        if (in_array($first, ['=', '+', '@', "\t", "\r"], true)) {
            return true;
        }

        // Permite números negativos puros apenas quando o validador numérico permitir;
        // em texto, '-' seguido de letra/função (ex: -2+3+cmd|...) é tratado como fórmula.
        if ($first === '-' && !preg_match('/^-\d+(\.\d+)?$/', $trimmed)) {
            return true;
        }

        return false;
    }

    /**
     * Neutralizes spreadsheet Formula Injection when exporting CSV cells (reusable in P0-13).
     */
    public static function sanitizeForExport(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $first = $value[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }

        return $value;
    }
}

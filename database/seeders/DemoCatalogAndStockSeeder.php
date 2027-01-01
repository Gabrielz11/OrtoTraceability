<?php

namespace Database\Seeders;

use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use Illuminate\Database\Seeder;

/**
 * Synthetic product catalog and stock for local development and demos.
 *
 * Every manufacturer, product code, quantity and lot in this file is fictitious
 * and generated programmatically. No real company, inventory or clinical data
 * is used.
 */
class DemoCatalogAndStockSeeder extends Seeder
{
    public const HIP_MANUFACTURER = 'DemoOrtho Implantes';
    public const KNEE_MANUFACTURER = 'Exemplar Joint Systems';
    public const TRAUMA_MANUFACTURER = 'Fabricante Trauma Demo';
    public const SPORTS_MANUFACTURER = 'SportsMed Demo';
    public const CONSUMABLES_MANUFACTURER = 'Consumíveis Demo';

    /** Saldo mínimo em um único lote para os itens essenciais dos kits demo. */
    private const KIT_STOCK = [
        'DMO-HIP-SHELL-52'   => 1,
        'DMO-HIP-SHELL-56'   => 1,
        'DMO-HIP-HEAD-CER-M' => 1,
        'DMO-HIP-STEM-STD-3' => 1,
        'EJS-KNEE-FEM-T3-R'  => 1,
        'EJS-KNEE-PAT-33'    => 1,
        'FTD-PLT-REC-35-6F'  => 1,
        'SMD-BUTTON-20'      => 1,
        'FTD-SCR-COR-35-20'  => 4,
        'FTD-SCR-LCK-35-16'  => 4,
        'FTD-SCR-LCK-35-24'  => 4,
    ];

    public function run(): void
    {
        $items = array_merge(
            $this->hipItems(),
            $this->kneeItems(),
            $this->shoulderItems(),
            $this->spineItems(),
            $this->traumaItems(),
            $this->sportsMedicineItems(),
            $this->consumableAndInstrumentItems(),
        );

        foreach ($items as $index => $item) {
            $product = ProductTemplate::updateOrCreate(
                ['codigo' => $item['codigo']],
                [
                    'nome'                => $item['nome'] . ($item['tamanho'] ? ' — ' . $item['tamanho'] : ''),
                    'fabricante'          => $item['fabricante'],
                    'tipo'                => $item['tipo'] ?? 'implante_esteril',
                    'categoria'           => $item['categoria'],
                    'unidade_medida'      => $item['unidade_medida'] ?? 'unidade',
                    'requer_numero_serie' => $item['requer_sn'] ?? false,
                    'requer_lote'         => $item['requer_lote'] ?? true,
                    'ativo'               => true,
                    'observacoes'         => 'Item fictício para demonstração.',
                ]
            );

            // Deterministic synthetic quantity (0–3): some items are intentionally out of stock.
            $qty = self::KIT_STOCK[$item['codigo']] ?? $item['quantidade'] ?? ($index % 4);
            if ($qty <= 0) {
                continue;
            }
            // Cada número de série identifica uma única unidade.
            $qty = ($item['requer_sn'] ?? false) ? 1 : $qty;

            $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $item['fabricante']), 0, 3));

            StockItem::updateOrCreate(
                [
                    'product_template_id' => $product->id,
                    'lote'                => ($item['requer_lote'] ?? true) ? sprintf('LOT-DEMO-%s-%04d', $prefix, $index + 1) : null,
                ],
                [
                    'numero_serie'          => ($item['requer_sn'] ?? false) ? sprintf('SN-DEMO-%s-%05d', $prefix, $index + 1) : null,
                    'validade'              => ($item['tipo'] ?? 'implante_esteril') === 'instrumental' ? null : now()->addMonths(6 + ($index % 30)),
                    'tamanho'               => $item['tamanho'] ?: null,
                    'referencia_fabricante' => $item['codigo'],
                    'quantidade'            => $qty,
                    'status'                => 'em_estoque',
                ]
            );
        }
    }

    private function item(string $codigo, string $nome, ?string $tamanho, string $fabricante, string $categoria, array $extra = []): array
    {
        return array_merge([
            'codigo'     => $codigo,
            'nome'       => $nome,
            'tamanho'    => $tamanho,
            'fabricante' => $fabricante,
            'categoria'  => $categoria,
            'requer_sn'  => true,
        ], $extra);
    }

    private function hipItems(): array
    {
        $m = self::HIP_MANUFACTURER;
        $items = [];

        foreach (range(48, 60, 2) as $size) {
            $items[] = $this->item("DMO-HIP-SHELL-{$size}", 'Cúpula Acetabular', "{$size}MM", $m, 'protese_quadril');
            $items[] = $this->item("DMO-HIP-LINER-{$size}", 'Liner de Polietileno 28mm', "{$size}MM", $m, 'protese_quadril', ['requer_sn' => false]);
        }

        foreach (['S', 'M', 'L'] as $size) {
            $items[] = $this->item("DMO-HIP-HEAD-CER-{$size}", 'Cabeça Femoral Cerâmica 28mm', $size, $m, 'protese_quadril');
            $items[] = $this->item("DMO-HIP-HEAD-MET-{$size}", 'Cabeça Femoral Metálica 28mm', $size, $m, 'protese_quadril');
        }

        foreach (range(1, 5) as $size) {
            $items[] = $this->item("DMO-HIP-STEM-STD-{$size}", 'Haste Femoral Standard', (string) $size, $m, 'protese_quadril');
            $items[] = $this->item("DMO-HIP-STEM-LAT-{$size}", 'Haste Femoral Lateralizada', (string) $size, $m, 'protese_quadril');
        }

        return $items;
    }

    private function kneeItems(): array
    {
        $m = self::KNEE_MANUFACTURER;
        $items = [];

        foreach (range(2, 6) as $t) {
            $items[] = $this->item("EJS-KNEE-FEM-T{$t}-L", 'Componente Femoral Esquerdo', "T{$t}", $m, 'protese_joelho');
            $items[] = $this->item("EJS-KNEE-FEM-T{$t}-R", 'Componente Femoral Direito', "T{$t}", $m, 'protese_joelho');
            $items[] = $this->item("EJS-KNEE-TIB-T{$t}", 'Base Tibial Cimentada', "T{$t}", $m, 'protese_joelho');
            foreach ([10, 12] as $mm) {
                $items[] = $this->item("EJS-KNEE-INS-T{$t}-{$mm}", 'Insert Tibial', "T{$t} {$mm}MM", $m, 'protese_joelho', ['requer_sn' => false]);
            }
        }

        foreach ([30, 33, 36] as $mm) {
            $items[] = $this->item("EJS-KNEE-PAT-{$mm}", 'Componente Patelar', "{$mm}MM", $m, 'protese_joelho');
        }

        return $items;
    }

    private function shoulderItems(): array
    {
        return [
            $this->item('DMO-SHD-TOTAL-M', 'Prótese Total de Ombro', 'M', self::HIP_MANUFACTURER, 'protese_ombro'),
        ];
    }

    private function spineItems(): array
    {
        $items = [];
        foreach ([40, 45, 50] as $length) {
            $items[] = $this->item("FTD-SPN-PED-55-{$length}", 'Parafuso Pedicular Poliaxial 5.5mm', "{$length}MM", self::TRAUMA_MANUFACTURER, 'coluna');
        }

        return $items;
    }

    private function traumaItems(): array
    {
        $m = self::TRAUMA_MANUFACTURER;
        $noSn = ['requer_sn' => false];

        $items = [
            $this->item('FTD-PLT-DCP-35-6F', 'Placa DCP Bloqueada 3.5mm', '6 furos', $m, 'trauma'),
            $this->item('FTD-PLT-DCP-35-8F', 'Placa DCP Bloqueada 3.5mm', '8 furos', $m, 'trauma'),
            $this->item('FTD-PLT-REC-35-6F', 'Placa de Reconstrução Bloqueada 3.5mm', '6 furos', $m, 'trauma'),
            $this->item('FTD-PLT-TUB-35-6F', 'Placa Um Terço de Tubo 3.5mm', '6 furos', $m, 'trauma'),
            $this->item('FTD-PLT-TIBD-6F', 'Placa Tibial Distal Bloqueada', '6 furos', $m, 'trauma'),
        ];

        foreach (range(14, 40, 2) as $length) {
            $items[] = $this->item("FTD-SCR-COR-35-{$length}", 'Parafuso Cortical 3.5mm', "{$length}MM", $m, 'trauma', $noSn);
            $items[] = $this->item("FTD-SCR-LCK-35-{$length}", 'Parafuso Bloqueado 3.5mm', "{$length}MM", $m, 'trauma', $noSn);
        }

        foreach ([40, 50, 60] as $length) {
            $items[] = $this->item("FTD-SCR-CAN-70-{$length}", 'Parafuso Canulado 7.0mm', "{$length}MM", $m, 'trauma', $noSn);
        }

        return $items;
    }

    private function sportsMedicineItems(): array
    {
        $m = self::SPORTS_MANUFACTURER;

        return [
            $this->item('SMD-SHAVER-BONE', 'Lâmina Shaver para Osso', null, $m, 'consumivel_geral', ['tipo' => 'consumivel', 'requer_sn' => false]),
            $this->item('SMD-SHAVER-SOFT', 'Lâmina Shaver para Partes Moles', null, $m, 'consumivel_geral', ['tipo' => 'consumivel', 'requer_sn' => false]),
            $this->item('SMD-BUTTON-20', 'Botão de Fixação Cortical', '20MM', $m, 'trauma'),
            $this->item('SMD-INTF-8-25', 'Parafuso de Interferência', '8x25MM', $m, 'trauma'),
            $this->item('SMD-BIO-9-28', 'Parafuso Bioabsorvível', '9x28MM', $m, 'trauma'),
            $this->item('SMD-ANCHOR-31', 'Âncora de Sutura', '3.1MM', $m, 'trauma'),
        ];
    }

    private function consumableAndInstrumentItems(): array
    {
        $c = self::CONSUMABLES_MANUFACTURER;
        $consumable = ['tipo' => 'consumivel', 'requer_sn' => false];

        return [
            $this->item('CSD-CEMENT-40', 'Cimento Ósseo', '40G', $c, 'consumivel_geral', $consumable),
            $this->item('CSD-CEMENT-ATB-40', 'Cimento Ósseo com Antibiótico', '40G', $c, 'consumivel_geral', $consumable),
            $this->item('CSD-SUTURE-2', 'Fio de Sutura Poliéster nº 2', null, $c, 'consumivel_geral', $consumable),
            $this->item('CSD-DRAPE-35-45', 'Campo Cirúrgico Adesivo', '35x45CM', $c, 'consumivel_geral', $consumable + ['requer_lote' => false]),
            $this->item('DMO-INST-HIP-BOX', 'Caixa de Instrumental de Quadril', null, self::HIP_MANUFACTURER, 'instrumental_geral', ['tipo' => 'instrumental', 'requer_lote' => false, 'quantidade' => 1]),
            $this->item('EJS-INST-KNEE-BOX', 'Caixa de Instrumental de Joelho', null, self::KNEE_MANUFACTURER, 'instrumental_geral', ['tipo' => 'instrumental', 'requer_lote' => false, 'quantidade' => 1]),
        ];
    }
}

<?php

namespace Database\Seeders;

use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use Illuminate\Database\Seeder;

class CompanyCatalogAndStockSeeder extends Seeder
{
    public function run(): void
    {
        $items = array_merge(
            $this->getHipProsthesisItems(),
            $this->getKneeProsthesisItems(),
            $this->getShoulderProsthesisItems(),
            $this->getScrewsItems(),
            $this->getPlatesItems(),
            $this->getArthroscopyAndConsumablesItems()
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
                    'observacoes'         => $item['observacoes'] ?? null,
                ]
            );

            $qty = (int) ($item['quantidade'] ?? 0);
            if ($qty > 0) {
                $prefix = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $item['fabricante']), 0, 3));
                $lotCode = sprintf('LOT-%s-%04d', $prefix, $index + 1);
                $sn = ($item['requer_sn'] ?? false)
                    ? sprintf('SN-%s-%05d', $prefix, $index + 1)
                    : null;

                StockItem::updateOrCreate(
                    [
                        'product_template_id' => $product->id,
                        'lote'                => $lotCode,
                    ],
                    [
                        'numero_serie'          => $sn,
                        'validade'              => now()->addMonths(18 + ($index % 24)),
                        'tamanho'               => $item['tamanho'] ?: null,
                        'referencia_fabricante' => $item['codigo'],
                        'quantidade'            => $qty,
                        'status'                => 'em_estoque',
                    ]
                );
            }
        }
    }

    /**
     * Bancada 1 e Bancada 4 — Prótese de Quadril (Medacta)
     */
    private function getHipProsthesisItems(): array
    {
        return [
            // Acetabular Shell (Bancada 1)
            ['codigo' => '01.26.48', 'nome' => 'Acetabular Shell', 'tamanho' => '48MM', 'fabricante' => 'Medacta', 'quantidade' => 0, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.50', 'nome' => 'Acetabular Shell', 'tamanho' => '50MM', 'fabricante' => 'Medacta', 'quantidade' => 1, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.52', 'nome' => 'Acetabular Shell', 'tamanho' => '52MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.54', 'nome' => 'Acetabular Shell', 'tamanho' => '54MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.56', 'nome' => 'Acetabular Shell', 'tamanho' => '56MM', 'fabricante' => 'Medacta', 'quantidade' => 3, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.58', 'nome' => 'Acetabular Shell', 'tamanho' => '58MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.60', 'nome' => 'Acetabular Shell', 'tamanho' => '60MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],

            // Componentes Acetabulares MB / DME (Mapas Cirúrgicos & Bancada 4)
            ['codigo' => '01.26.48MB', 'nome' => 'Componente Acetabular Liner D', 'tamanho' => '48MM', 'fabricante' => 'Medacta', 'quantidade' => 1, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.26.50MB', 'nome' => 'Componente Acetabular DME', 'tamanho' => '50MM', 'fabricante' => 'Medacta', 'quantidade' => 0, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.26.52MB', 'nome' => 'Componente Acetabular DMF/DME', 'tamanho' => '52MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.26.54MB', 'nome' => 'Componente Acetabular DMG/DME', 'tamanho' => '54MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.26.56MB', 'nome' => 'Componente Acetabular DMH/DME', 'tamanho' => '56MM', 'fabricante' => 'Medacta', 'quantidade' => 3, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.26.58MB', 'nome' => 'Componente Acetabular DMI/DME', 'tamanho' => '58MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.26.60MB', 'nome' => 'Componente Acetabular DME', 'tamanho' => '60MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],

            // Liner DMF (Bancada 1)
            ['codigo' => '01.26.2848MHC', 'nome' => 'Liner DMF 48', 'tamanho' => '28MM', 'fabricante' => 'Medacta', 'quantidade' => 0, 'categoria' => 'protese_quadril', 'requer_sn' => false, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.2850MHC', 'nome' => 'Liner DMF 50', 'tamanho' => '28MM', 'fabricante' => 'Medacta', 'quantidade' => 1, 'categoria' => 'protese_quadril', 'requer_sn' => false, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.2852MHC', 'nome' => 'Liner DMF 52', 'tamanho' => '28MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => false, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.2854MHC', 'nome' => 'Liner DMG 54', 'tamanho' => '28MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => false, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.2856MHC', 'nome' => 'Liner DMH 56', 'tamanho' => '28MM', 'fabricante' => 'Medacta', 'quantidade' => 3, 'categoria' => 'protese_quadril', 'requer_sn' => false, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.2858MHC', 'nome' => 'Liner DMI 58', 'tamanho' => '28MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => false, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.26.2860MHC', 'nome' => 'Liner DMF 60', 'tamanho' => '28MM', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => false, 'observacoes' => 'Bancada 1'],

            // Femoral Heads Aço / Titânio / Cerâmica (Bancada 1 e 4)
            ['codigo' => '01.25.011', 'nome' => 'Femoral Heads Aço', 'tamanho' => 'S', 'fabricante' => 'Medacta', 'quantidade' => 3, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.25.012', 'nome' => 'Femoral Heads Aço', 'tamanho' => 'M', 'fabricante' => 'Medacta', 'quantidade' => 3, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.25.013', 'nome' => 'Femoral Heads Aço', 'tamanho' => 'L', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => 'MED-HEAD-TI-S', 'nome' => 'Cabeça do Componente Titânio', 'tamanho' => 'S', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => 'MED-HEAD-TI-M', 'nome' => 'Cabeça do Componente Titânio', 'tamanho' => 'M', 'fabricante' => 'Medacta', 'quantidade' => 3, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => 'MED-HEAD-TI-L', 'nome' => 'Cabeça do Componente Titânio', 'tamanho' => 'L', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.29.201', 'nome' => 'Femoral Heads Cerâmica', 'tamanho' => 'S', 'fabricante' => 'Medacta', 'quantidade' => 1, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.29.202', 'nome' => 'Femoral Heads Cerâmica', 'tamanho' => 'M', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1 e 4'],
            ['codigo' => '01.29.203', 'nome' => 'Femoral Heads Cerâmica', 'tamanho' => 'L', 'fabricante' => 'Medacta', 'quantidade' => 1, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1 e 4'],

            // Hastes Femorais Lateralizadas (LAT) e Standard (STD)
            ['codigo' => '01.12.031', 'nome' => 'Haste Lateralizada (LAT)', 'tamanho' => '1', 'fabricante' => 'Medacta', 'quantidade' => 1, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.12.032', 'nome' => 'Haste Lateralizada (LAT)', 'tamanho' => '2', 'fabricante' => 'Medacta', 'quantidade' => 1, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.12.033', 'nome' => 'Haste Lateralizada (LAT)', 'tamanho' => '3', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.12.034', 'nome' => 'Haste Lateralizada (LAT)', 'tamanho' => '4', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.12.035', 'nome' => 'Haste Lateralizada (LAT)', 'tamanho' => '5', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 1'],
            ['codigo' => '01.12.020', 'nome' => 'Haste do Componente (STD)', 'tamanho' => '0', 'fabricante' => 'Medacta', 'quantidade' => 0, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.12.021', 'nome' => 'Haste do Componente (STD)', 'tamanho' => '1', 'fabricante' => 'Medacta', 'quantidade' => 0, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.12.022', 'nome' => 'Haste do Componente (STD)', 'tamanho' => '2', 'fabricante' => 'Medacta', 'quantidade' => 1, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.12.023', 'nome' => 'Haste do Componente (STD)', 'tamanho' => '3', 'fabricante' => 'Medacta', 'quantidade' => 1, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.12.024', 'nome' => 'Haste do Componente (STD)', 'tamanho' => '4', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
            ['codigo' => '01.12.025', 'nome' => 'Haste do Componente (STD)', 'tamanho' => '5', 'fabricante' => 'Medacta', 'quantidade' => 2, 'categoria' => 'protese_quadril', 'requer_sn' => true, 'observacoes' => 'Bancada 4'],
        ];
    }

    /**
     * Bancada 2 e 3 — Prótese de Joelho (Implanet)
     */
    private function getKneeProsthesisItems(): array
    {
        return [
            // Insert Tibial Ultra Congruente T2 a T6
            ['codigo' => '140206', 'nome' => 'Ins Tibial Ultra Cong. T2', 'tamanho' => '10MM', 'fabricante' => 'Implanet', 'quantidade' => 3, 'categoria' => 'protese_joelho'],
            ['codigo' => '140207', 'nome' => 'Ins Tibial Ultra Cong. T2', 'tamanho' => '12MM', 'fabricante' => 'Implanet', 'quantidade' => 3, 'categoria' => 'protese_joelho'],
            ['codigo' => '140208', 'nome' => 'Ins Tibial Ultra Cong. T2', 'tamanho' => '14MM', 'fabricante' => 'Implanet', 'quantidade' => 1, 'categoria' => 'protese_joelho'],
            ['codigo' => '140254', 'nome' => 'Ins Tibial Ultra Cong. T2', 'tamanho' => '16MM', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140255', 'nome' => 'Ins Tibial Ultra Cong. T2', 'tamanho' => '18MM', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140209', 'nome' => 'Ins Tibial Ultra Cong. T3', 'tamanho' => '10MM', 'fabricante' => 'Implanet', 'quantidade' => 3, 'categoria' => 'protese_joelho'],
            ['codigo' => '140210', 'nome' => 'Ins Tibial Ultra Cong. T3', 'tamanho' => '12MM', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho'],
            ['codigo' => '140211', 'nome' => 'Ins Tibial Ultra Cong. T3', 'tamanho' => '14MM', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho'],
            ['codigo' => '140257', 'nome' => 'Ins Tibial Ultra Cong. T3', 'tamanho' => '16MM', 'fabricante' => 'Implanet', 'quantidade' => 1, 'categoria' => 'protese_joelho'],
            ['codigo' => '140258', 'nome' => 'Ins Tibial Ultra Cong. T3', 'tamanho' => '18MM', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140212', 'nome' => 'Ins Tibial Ultra Cong. T4', 'tamanho' => '10MM', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho'],
            ['codigo' => '140213', 'nome' => 'Ins Tibial Ultra Cong. T4', 'tamanho' => '12MM', 'fabricante' => 'Implanet', 'quantidade' => 3, 'categoria' => 'protese_joelho'],
            ['codigo' => '140214', 'nome' => 'Ins Tibial Ultra Cong. T4', 'tamanho' => '14MM', 'fabricante' => 'Implanet', 'quantidade' => 1, 'categoria' => 'protese_joelho'],
            ['codigo' => '140260', 'nome' => 'Ins Tibial Ultra Cong. T4', 'tamanho' => '16MM', 'fabricante' => 'Implanet', 'quantidade' => 1, 'categoria' => 'protese_joelho'],
            ['codigo' => '140261', 'nome' => 'Ins Tibial Ultra Cong. T4', 'tamanho' => '18MM', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140215', 'nome' => 'Ins Tibial Ultra Cong. T5', 'tamanho' => '10MM', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho'],
            ['codigo' => '140216', 'nome' => 'Ins Tibial Ultra Cong. T5', 'tamanho' => '12MM', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho'],
            ['codigo' => '140217', 'nome' => 'Ins Tibial Ultra Cong. T5', 'tamanho' => '14MM', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140263', 'nome' => 'Ins Tibial Ultra Cong. T5', 'tamanho' => '16MM', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140264', 'nome' => 'Ins Tibial Ultra Cong. T5', 'tamanho' => '18MM', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140218', 'nome' => 'Ins Tibial Ultra Cong. T6', 'tamanho' => '10MM', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140219', 'nome' => 'Ins Tibial Ultra Cong. T6', 'tamanho' => '12MM', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => 'IMP-INS-T6-14', 'nome' => 'Ins Tibial Ultra Cong. T6', 'tamanho' => '14MM', 'fabricante' => 'Implanet', 'quantidade' => 1, 'categoria' => 'protese_joelho'],

            // Componentes Femorais ESQ e DIR
            ['codigo' => '140049', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T2 ESQ', 'tamanho' => 'T2', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140050', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T3 ESQ', 'tamanho' => 'T3', 'fabricante' => 'Implanet', 'quantidade' => 3, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140051', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T4 ESQ', 'tamanho' => 'T4', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140052', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T5 ESQ', 'tamanho' => 'T5', 'fabricante' => 'Implanet', 'quantidade' => 4, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140053', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T6 ESQ', 'tamanho' => 'T6', 'fabricante' => 'Implanet', 'quantidade' => 1, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140057', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T2 DIR', 'tamanho' => 'T2', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140058', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T3 DIR', 'tamanho' => 'T3', 'fabricante' => 'Implanet', 'quantidade' => 4, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140059', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T4 DIR', 'tamanho' => 'T4', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140060', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T5 DIR', 'tamanho' => 'T5', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140061', 'nome' => 'Componente Fem. Reten. Cruz. Cim. T6 DIR', 'tamanho' => 'T6', 'fabricante' => 'Implanet', 'quantidade' => 1, 'categoria' => 'protese_joelho', 'requer_sn' => true],

            // Componentes Tibiais Móveis e Fixos
            ['codigo' => '140105', 'nome' => 'Componente Tibial Móvel Cimentado T2', 'tamanho' => 'T2', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140106', 'nome' => 'Componente Tibial Móvel Cimentado T3', 'tamanho' => 'T3', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140107', 'nome' => 'Componente Tibial Móvel Cimentado T4', 'tamanho' => 'T4', 'fabricante' => 'Implanet', 'quantidade' => 3, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140108', 'nome' => 'Componente Tibial Móvel Cimentado T5', 'tamanho' => 'T5', 'fabricante' => 'Implanet', 'quantidade' => 2, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => '140109', 'nome' => 'Componente Tibial Móvel Cimentado T6', 'tamanho' => 'T6', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => 'IMP-TIB-FIX-T2', 'nome' => 'Componente Tibial Fixo Cimentado T2', 'tamanho' => 'T2', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => 'IMP-TIB-FIX-T3', 'nome' => 'Componente Tibial Fixo Cimentado T3', 'tamanho' => 'T3', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => 'IMP-TIB-FIX-T4', 'nome' => 'Componente Tibial Fixo Cimentado T4', 'tamanho' => 'T4', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => 'IMP-TIB-FIX-T5', 'nome' => 'Componente Tibial Fixo Cimentado T5', 'tamanho' => 'T5', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho', 'requer_sn' => true],
            ['codigo' => 'IMP-TIB-FIX-T6', 'nome' => 'Componente Tibial Fixo Cimentado T6', 'tamanho' => 'T6', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho', 'requer_sn' => true],

            // Patelar e Haste Extensora
            ['codigo' => '140148', 'nome' => 'Componente Patelar', 'tamanho' => '30/8', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140149', 'nome' => 'Componente Patelar', 'tamanho' => '33/8', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140144', 'nome' => 'Componente Patelar', 'tamanho' => '30/10', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
            ['codigo' => '140145', 'nome' => 'Componente Patelar', 'tamanho' => '33/10', 'fabricante' => 'Implanet', 'quantidade' => 3, 'categoria' => 'protese_joelho'],
            ['codigo' => '140154', 'nome' => 'Haste Extens. Tibial', 'tamanho' => '11/55mm', 'fabricante' => 'Implanet', 'quantidade' => 1, 'categoria' => 'protese_joelho'],
            ['codigo' => '140153', 'nome' => 'Haste Extens. Tibial', 'tamanho' => '11/35mm', 'fabricante' => 'Implanet', 'quantidade' => 0, 'categoria' => 'protese_joelho'],
        ];
    }

    /**
     * Bancada 5 — Prótese de Ombro
     */
    private function getShoulderProsthesisItems(): array
    {
        return [
            ['codigo' => '0392-007-128', 'nome' => 'Haste Eccentra Prótese de Ombro', 'tamanho' => 'Padrão', 'fabricante' => 'Baumer / Eccentra', 'quantidade' => 0, 'categoria' => 'protese_ombro', 'requer_sn' => true, 'observacoes' => 'Bancada 5 — Prótese de Ombro'],
        ];
    }

    /**
     * Parafusos Ortopédicos (Ortosintese, IOL, Traumédica, Engimplan, Meta Bio)
     */
    private function getScrewsItems(): array
    {
        $items = [
            // Parafuso Cortical Bloqueado 3,5 — Ortosintese
            ['codigo' => '4991', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x10', 'fabricante' => 'Ortosintese', 'quantidade' => 64, 'categoria' => 'trauma'],
            ['codigo' => '4992', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x12', 'fabricante' => 'Ortosintese', 'quantidade' => 66, 'categoria' => 'trauma'],
            ['codigo' => '4993', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x14', 'fabricante' => 'Ortosintese', 'quantidade' => 52, 'categoria' => 'trauma'],
            ['codigo' => '4994', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x16', 'fabricante' => 'Ortosintese', 'quantidade' => 51, 'categoria' => 'trauma'],
            ['codigo' => '4995', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x18', 'fabricante' => 'Ortosintese', 'quantidade' => 45, 'categoria' => 'trauma'],
            ['codigo' => '4996', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x20', 'fabricante' => 'Ortosintese', 'quantidade' => 52, 'categoria' => 'trauma'],
            ['codigo' => '4997', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x22', 'fabricante' => 'Ortosintese', 'quantidade' => 48, 'categoria' => 'trauma'],
            ['codigo' => '4998', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x24', 'fabricante' => 'Ortosintese', 'quantidade' => 61, 'categoria' => 'trauma'],
            ['codigo' => '4999', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x26', 'fabricante' => 'Ortosintese', 'quantidade' => 79, 'categoria' => 'trauma'],
            ['codigo' => '5000', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x28', 'fabricante' => 'Ortosintese', 'quantidade' => 60, 'categoria' => 'trauma'],
            ['codigo' => '5004', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x30', 'fabricante' => 'Ortosintese', 'quantidade' => 51, 'categoria' => 'trauma'],
            ['codigo' => '5005', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x32', 'fabricante' => 'Ortosintese', 'quantidade' => 64, 'categoria' => 'trauma'],
            ['codigo' => '5006', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x34', 'fabricante' => 'Ortosintese', 'quantidade' => 71, 'categoria' => 'trauma'],
            ['codigo' => '5007', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x36', 'fabricante' => 'Ortosintese', 'quantidade' => 62, 'categoria' => 'trauma'],
            ['codigo' => '5008', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x38', 'fabricante' => 'Ortosintese', 'quantidade' => 63, 'categoria' => 'trauma'],
            ['codigo' => '5009', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x40', 'fabricante' => 'Ortosintese', 'quantidade' => 65, 'categoria' => 'trauma'],
            ['codigo' => '5011', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x45', 'fabricante' => 'Ortosintese', 'quantidade' => 62, 'categoria' => 'trauma'],
            ['codigo' => '5012', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x50', 'fabricante' => 'Ortosintese', 'quantidade' => 66, 'categoria' => 'trauma'],
            ['codigo' => '5013', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x55', 'fabricante' => 'Ortosintese', 'quantidade' => 87, 'categoria' => 'trauma'],
            ['codigo' => '5014', 'nome' => 'Parafuso Cortical Bloqueado 3,5', 'tamanho' => '3,5x60', 'fabricante' => 'Ortosintese', 'quantidade' => 70, 'categoria' => 'trauma'],

            // Parafuso Cortical Comum 3,5 — Ortosintese
            ['codigo' => '4210/01', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x10', 'fabricante' => 'Ortosintese', 'quantidade' => 60, 'categoria' => 'trauma'],
            ['codigo' => '4210/02', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x12', 'fabricante' => 'Ortosintese', 'quantidade' => 64, 'categoria' => 'trauma'],
            ['codigo' => '4210/03', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x14', 'fabricante' => 'Ortosintese', 'quantidade' => 60, 'categoria' => 'trauma'],
            ['codigo' => '4210/04', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x16', 'fabricante' => 'Ortosintese', 'quantidade' => 65, 'categoria' => 'trauma'],
            ['codigo' => '4210/05', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x18', 'fabricante' => 'Ortosintese', 'quantidade' => 60, 'categoria' => 'trauma'],
            ['codigo' => '4210/06', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x20', 'fabricante' => 'Ortosintese', 'quantidade' => 59, 'categoria' => 'trauma'],
            ['codigo' => '4210/07', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x22', 'fabricante' => 'Ortosintese', 'quantidade' => 47, 'categoria' => 'trauma'],
            ['codigo' => '4210/08', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x24', 'fabricante' => 'Ortosintese', 'quantidade' => 46, 'categoria' => 'trauma'],
            ['codigo' => '4210/09', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x26', 'fabricante' => 'Ortosintese', 'quantidade' => 41, 'categoria' => 'trauma'],
            ['codigo' => '4210/10', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x28', 'fabricante' => 'Ortosintese', 'quantidade' => 47, 'categoria' => 'trauma'],
            ['codigo' => '4210/11', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x30', 'fabricante' => 'Ortosintese', 'quantidade' => 53, 'categoria' => 'trauma'],
            ['codigo' => '4210/12', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x32', 'fabricante' => 'Ortosintese', 'quantidade' => 44, 'categoria' => 'trauma'],
            ['codigo' => '4210/13', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x34', 'fabricante' => 'Ortosintese', 'quantidade' => 53, 'categoria' => 'trauma'],
            ['codigo' => '4210/14', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x36', 'fabricante' => 'Ortosintese', 'quantidade' => 56, 'categoria' => 'trauma'],
            ['codigo' => '4210/15', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x38', 'fabricante' => 'Ortosintese', 'quantidade' => 54, 'categoria' => 'trauma'],
            ['codigo' => '4210/16', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x40', 'fabricante' => 'Ortosintese', 'quantidade' => 55, 'categoria' => 'trauma'],
            ['codigo' => '4210/17', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x45', 'fabricante' => 'Ortosintese', 'quantidade' => 42, 'categoria' => 'trauma'],
            ['codigo' => '4210/18', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x50', 'fabricante' => 'Ortosintese', 'quantidade' => 49, 'categoria' => 'trauma'],
            ['codigo' => '4210/19', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x55', 'fabricante' => 'Ortosintese', 'quantidade' => 50, 'categoria' => 'trauma'],
            ['codigo' => '4210/20', 'nome' => 'Parafuso Cortical Comum', 'tamanho' => '3,5x60', 'fabricante' => 'Ortosintese', 'quantidade' => 48, 'categoria' => 'trauma'],

            // Parafuso Cortical Bloqueado 5.0 — Ortosintese
            ['codigo' => '6315', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x14', 'fabricante' => 'Ortosintese', 'quantidade' => 60, 'categoria' => 'trauma'],
            ['codigo' => '5316', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x16', 'fabricante' => 'Ortosintese', 'quantidade' => 60, 'categoria' => 'trauma'],
            ['codigo' => '6317', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x18', 'fabricante' => 'Ortosintese', 'quantidade' => 52, 'categoria' => 'trauma'],
            ['codigo' => '6318', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x20', 'fabricante' => 'Ortosintese', 'quantidade' => 58, 'categoria' => 'trauma'],
            ['codigo' => '6319', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x22', 'fabricante' => 'Ortosintese', 'quantidade' => 56, 'categoria' => 'trauma'],
            ['codigo' => '6320', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x24', 'fabricante' => 'Ortosintese', 'quantidade' => 56, 'categoria' => 'trauma'],
            ['codigo' => '6321', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x26', 'fabricante' => 'Ortosintese', 'quantidade' => 61, 'categoria' => 'trauma'],
            ['codigo' => '6322', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x28', 'fabricante' => 'Ortosintese', 'quantidade' => 46, 'categoria' => 'trauma'],
            ['codigo' => '6323', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x30', 'fabricante' => 'Ortosintese', 'quantidade' => 55, 'categoria' => 'trauma'],
            ['codigo' => '6324', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x32', 'fabricante' => 'Ortosintese', 'quantidade' => 59, 'categoria' => 'trauma'],
            ['codigo' => '6325', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x34', 'fabricante' => 'Ortosintese', 'quantidade' => 66, 'categoria' => 'trauma'],
            ['codigo' => '6326', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x36', 'fabricante' => 'Ortosintese', 'quantidade' => 39, 'categoria' => 'trauma'],
            ['codigo' => '6327', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x38', 'fabricante' => 'Ortosintese', 'quantidade' => 34, 'categoria' => 'trauma'],
            ['codigo' => '6328', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x40', 'fabricante' => 'Ortosintese', 'quantidade' => 29, 'categoria' => 'trauma'],
            ['codigo' => '6329', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x42', 'fabricante' => 'Ortosintese', 'quantidade' => 42, 'categoria' => 'trauma'],
            ['codigo' => '6330', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x44', 'fabricante' => 'Ortosintese', 'quantidade' => 36, 'categoria' => 'trauma'],
            ['codigo' => '6331', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x46', 'fabricante' => 'Ortosintese', 'quantidade' => 41, 'categoria' => 'trauma'],
            ['codigo' => '6332', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x48', 'fabricante' => 'Ortosintese', 'quantidade' => 38, 'categoria' => 'trauma'],
            ['codigo' => '6333', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x50', 'fabricante' => 'Ortosintese', 'quantidade' => 36, 'categoria' => 'trauma'],
            ['codigo' => '6334', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x55', 'fabricante' => 'Ortosintese', 'quantidade' => 24, 'categoria' => 'trauma'],
            ['codigo' => '6335', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x60', 'fabricante' => 'Ortosintese', 'quantidade' => 20, 'categoria' => 'trauma'],
            ['codigo' => '6336', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x65', 'fabricante' => 'Ortosintese', 'quantidade' => 26, 'categoria' => 'trauma'],
            ['codigo' => '6337', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x70', 'fabricante' => 'Ortosintese', 'quantidade' => 24, 'categoria' => 'trauma'],
            ['codigo' => '6338', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x75', 'fabricante' => 'Ortosintese', 'quantidade' => 26, 'categoria' => 'trauma'],
            ['codigo' => '6339', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x80', 'fabricante' => 'Ortosintese', 'quantidade' => 24, 'categoria' => 'trauma'],
            ['codigo' => '6340', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x85', 'fabricante' => 'Ortosintese', 'quantidade' => 22, 'categoria' => 'trauma'],
            ['codigo' => '6341', 'nome' => 'Parafuso Cortical Bloqueado', 'tamanho' => '5.0x90', 'fabricante' => 'Ortosintese', 'quantidade' => 22, 'categoria' => 'trauma'],

            // Parafuso Deslizante — Ortosintese
            ['codigo' => '4594/03', 'nome' => 'Parafuso Deslizante', 'tamanho' => '63mm', 'fabricante' => 'Ortosintese', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '4594/04', 'nome' => 'Parafuso Deslizante', 'tamanho' => '70mm', 'fabricante' => 'Ortosintese', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '4594/07', 'nome' => 'Parafuso Deslizante', 'tamanho' => '89mm', 'fabricante' => 'Ortosintese', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '4595/01', 'nome' => 'Parafuso Deslizante', 'tamanho' => '51mm', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '4595/03', 'nome' => 'Parafuso Deslizante', 'tamanho' => '63mm', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '4595/04', 'nome' => 'Parafuso Deslizante', 'tamanho' => '70mm', 'fabricante' => 'Ortosintese', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '4595/05', 'nome' => 'Parafuso Deslizante', 'tamanho' => '76mm', 'fabricante' => 'Ortosintese', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '4595/06', 'nome' => 'Parafuso Deslizante', 'tamanho' => '82mm', 'fabricante' => 'Ortosintese', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '4595/08', 'nome' => 'Parafuso Deslizante', 'tamanho' => '95mm', 'fabricante' => 'Ortosintese', 'quantidade' => 14, 'categoria' => 'trauma'],
            ['codigo' => '4595/09', 'nome' => 'Parafuso Deslizante', 'tamanho' => '102mm', 'fabricante' => 'Ortosintese', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '4595/10', 'nome' => 'Parafuso Deslizante', 'tamanho' => '108mm', 'fabricante' => 'Ortosintese', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '4595/11', 'nome' => 'Parafuso Deslizante', 'tamanho' => '114mm', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '4595/12', 'nome' => 'Parafuso Deslizante', 'tamanho' => '121mm', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],

            // Parafuso TI — Engimplan
            ['codigo' => '101.15008', 'nome' => 'Parafuso TI', 'tamanho' => '1,5x08', 'fabricante' => 'Engimplan', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '101.15010', 'nome' => 'Parafuso TI', 'tamanho' => '1,5x10', 'fabricante' => 'Engimplan', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '101.15012', 'nome' => 'Parafuso TI', 'tamanho' => '1,5x12', 'fabricante' => 'Engimplan', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '101.15014', 'nome' => 'Parafuso TI', 'tamanho' => '1,5x14', 'fabricante' => 'Engimplan', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '101.15016', 'nome' => 'Parafuso TI', 'tamanho' => '1,5x16', 'fabricante' => 'Engimplan', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '101.31010', 'nome' => 'Parafuso TI', 'tamanho' => '2,3x10', 'fabricante' => 'Engimplan', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '101.30008', 'nome' => 'Parafuso TI', 'tamanho' => '2,0x08', 'fabricante' => 'Engimplan', 'quantidade' => 11, 'categoria' => 'trauma'],
            ['codigo' => '101.30010', 'nome' => 'Parafuso TI', 'tamanho' => '2,0x10', 'fabricante' => 'Engimplan', 'quantidade' => 14, 'categoria' => 'trauma'],
            ['codigo' => '101.30012', 'nome' => 'Parafuso TI', 'tamanho' => '2,0x12', 'fabricante' => 'Engimplan', 'quantidade' => 16, 'categoria' => 'trauma'],
            ['codigo' => '101.30014', 'nome' => 'Parafuso TI', 'tamanho' => '2,0x14', 'fabricante' => 'Engimplan', 'quantidade' => 11, 'categoria' => 'trauma'],
            ['codigo' => '101.30016', 'nome' => 'Parafuso TI', 'tamanho' => '2,0x16', 'fabricante' => 'Engimplan', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '101.30018', 'nome' => 'Parafuso TI', 'tamanho' => '2,0x18', 'fabricante' => 'Engimplan', 'quantidade' => 2, 'categoria' => 'trauma'],

            // Parafuso Cortical 3,5 — IOL e Traumédica
            ['codigo' => '40103500103', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '10 MM', 'fabricante' => 'IOL', 'quantidade' => 32, 'categoria' => 'trauma'],
            ['codigo' => '40103500120', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '12 MM', 'fabricante' => 'IOL', 'quantidade' => 38, 'categoria' => 'trauma'],
            ['codigo' => '020614', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '14 MM', 'fabricante' => 'Traumédica', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '40103500162', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '16 MM', 'fabricante' => 'IOL', 'quantidade' => 14, 'categoria' => 'trauma'],
            ['codigo' => '40103500189', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '18 MM', 'fabricante' => 'IOL', 'quantidade' => 23, 'categoria' => 'trauma'],
            ['codigo' => '40103500200', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '20 MM', 'fabricante' => 'IOL', 'quantidade' => 29, 'categoria' => 'trauma'],
            ['codigo' => '40103500227', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '22 MM', 'fabricante' => 'IOL', 'quantidade' => 37, 'categoria' => 'trauma'],
            ['codigo' => '40103500243', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '24 MM', 'fabricante' => 'IOL', 'quantidade' => 39, 'categoria' => 'trauma'],
            ['codigo' => '40103500260', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '26 MM', 'fabricante' => 'IOL', 'quantidade' => 34, 'categoria' => 'trauma'],
            ['codigo' => '40103500286', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '28 MM', 'fabricante' => 'IOL', 'quantidade' => 44, 'categoria' => 'trauma'],
            ['codigo' => '40103500308', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '30 MM', 'fabricante' => 'IOL', 'quantidade' => 38, 'categoria' => 'trauma'],
            ['codigo' => '40103500324', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '32 MM', 'fabricante' => 'IOL', 'quantidade' => 28, 'categoria' => 'trauma'],
            ['codigo' => '40103500340', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '34 MM', 'fabricante' => 'IOL', 'quantidade' => 35, 'categoria' => 'trauma'],
            ['codigo' => '40103500367', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '36 MM', 'fabricante' => 'IOL', 'quantidade' => 29, 'categoria' => 'trauma'],
            ['codigo' => '40103500383', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '38 MM', 'fabricante' => 'IOL', 'quantidade' => 35, 'categoria' => 'trauma'],
            ['codigo' => '40103500405', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '40 MM', 'fabricante' => 'IOL', 'quantidade' => 29, 'categoria' => 'trauma'],
            ['codigo' => '40103500423', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '42 MM', 'fabricante' => 'IOL', 'quantidade' => 35, 'categoria' => 'trauma'],
            ['codigo' => '40103500447', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '44 MM', 'fabricante' => 'IOL', 'quantidade' => 37, 'categoria' => 'trauma'],
            ['codigo' => '40103500461', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '46 MM', 'fabricante' => 'IOL', 'quantidade' => 29, 'categoria' => 'trauma'],
            ['codigo' => '40103500485', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '48 MM', 'fabricante' => 'IOL', 'quantidade' => 34, 'categoria' => 'trauma'],
            ['codigo' => '40103500502', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '50 MM', 'fabricante' => 'IOL', 'quantidade' => 17, 'categoria' => 'trauma'],
            ['codigo' => '40103500553', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '55 MM', 'fabricante' => 'IOL', 'quantidade' => 30, 'categoria' => 'trauma'],
            ['codigo' => '40103500600', 'nome' => 'Parafuso Cortical 3,5', 'tamanho' => '60 MM', 'fabricante' => 'IOL', 'quantidade' => 27, 'categoria' => 'trauma'],

            // Parafuso Canulado 7.0 / R.16 — Traumédica
            ['codigo' => '031935', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x35', 'fabricante' => 'Traumédica', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '031940', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x40', 'fabricante' => 'Traumédica', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '031945', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x45', 'fabricante' => 'Traumédica', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '031950', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x50', 'fabricante' => 'Traumédica', 'quantidade' => 11, 'categoria' => 'trauma'],
            ['codigo' => '031955', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x55', 'fabricante' => 'Traumédica', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '031960', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x60', 'fabricante' => 'Traumédica', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '031965', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x65', 'fabricante' => 'Traumédica', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '031970', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x70', 'fabricante' => 'Traumédica', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '031975', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x75', 'fabricante' => 'Traumédica', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '031980', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x80', 'fabricante' => 'Traumédica', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '031985', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x85', 'fabricante' => 'Traumédica', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '031990', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x90', 'fabricante' => 'Traumédica', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '031995', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x95', 'fabricante' => 'Traumédica', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '319100', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x100', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '319105', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x105', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '319110', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x110', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '319115', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x115', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '319120', 'nome' => 'Parafuso Canulado 7.0 / R.16', 'tamanho' => '7.0x120', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],

            // Parafuso Canulado 7.0 / R.32 — IOL / Traumédica
            ['codigo' => '40177000351', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x35', 'fabricante' => 'IOL', 'quantidade' => 0, 'categoria' => 'trauma'],
            ['codigo' => '40177000402', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x40', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '40177000453', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x45', 'fabricante' => 'IOL', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '032050', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x50', 'fabricante' => 'Traumédica', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '032055', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x55', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '032060', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x60', 'fabricante' => 'Traumédica', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '032065', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x65', 'fabricante' => 'Traumédica', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '032070', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x70', 'fabricante' => 'Traumédica', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '032075', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x75', 'fabricante' => 'Traumédica', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '032080', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x80', 'fabricante' => 'Traumédica', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '032085', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x85', 'fabricante' => 'Traumédica', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '032090', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x90', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '032095', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x95', 'fabricante' => 'Traumédica', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '320100', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x100', 'fabricante' => 'Traumédica', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '320105', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x105', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '320110', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x110', 'fabricante' => 'Traumédica', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '320115', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x115', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '320120', 'nome' => 'Parafuso Canulado 7.0 / R.32', 'tamanho' => '7.0x120', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],

            // Parafuso Canulado 7.0 / RT — Traumédica
            ['codigo' => 'TRM-PC70RT-35', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x35', 'fabricante' => 'Traumédica', 'quantidade' => 11, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-40', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x40', 'fabricante' => 'Traumédica', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-45', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x45', 'fabricante' => 'Traumédica', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-50', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x50', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-55', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x55', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-60', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x60', 'fabricante' => 'Traumédica', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-65', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x65', 'fabricante' => 'Traumédica', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-70', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x70', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-75', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x75', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-80', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x80', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-85', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x85', 'fabricante' => 'Traumédica', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-90', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x90', 'fabricante' => 'Traumédica', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-95', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x95', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-100', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x100', 'fabricante' => 'Traumédica', 'quantidade' => 0, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-105', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x105', 'fabricante' => 'Traumédica', 'quantidade' => 0, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-110', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x110', 'fabricante' => 'Traumédica', 'quantidade' => 0, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-115', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x115', 'fabricante' => 'Traumédica', 'quantidade' => 0, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PC70RT-120', 'nome' => 'Parafuso Canulado 7.0 / RT', 'tamanho' => '7.0x120', 'fabricante' => 'Traumédica', 'quantidade' => 0, 'categoria' => 'trauma'],

            // Parafuso Interferência — Meta Bio e Traumédica
            ['codigo' => '2817-025', 'nome' => 'Parafuso Interferência', 'tamanho' => '7x20', 'fabricante' => 'Meta Bio', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '222720', 'nome' => 'Parafuso Interferência', 'tamanho' => '7x25', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '222730', 'nome' => 'Parafuso Interferência', 'tamanho' => '7x30', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '2818-020', 'nome' => 'Parafuso Interferência', 'tamanho' => '8x20', 'fabricante' => 'Meta Bio', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '223820', 'nome' => 'Parafuso Interferência', 'tamanho' => '8x20', 'fabricante' => 'Traumédica', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '223825', 'nome' => 'Parafuso Interferência', 'tamanho' => '8x25', 'fabricante' => 'Traumédica', 'quantidade' => 30, 'categoria' => 'trauma'],
            ['codigo' => '2818-030', 'nome' => 'Parafuso Interferência', 'tamanho' => '8x30', 'fabricante' => 'Meta Bio', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '223830', 'nome' => 'Parafuso Interferência', 'tamanho' => '8x30', 'fabricante' => 'Traumédica', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '2819-020', 'nome' => 'Parafuso Interferência', 'tamanho' => '9x20', 'fabricante' => 'Meta Bio', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '224920', 'nome' => 'Parafuso Interferência', 'tamanho' => '9x20', 'fabricante' => 'Traumédica', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '2819-025', 'nome' => 'Parafuso Interferência', 'tamanho' => '9x25', 'fabricante' => 'Meta Bio', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '2819-030', 'nome' => 'Parafuso Interferência', 'tamanho' => '9x30', 'fabricante' => 'Meta Bio', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '224930', 'nome' => 'Parafuso Interferência', 'tamanho' => '9x30', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '2820-025', 'nome' => 'Parafuso Interferência', 'tamanho' => '10x25', 'fabricante' => 'Meta Bio', 'quantidade' => 2, 'categoria' => 'trauma'],

            // Parafuso Cortical Titânio 4,5 e Bloqueado Titânio 5,0 — Ortosintese
            ['codigo' => '1507', 'nome' => 'Parafuso Cortical Em Titânio 4,5', 'tamanho' => '28mm', 'fabricante' => 'Ortosintese', 'quantidade' => 12, 'categoria' => 'trauma'],
            ['codigo' => '1509', 'nome' => 'Parafuso Cortical Em Titânio 4,5', 'tamanho' => '32mm', 'fabricante' => 'Ortosintese', 'quantidade' => 12, 'categoria' => 'trauma'],
            ['codigo' => '1510', 'nome' => 'Parafuso Cortical Em Titânio 4,5', 'tamanho' => '34mm', 'fabricante' => 'Ortosintese', 'quantidade' => 11, 'categoria' => 'trauma'],
            ['codigo' => '1511', 'nome' => 'Parafuso Cortical Em Titânio 4,5', 'tamanho' => '36mm', 'fabricante' => 'Ortosintese', 'quantidade' => 18, 'categoria' => 'trauma'],
            ['codigo' => '1512', 'nome' => 'Parafuso Cortical Em Titânio 4,5', 'tamanho' => '38mm', 'fabricante' => 'Ortosintese', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '1513', 'nome' => 'Parafuso Cortical Em Titânio 4,5', 'tamanho' => '40mm', 'fabricante' => 'Ortosintese', 'quantidade' => 12, 'categoria' => 'trauma'],
            ['codigo' => '1514', 'nome' => 'Parafuso Cortical Em Titânio 4,5', 'tamanho' => '42mm', 'fabricante' => 'Ortosintese', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '1473', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '18mm', 'fabricante' => 'Ortosintese', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '1535', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '24mm', 'fabricante' => 'Ortosintese', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '1477', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '26mm', 'fabricante' => 'Ortosintese', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '1537', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '28mm', 'fabricante' => 'Ortosintese', 'quantidade' => 12, 'categoria' => 'trauma'],
            ['codigo' => '1538', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '30mm', 'fabricante' => 'Ortosintese', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '1539', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '32mm', 'fabricante' => 'Ortosintese', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '1541', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '36mm', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '1484', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '40mm', 'fabricante' => 'Ortosintese', 'quantidade' => 17, 'categoria' => 'trauma'],
            ['codigo' => '1545', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '44mm', 'fabricante' => 'Ortosintese', 'quantidade' => 12, 'categoria' => 'trauma'],
            ['codigo' => '1490', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '55mm', 'fabricante' => 'Ortosintese', 'quantidade' => 11, 'categoria' => 'trauma'],
            ['codigo' => '1492', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '65mm', 'fabricante' => 'Ortosintese', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '1494', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '75mm', 'fabricante' => 'Ortosintese', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '1496', 'nome' => 'Parafuso Bloqueado Em Titânio 5,0', 'tamanho' => '85mm', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
        ];

        // Parafuso Canulado 4,5 RC (Multi-fornecedor: IOL e Ortosintese)
        $canulado45RC = [
            ['4,5x22', 10, 0], ['4,5x24', 2, 6], ['4,5x26', 10, 0], ['4,5x28', 4, 6],
            ['4,5x30', 9, 0],  ['4,5x32', 9, 0], ['4,5x34', 5, 4],  ['4,5x36', 6, 3],
            ['4,5x38', 6, 3],  ['4,5x40', 3, 1], ['4,5x42', 1, 4],  ['4,5x44', 9, 0],
            ['4,5x46', 4, 5],  ['4,5x48', 9, 0], ['4,5x50', 0, 0],  ['4,5x52', 4, 0],
            ['4,5x56', 4, 0],  ['4,5x60', 4, 0],
        ];
        foreach ($canulado45RC as [$tam, $qtyIol, $qtyOrt]) {
            $suffix = str_replace(',', '', $tam);
            $items[] = ['codigo' => "IOL-PC45RC-{$suffix}", 'nome' => 'Parafuso Canulado 4,5 RC', 'tamanho' => $tam, 'fabricante' => 'IOL', 'quantidade' => $qtyIol, 'categoria' => 'trauma'];
            if ($qtyOrt > 0) {
                $items[] = ['codigo' => "ORT-PC45RC-{$suffix}", 'nome' => 'Parafuso Canulado 4,5 RC', 'tamanho' => $tam, 'fabricante' => 'Ortosintese', 'quantidade' => $qtyOrt, 'categoria' => 'trauma'];
            }
        }

        // Parafuso Canulado 4,5 RT (Multi-fornecedor: IOL e Ortosintese)
        $canulado45RT = [
            ['4,5x22', 3, 6], ['4,5x24', 10, 0], ['4,5x26', 2, 5], ['4,5x28', 10, 0],
            ['4,5x30', 4, 6], ['4,5x32', 4, 6],  ['4,5x34', 4, 6], ['4,5x36', 4, 6],
            ['4,5x38', 4, 6], ['4,5x40', 5, 6],  ['4,5x42', 10, 0], ['4,5x44', 4, 6],
            ['4,5x46', 4, 6], ['4,5x48', 4, 6],  ['4,5x50', 4, 4], ['4,5x52', 5, 0],
            ['4,5x54', 3, 0], ['4,5x56', 2, 0],  ['4,5x60', 5, 0],
        ];
        foreach ($canulado45RT as [$tam, $qtyIol, $qtyOrt]) {
            $suffix = str_replace(',', '', $tam);
            $items[] = ['codigo' => "IOL-PC45RT-{$suffix}", 'nome' => 'Parafuso Canulado 4,5 RT', 'tamanho' => $tam, 'fabricante' => 'IOL', 'quantidade' => $qtyIol, 'categoria' => 'trauma'];
            if ($qtyOrt > 0) {
                $items[] = ['codigo' => "ORT-PC45RT-{$suffix}", 'nome' => 'Parafuso Canulado 4,5 RT', 'tamanho' => $tam, 'fabricante' => 'Ortosintese', 'quantidade' => $qtyOrt, 'categoria' => 'trauma'];
            }
        }

        return $items;
    }

    /**
     * Placas Ortopédicas e Bucomaxilofaciais (Ortosintese, IOL, Traumédica, Engimplan)
     */
    private function getPlatesItems(): array
    {
        return [
            // Placa Spin — Ortosintese
            ['codigo' => '6580/01', 'nome' => 'Placa Spin', 'tamanho' => '3F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6580/02', 'nome' => 'Placa Spin', 'tamanho' => '5F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6580/03', 'nome' => 'Placa Spin', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6580/04', 'nome' => 'Placa Spin', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6580/05', 'nome' => 'Placa Spin', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6580/06', 'nome' => 'Placa Spin', 'tamanho' => '12F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],

            // Placa 1/3 Cana Tubo Bloq — Ortosintese
            ['codigo' => '4207/03', 'nome' => 'Placa 1/3 Cana Tubo Bloq', 'tamanho' => '4F', 'fabricante' => 'Ortosintese', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '4207/04', 'nome' => 'Placa 1/3 Cana Tubo Bloq', 'tamanho' => '5F', 'fabricante' => 'Ortosintese', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '4207/05', 'nome' => 'Placa 1/3 Cana Tubo Bloq', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 15, 'categoria' => 'trauma'],
            ['codigo' => '4207/06', 'nome' => 'Placa 1/3 Cana Tubo Bloq', 'tamanho' => '7F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '4207/07', 'nome' => 'Placa 1/3 Cana Tubo Bloq', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '4207/09', 'nome' => 'Placa 1/3 Cana Tubo Bloq', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '4207/11', 'nome' => 'Placa 1/3 Cana Tubo Bloq', 'tamanho' => '12F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],

            // Placa DCP Pequenos Fragmentos Bloq — Ortosintese
            ['codigo' => '6570/01', 'nome' => 'Placa DCP Pequenos Fragmentos Bloq', 'tamanho' => '4F', 'fabricante' => 'Ortosintese', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '6570/02', 'nome' => 'Placa DCP Pequenos Fragmentos Bloq', 'tamanho' => '5F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6570/03', 'nome' => 'Placa DCP Pequenos Fragmentos Bloq', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '6570/04', 'nome' => 'Placa DCP Pequenos Fragmentos Bloq', 'tamanho' => '7F', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '6570/05', 'nome' => 'Placa DCP Pequenos Fragmentos Bloq', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '6570/06', 'nome' => 'Placa DCP Pequenos Fragmentos Bloq', 'tamanho' => '9F', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '6570/07', 'nome' => 'Placa DCP Pequenos Fragmentos Bloq', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6570/09', 'nome' => 'Placa DCP Pequenos Fragmentos Bloq', 'tamanho' => '12F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6570/10', 'nome' => 'Placa DCP Pequenos Fragmentos Bloq', 'tamanho' => '14F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],

            // Placa Distal Tibial Esquerda e Direita — Ortosintese
            ['codigo' => '6800/01', 'nome' => 'Placa Distal Tibial Esquerda', 'tamanho' => '4F', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '6800/02', 'nome' => 'Placa Distal Tibial Esquerda', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6800/03', 'nome' => 'Placa Distal Tibial Esquerda', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6800/04', 'nome' => 'Placa Distal Tibial Esquerda', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6801/01', 'nome' => 'Placa Distal Tibial Direita', 'tamanho' => '4F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6801/02', 'nome' => 'Placa Distal Tibial Direita', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '6801/03', 'nome' => 'Placa Distal Tibial Direita', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6801/04', 'nome' => 'Placa Distal Tibial Direita', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],

            // Placa de Reconstrução Bloqueada — Ortosintese
            ['codigo' => '6578/01', 'nome' => 'Placa de Reconstrução Bloqueada', 'tamanho' => '4F', 'fabricante' => 'Ortosintese', 'quantidade' => 10, 'categoria' => 'trauma'],
            ['codigo' => '6578/02', 'nome' => 'Placa de Reconstrução Bloqueada', 'tamanho' => '5F', 'fabricante' => 'Ortosintese', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => '6578/03', 'nome' => 'Placa de Reconstrução Bloqueada', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 14, 'categoria' => 'trauma'],
            ['codigo' => '6578/04', 'nome' => 'Placa de Reconstrução Bloqueada', 'tamanho' => '7F', 'fabricante' => 'Ortosintese', 'quantidade' => 12, 'categoria' => 'trauma'],
            ['codigo' => '6578/05', 'nome' => 'Placa de Reconstrução Bloqueada', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '6578/06', 'nome' => 'Placa de Reconstrução Bloqueada', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6578/07', 'nome' => 'Placa de Reconstrução Bloqueada', 'tamanho' => '12F', 'fabricante' => 'Ortosintese', 'quantidade' => 8, 'categoria' => 'trauma'],

            // Placa em T Oblíqua Direita e Esquerda — Ortosintese
            ['codigo' => '6576/01', 'nome' => 'Placa em T Oblíqua Direita', 'tamanho' => '3x3 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '6576/02', 'nome' => 'Placa em T Oblíqua Direita', 'tamanho' => '3x4 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6576/03', 'nome' => 'Placa em T Oblíqua Direita', 'tamanho' => '3x5 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '6576/04', 'nome' => 'Placa em T Oblíqua Direita', 'tamanho' => '3x7 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '6577/01', 'nome' => 'Placa em T Oblíqua Esquerda', 'tamanho' => '3x3 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '6577/02', 'nome' => 'Placa em T Oblíqua Esquerda', 'tamanho' => '3x4 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6577/03', 'nome' => 'Placa em T Oblíqua Esquerda', 'tamanho' => '3x5 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '6577/04', 'nome' => 'Placa em T Oblíqua Esquerda', 'tamanho' => '3x7 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],

            // Placa em T Reta Bloq. Peq. Frag. — Ortosintese
            ['codigo' => '6571', 'nome' => 'Placa em T Reta Bloq. Peq. Frag.', 'tamanho' => '3x3 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '6572', 'nome' => 'Placa em T Reta Bloq. Peq. Frag.', 'tamanho' => '3x5 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => '6573', 'nome' => 'Placa em T Reta Bloq. Peq. Frag.', 'tamanho' => '3x7 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6574', 'nome' => 'Placa em T Reta Bloq. Peq. Frag.', 'tamanho' => '4x4 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '6575', 'nome' => 'Placa em T Reta Bloq. Peq. Frag.', 'tamanho' => '4x6 FUROS', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],

            // Placa DCS Tubo — Ortosintese
            ['codigo' => '4589/05', 'nome' => 'Placa DCS Tubo', 'tamanho' => '4F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '4589/06', 'nome' => 'Placa DCS Tubo', 'tamanho' => '5F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '4589/01', 'nome' => 'Placa DCS Tubo', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '4589/07', 'nome' => 'Placa DCS Tubo', 'tamanho' => '7F', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '4589/02', 'nome' => 'Placa DCS Tubo', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '4589/03', 'nome' => 'Placa DCS Tubo', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '4589/04', 'nome' => 'Placa DCS Tubo', 'tamanho' => '12F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '4589/11', 'nome' => 'Placa DCS Tubo', 'tamanho' => '14F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '4589/13', 'nome' => 'Placa DCS Tubo', 'tamanho' => '16F', 'fabricante' => 'Ortosintese', 'quantidade' => 2, 'categoria' => 'trauma'],

            // Placa DHS Tubo — Ortosintese
            ['codigo' => '4571/01', 'nome' => 'Placa DHS Tubo', 'tamanho' => '3F', 'fabricante' => 'Ortosintese', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '4571/02', 'nome' => 'Placa DHS Tubo', 'tamanho' => '4F', 'fabricante' => 'Ortosintese', 'quantidade' => 7, 'categoria' => 'trauma'],
            ['codigo' => '4571/03', 'nome' => 'Placa DHS Tubo', 'tamanho' => '5F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '4571/04', 'nome' => 'Placa DHS Tubo', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '4571/05', 'nome' => 'Placa DHS Tubo', 'tamanho' => '7F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '4571/06', 'nome' => 'Placa DHS Tubo', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '4571/07', 'nome' => 'Placa DHS Tubo', 'tamanho' => '9F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '4571/08', 'nome' => 'Placa DHS Tubo', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '4571/09', 'nome' => 'Placa DHS Tubo', 'tamanho' => '12F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '4571/10', 'nome' => 'Placa DHS Tubo', 'tamanho' => '14F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '4571/12', 'nome' => 'Placa DHS Tubo', 'tamanho' => '18F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '4571/13', 'nome' => 'Placa DHS Tubo', 'tamanho' => '20F', 'fabricante' => 'Ortosintese', 'quantidade' => 2, 'categoria' => 'trauma'],

            // Placas Traumédica (Catálogo em reposição / Saldo 0)
            ['codigo' => 'TRM-PR13T-3F', 'nome' => 'Placa Reta 1/3 Tubo', 'tamanho' => '3F', 'fabricante' => 'Traumédica', 'quantidade' => 0, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PR13T-6F', 'nome' => 'Placa Reta 1/3 Tubo', 'tamanho' => '6F', 'fabricante' => 'Traumédica', 'quantidade' => 0, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PPFC-6F', 'nome' => 'Placa Peq. Frag. Comum', 'tamanho' => '6F', 'fabricante' => 'Traumédica', 'quantidade' => 0, 'categoria' => 'trauma'],
            ['codigo' => 'TRM-PDCPL-8F', 'nome' => 'Placa DCP Larga Grandes Fragmentos', 'tamanho' => '8F', 'fabricante' => 'Traumédica', 'quantidade' => 0, 'categoria' => 'trauma'],

            // Placa DCP Estreita Comum — IOL e Traumédica
            ['codigo' => '40203000056', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '5 Furos', 'fabricante' => 'IOL', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '060405', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '5 Furos', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '40203000064', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '6 Furos', 'fabricante' => 'IOL', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '060406', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '6 Furos', 'fabricante' => 'Traumédica', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '40203000072', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '7 Furos', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '40203000080', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '8 Furos', 'fabricante' => 'IOL', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '40203000099', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '9 Furos', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '060410', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '10 Furos', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '40203000102', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '10 Furos', 'fabricante' => 'IOL', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '060412', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '12 Furos', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '40203000129', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '12 Furos', 'fabricante' => 'IOL', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '40203000145', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '14 Furos', 'fabricante' => 'IOL', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '060414', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '14 Furos', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '060416', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '16 Furos', 'fabricante' => 'Traumédica', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '40203000161', 'nome' => 'Placa DCP Estreita Comum', 'tamanho' => '16 Furos', 'fabricante' => 'IOL', 'quantidade' => 1, 'categoria' => 'trauma'],

            // Placa Reta 1/3 Tubo DCP (Caixa Grandes Fragmentos) — IOL
            ['codigo' => '40204100046', 'nome' => 'Placa Reta 1/3 Tubo DCP', 'tamanho' => '04 Furos', 'fabricante' => 'IOL', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '40204100054', 'nome' => 'Placa Reta 1/3 Tubo DCP', 'tamanho' => '05 Furos', 'fabricante' => 'IOL', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '40204100062', 'nome' => 'Placa Reta 1/3 Tubo DCP', 'tamanho' => '06 Furos', 'fabricante' => 'IOL', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '40204100070', 'nome' => 'Placa Reta 1/3 Tubo DCP', 'tamanho' => '07 Furos', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '40204100089', 'nome' => 'Placa Reta 1/3 Tubo DCP', 'tamanho' => '08 Furos', 'fabricante' => 'IOL', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '40204100097', 'nome' => 'Placa Reta 1/3 Tubo DCP', 'tamanho' => '09 Furos', 'fabricante' => 'IOL', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '40204100100', 'nome' => 'Placa Reta 1/3 Tubo DCP', 'tamanho' => '10 Furos', 'fabricante' => 'IOL', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '40204100127', 'nome' => 'Placa Reta 1/3 Tubo DCP', 'tamanho' => '12 Furos', 'fabricante' => 'IOL', 'quantidade' => 2, 'categoria' => 'trauma'],

            // Mini e Micro Placas (Buco / Orbital) — Engimplan
            ['codigo' => '102.23706', 'nome' => 'Mini Placa Orbital', 'tamanho' => '6 Furos', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.23708', 'nome' => 'Mini Placa Orbital', 'tamanho' => '8 Furos', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.23400', 'nome' => 'Mini Placa L Esquerda', 'tamanho' => '6 MM', 'fabricante' => 'Engimplan', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '102.22004', 'nome' => 'Placa P/Buco Reta', 'tamanho' => '4 Furos', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.22106', 'nome' => 'Placa P/Buco Ponte Reta', 'tamanho' => '6 Furos', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.23820', 'nome' => 'Mini Placa P/Buco I', 'tamanho' => '20 MM', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.23102', 'nome' => 'Mini Placa X', 'tamanho' => 'Média', 'fabricante' => 'Engimplan', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '102.23204', 'nome' => 'Mini Placa T Ponte', 'tamanho' => '12 MM', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.23502', 'nome' => 'Mini Placa L Direita Ponte', 'tamanho' => '12 MM', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.23004', 'nome' => 'Mini Placa Reta', 'tamanho' => '4 Furos', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.13400', 'nome' => 'Micro Placa L Esquerda Ponte', 'tamanho' => '6 MM', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.13706', 'nome' => 'Micro Placa Orbital', 'tamanho' => '6 Furos', 'fabricante' => 'Engimplan', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '102.13708', 'nome' => 'Micro Placa Orbital', 'tamanho' => '8 Furos', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '102.13502', 'nome' => 'Micro Placa L Direita Ponte', 'tamanho' => '9 MM', 'fabricante' => 'Engimplan', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '102.13501', 'nome' => 'Micro Placa L Direita Ponte', 'tamanho' => '7 MM', 'fabricante' => 'Engimplan', 'quantidade' => 2, 'categoria' => 'trauma'],

            // Placa em T e Placa em L Direita/Esquerda — IOL
            ['codigo' => '40303001038', 'nome' => 'Placa em T', 'tamanho' => '03 Furos', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '40303001046', 'nome' => 'Placa em T', 'tamanho' => '04 Furos', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '40303001054', 'nome' => 'Placa em T', 'tamanho' => '05 Furos', 'fabricante' => 'IOL', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '40304001031', 'nome' => 'Placa em L Direita', 'tamanho' => '4,5x03', 'fabricante' => 'IOL', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '40304001040', 'nome' => 'Placa em L Direita', 'tamanho' => '4,5x04', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '40304001058', 'nome' => 'Placa em L Direita', 'tamanho' => '4,5x05', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '40304001066', 'nome' => 'Placa em L Direita', 'tamanho' => '4,5x06', 'fabricante' => 'IOL', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '40304001082', 'nome' => 'Placa em L Direita', 'tamanho' => '4,5x08', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '40304002038', 'nome' => 'Placa em L Esquerda', 'tamanho' => '4,5x03', 'fabricante' => 'IOL', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '40304002046', 'nome' => 'Placa em L Esquerda', 'tamanho' => '4,5x04', 'fabricante' => 'IOL', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '40304002054', 'nome' => 'Placa em L Esquerda', 'tamanho' => '4,5x05', 'fabricante' => 'IOL', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '40304002062', 'nome' => 'Placa em L Esquerda', 'tamanho' => '4,5x06', 'fabricante' => 'IOL', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '40304002089', 'nome' => 'Placa em L Esquerda', 'tamanho' => '4,5x08', 'fabricante' => 'IOL', 'quantidade' => 4, 'categoria' => 'trauma'],

            // Placa DCP Estreita Bloqueada, Pilão Tibial, DCP 5.0 Larga, Calcâneo, Miplet — Ortosintese
            ['codigo' => '6378/03', 'nome' => 'Placa DCP Estreita Bloqueada', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6378/05', 'nome' => 'Placa DCP Estreita Bloqueada', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '6378/09', 'nome' => 'Placa DCP Estreita Bloqueada', 'tamanho' => '12F', 'fabricante' => 'Ortosintese', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => '6378/10', 'nome' => 'Placa DCP Estreita Bloqueada', 'tamanho' => '14F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6378/11', 'nome' => 'Placa DCP Estreita Bloqueada', 'tamanho' => '16F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6802/01', 'nome' => 'Placa Para Pilão Tibial', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6802/02', 'nome' => 'Placa Para Pilão Tibial', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '6377/01', 'nome' => 'Placa DCP 5.0 Larga Bloqueada', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => '6377/03', 'nome' => 'Placa DCP 5.0 Larga Bloqueada', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '6377/05', 'nome' => 'Placa DCP 5.0 Larga Bloqueada', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 6, 'categoria' => 'trauma'],
            ['codigo' => '6377/06', 'nome' => 'Placa DCP 5.0 Larga Bloqueada', 'tamanho' => '12F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6377/07', 'nome' => 'Placa DCP 5.0 Larga Bloqueada', 'tamanho' => '14F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '6377/08', 'nome' => 'Placa DCP 5.0 Larga Bloqueada', 'tamanho' => '16F', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '4402/01', 'nome' => 'Placa para Calcâneo Esquerda', 'tamanho' => '14x60mm', 'fabricante' => 'Ortosintese', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => '4402/02', 'nome' => 'Placa para Calcâneo Direita', 'tamanho' => '14x60mm', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '6659/03', 'nome' => 'Placa Distal Femoral Direita - Miplet', 'tamanho' => '8F', 'fabricante' => 'Ortosintese', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '6659/04', 'nome' => 'Placa Distal Femoral Direita - Miplet', 'tamanho' => '10F', 'fabricante' => 'Ortosintese', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => '6660/01', 'nome' => 'Placa Distal Femoral Esquerda - Miplet', 'tamanho' => '4F', 'fabricante' => 'Ortosintese', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => '6660/02', 'nome' => 'Placa Distal Femoral Esquerda - Miplet', 'tamanho' => '6F', 'fabricante' => 'Ortosintese', 'quantidade' => 2, 'categoria' => 'trauma'],
        ];
    }

    /**
     * Bancadas 1 a 5 — Artroscopia, Esportiva e Descartáveis
     */
    private function getArthroscopyAndConsumablesItems(): array
    {
        return [
            // Sutura e Âncora
            ['codigo' => 'C6170H', 'nome' => 'Âncora Mini Revo', 'tamanho' => '3.1mm', 'fabricante' => 'ConMed / Mini Revo', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => 'SUT-POL-N5', 'nome' => 'Fio Poliéster nº 5', 'tamanho' => 'Com 4 und', 'fabricante' => 'Setormed', 'quantidade' => 20, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'SUT-POL-N2', 'nome' => 'Fio Poliéster nº 2', 'tamanho' => 'Com 1 und', 'fabricante' => 'Setormed', 'quantidade' => 63, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'INS-PIST-MEN', 'nome' => 'Pistola Sutura Meniscal', 'tamanho' => 'Padrão', 'fabricante' => 'Setormed', 'quantidade' => 5, 'categoria' => 'instrumental_geral', 'tipo' => 'instrumental', 'requer_lote' => false],

            // Bancada 1 — Descartáveis Cirúrgicos
            ['codigo' => 'SET-LAM-SER2', 'nome' => 'Lâmina p/ Serra tipo 2', 'tamanho' => 'Padrão', 'fabricante' => 'Setormed', 'quantidade' => 14, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'BLY-ELET-DESC', 'nome' => 'Eletrodo Descartável', 'tamanho' => 'Padrão', 'fabricante' => 'Blayco', 'quantidade' => 3, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'BRM-CAN-ABL', 'nome' => 'Cânulas para Ablação', 'tamanho' => 'Padrão', 'fabricante' => 'Bramsys', 'quantidade' => 3, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'BRM-CAN-BLQ100', 'nome' => 'Cânula de Bloqueio', 'tamanho' => '100mm', 'fabricante' => 'Bramsys', 'quantidade' => 3, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'BRM-CAN-BLQ150', 'nome' => 'Cânula de Bloqueio', 'tamanho' => '150mm', 'fabricante' => 'Bramsys', 'quantidade' => 2, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'RZK-PONT-62X3', 'nome' => 'Ponteira Dissector Reto', 'tamanho' => '62x3mm', 'fabricante' => 'Razek', 'quantidade' => 4, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'RZK-SHV-MINI', 'nome' => 'Shaver Mini', 'tamanho' => 'Padrão', 'fabricante' => 'Razek', 'quantidade' => 5, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'RZK-BROCA-DIA', 'nome' => 'Broca Diamantada', 'tamanho' => 'Padrão', 'fabricante' => 'Razek', 'quantidade' => 4, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'LGT-STICK-100', 'nome' => 'Light Sticker', 'tamanho' => '100mm', 'fabricante' => 'Setormed', 'quantidade' => 4, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'LGT-STICK-200', 'nome' => 'Light Sticker', 'tamanho' => '200mm', 'fabricante' => 'Setormed', 'quantidade' => 3, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],

            // Bancada 2 — Shavers
            ['codigo' => 'RZK-SHV-OSSO', 'nome' => 'Shaver Osso', 'tamanho' => 'Padrão', 'fabricante' => 'Razek', 'quantidade' => 7, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'SET-SHV-OSSO', 'nome' => 'Shaver Osso', 'tamanho' => 'Padrão', 'fabricante' => 'Setormed', 'quantidade' => 56, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'SET-SHV-MOLES', 'nome' => 'Shaver Partes Moles', 'tamanho' => 'Padrão', 'fabricante' => 'Setormed', 'quantidade' => 34, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'RZK-SHV-MOLES', 'nome' => 'Shaver Partes Moles', 'tamanho' => 'Padrão', 'fabricante' => 'Razek', 'quantidade' => 12, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],

            // Bancada 3 — Parafusos BioAbsorvíveis e Lâmina Sagital
            ['codigo' => 'BIO-PAR-7X23', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '7x23mm', 'fabricante' => 'RockScrew', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => 'BIO-PAR-8X23', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '8x23mm', 'fabricante' => 'RockScrew', 'quantidade' => 11, 'categoria' => 'trauma'],
            ['codigo' => 'BIO-PAR-8X28', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '8x28mm', 'fabricante' => 'RockScrew', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => 'BIO-PAR-9X23', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '9x23mm', 'fabricante' => 'RockScrew', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => 'BIO-PAR-9X28', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '9x28mm', 'fabricante' => 'RockScrew', 'quantidade' => 27, 'categoria' => 'trauma'],
            ['codigo' => 'BIO-PAR-9X35', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '9x35mm', 'fabricante' => 'RockScrew', 'quantidade' => 2, 'categoria' => 'trauma'],
            ['codigo' => 'BIO-PAR-10X28', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '10x28mm', 'fabricante' => 'RockScrew', 'quantidade' => 11, 'categoria' => 'trauma'],
            ['codigo' => 'RCK-BIO-6X20', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '6x20mm', 'fabricante' => 'RockScrew', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => 'RCK-BIO-7X30', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '7x30mm', 'fabricante' => 'RockScrew', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => 'RCK-BIO-9X30', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '9x30mm', 'fabricante' => 'RockScrew', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => 'RCK-BIO-10X30', 'nome' => 'Parafuso BioAbsorvível', 'tamanho' => '10x30mm', 'fabricante' => 'RockScrew', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => 'SET-LAM-SAG2', 'nome' => 'Lâmina Sagital II', 'tamanho' => '8x35mm', 'fabricante' => 'Setormed', 'quantidade' => 29, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],

            // Bancada 4 — Endobutton (Engimplan e Iconacy)
            ['codigo' => 'ENG-ENDO-15', 'nome' => 'Endobutton', 'tamanho' => '15mm', 'fabricante' => 'Engimplan', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => 'ICO-ENDO-15', 'nome' => 'Endobutton', 'tamanho' => '15mm', 'fabricante' => 'Iconacy', 'quantidade' => 4, 'categoria' => 'trauma'],
            ['codigo' => 'ICO-ENDO-20', 'nome' => 'Endobutton', 'tamanho' => '20mm', 'fabricante' => 'Iconacy', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => 'ICO-ENDO-25', 'nome' => 'Endobutton', 'tamanho' => '25mm', 'fabricante' => 'Iconacy', 'quantidade' => 8, 'categoria' => 'trauma'],
            ['codigo' => 'ENG-ENDO-25', 'nome' => 'Endobutton', 'tamanho' => '25mm', 'fabricante' => 'Engimplan', 'quantidade' => 5, 'categoria' => 'trauma'],
            ['codigo' => 'ICO-ENDO-30', 'nome' => 'Endobutton', 'tamanho' => '30mm', 'fabricante' => 'Iconacy', 'quantidade' => 12, 'categoria' => 'trauma'],
            ['codigo' => 'ENG-ENDO-30', 'nome' => 'Endobutton', 'tamanho' => '30mm', 'fabricante' => 'Engimplan', 'quantidade' => 1, 'categoria' => 'trauma'],
            ['codigo' => 'ENG-ENDO-35', 'nome' => 'Endobutton', 'tamanho' => '35mm', 'fabricante' => 'Engimplan', 'quantidade' => 9, 'categoria' => 'trauma'],
            ['codigo' => 'ENG-ENDO-40', 'nome' => 'Endobutton', 'tamanho' => '40mm', 'fabricante' => 'Engimplan', 'quantidade' => 2, 'categoria' => 'trauma'],

            // Bancada 5 — Guias, Fresas e Grampos
            ['codigo' => 'SET-GUIA-SUT4', 'nome' => 'Guia p/ Passador de Sutura tipo 4', 'tamanho' => '1,5mmx238mm', 'fabricante' => 'Setormed', 'quantidade' => 50, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'RZK-FRESA-SES22', 'nome' => 'Fresa Tipo SES 2.2', 'tamanho' => '70mm', 'fabricante' => 'Razek', 'quantidade' => 5, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'RZK-FRESA-ESFDIA', 'nome' => 'Fresa Esférica Diamantada', 'tamanho' => '3.5x70mm', 'fabricante' => 'Razek', 'quantidade' => 10, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'RZK-FRESA-SED', 'nome' => 'Fresa Tipo SED', 'tamanho' => '70mm', 'fabricante' => 'Razek', 'quantidade' => 3, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'RZK-FRESA-PE', 'nome' => 'Fresa p/ Pé', 'tamanho' => 'Padrão', 'fabricante' => 'Razek', 'quantidade' => 1, 'categoria' => 'consumivel_geral', 'tipo' => 'consumivel'],
            ['codigo' => 'TCH-GRAMP-12X10', 'nome' => 'Grampo Cirúrgico', 'tamanho' => '12x10x10', 'fabricante' => 'TechImport', 'quantidade' => 3, 'categoria' => 'trauma'],
            ['codigo' => 'TCH-GRAMP-10X10', 'nome' => 'Grampo Cirúrgico', 'tamanho' => '10x10x10', 'fabricante' => 'TechImport', 'quantidade' => 4, 'categoria' => 'trauma'],
        ];
    }
}


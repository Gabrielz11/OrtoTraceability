<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Kit\Domain\Models\KitTemplate;
use App\Modules\Kit\Domain\Models\KitTemplateItem;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Material\Domain\Models\MaterialLifecycleEvent;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Surgery\Domain\Models\Surgery;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Synthetic surgical kits and surgeries for local development and demos.
 *
 * Hospitals, surgeons, patients, dates and material usage are fictitious.
 * Dates are relative to the moment the seeder runs. No real clinical,
 * patient or company records are used.
 *
 * Depends on DemoCatalogAndStockSeeder (product codes).
 */
class DemoSurgeriesAndKitsSeeder extends Seeder
{
    private const HOSPITALS = ['Hospital Demo Norte', 'Hospital Demo Sul', 'Hospital Demo Central'];
    private const SURGEONS = ['Dr. Cirurgião Demo A', 'Dra. Cirurgiã Demo B', 'Dr. Cirurgião Demo C'];

    public function run(): void
    {
        $instrumentator = User::where('role', 'instrumentator')->first() ?? User::first();

        $this->seedKits();
        $this->seedPastSurgeries($instrumentator);
        $this->seedUpcomingSurgeries();
    }

    private function seedKits(): void
    {
        $kits = [
            [
                'nome'         => 'Kit Demo — Artroplastia Total de Quadril',
                'fabricante'   => DemoCatalogAndStockSeeder::HIP_MANUFACTURER,
                'procedimento' => 'Artroplastia Total de Quadril (ATQ)',
                'tipo_kit'     => 'implante',
                'descricao'    => 'Kit fictício: cúpulas acetabulares, liners, cabeças femorais e hastes em tamanhos sequenciais.',
                'items'        => [
                    ['DMO-HIP-SHELL-52', 1, 2, 'essencial'],
                    ['DMO-HIP-SHELL-54', 1, 2, 'essencial'],
                    ['DMO-HIP-SHELL-56', 1, 2, 'essencial'],
                    ['DMO-HIP-SHELL-58', 0, 1, 'sobressalente'],
                    ['DMO-HIP-LINER-52', 1, 2, 'essencial'],
                    ['DMO-HIP-LINER-54', 1, 2, 'essencial'],
                    ['DMO-HIP-LINER-56', 1, 2, 'essencial'],
                    ['DMO-HIP-HEAD-CER-S', 1, 1, 'essencial'],
                    ['DMO-HIP-HEAD-CER-M', 1, 2, 'essencial'],
                    ['DMO-HIP-HEAD-CER-L', 0, 1, 'sobressalente'],
                    ['DMO-HIP-STEM-LAT-3', 1, 2, 'essencial'],
                    ['DMO-HIP-STEM-LAT-4', 1, 2, 'essencial'],
                    ['DMO-HIP-STEM-STD-3', 1, 1, 'essencial'],
                    ['CSD-CEMENT-40', 0, 2, 'condicional'],
                ],
            ],
            [
                'nome'         => 'Kit Demo — Artroplastia Total de Joelho',
                'fabricante'   => DemoCatalogAndStockSeeder::KNEE_MANUFACTURER,
                'procedimento' => 'Artroplastia Total de Joelho (ATJ)',
                'tipo_kit'     => 'implante',
                'descricao'    => 'Kit fictício: componentes femorais, bases tibiais, inserts e componente patelar.',
                'items'        => [
                    ['EJS-KNEE-FEM-T3-L', 1, 1, 'essencial'],
                    ['EJS-KNEE-FEM-T3-R', 1, 1, 'essencial'],
                    ['EJS-KNEE-TIB-T3', 1, 2, 'essencial'],
                    ['EJS-KNEE-TIB-T4', 0, 1, 'sobressalente'],
                    ['EJS-KNEE-INS-T3-10', 1, 2, 'essencial'],
                    ['EJS-KNEE-INS-T3-12', 1, 2, 'essencial'],
                    ['EJS-KNEE-PAT-33', 1, 1, 'essencial'],
                    ['CSD-CEMENT-ATB-40', 1, 2, 'essencial'],
                ],
            ],
            [
                'nome'         => 'Kit Demo — Trauma Pequenos Fragmentos',
                'fabricante'   => DemoCatalogAndStockSeeder::TRAUMA_MANUFACTURER,
                'procedimento' => 'Osteossíntese de Fraturas (Trauma)',
                'tipo_kit'     => 'implante',
                'descricao'    => 'Kit fictício: placas bloqueadas e parafusos corticais, bloqueados e canulados.',
                'items'        => [
                    ['FTD-PLT-DCP-35-6F', 1, 2, 'essencial'],
                    ['FTD-PLT-REC-35-6F', 1, 1, 'essencial'],
                    ['FTD-PLT-TUB-35-6F', 1, 1, 'essencial'],
                    ['FTD-SCR-COR-35-20', 4, 8, 'essencial'],
                    ['FTD-SCR-LCK-35-16', 4, 8, 'essencial'],
                    ['FTD-SCR-LCK-35-24', 4, 8, 'essencial'],
                    ['FTD-SCR-CAN-70-50', 0, 2, 'condicional'],
                ],
            ],
            [
                'nome'         => 'Kit Demo — Artroscopia e Reconstrução Ligamentar',
                'fabricante'   => DemoCatalogAndStockSeeder::SPORTS_MANUFACTURER,
                'procedimento' => 'Artroscopia e Ligamentoplastia',
                'tipo_kit'     => 'implante',
                'descricao'    => 'Kit fictício: lâminas shaver, botões de fixação, parafusos de interferência, âncoras e fios.',
                'items'        => [
                    ['SMD-SHAVER-BONE', 1, 2, 'essencial'],
                    ['SMD-SHAVER-SOFT', 1, 2, 'essencial'],
                    ['SMD-BUTTON-20', 1, 2, 'essencial'],
                    ['SMD-INTF-8-25', 1, 2, 'essencial'],
                    ['SMD-BIO-9-28', 0, 1, 'sobressalente'],
                    ['SMD-ANCHOR-31', 0, 2, 'condicional'],
                    ['CSD-SUTURE-2', 2, 4, 'essencial'],
                ],
            ],
        ];

        foreach ($kits as $kitData) {
            $kit = KitTemplate::updateOrCreate(
                ['nome' => $kitData['nome']],
                [
                    'fabricante'   => $kitData['fabricante'],
                    'procedimento' => $kitData['procedimento'],
                    'tipo_kit'     => $kitData['tipo_kit'],
                    'descricao'    => $kitData['descricao'],
                    'ativo'        => true,
                ]
            );

            foreach ($kitData['items'] as [$codigo, $min, $rec, $crit]) {
                $product = ProductTemplate::where('codigo', $codigo)->first();
                if (! $product) {
                    continue;
                }

                KitTemplateItem::updateOrCreate(
                    ['kit_template_id' => $kit->id, 'product_template_id' => $product->id],
                    ['quantidade_minima' => $min, 'quantidade_recomendada' => $rec, 'criticidade' => $crit]
                );
            }
        }
    }

    /**
     * Completed surgeries with materials marked as used, to populate history,
     * lifecycle events and audit views.
     */
    private function seedPastSurgeries(?User $actor): void
    {
        $past = [
            [60, 0, 0, 'Artroplastia total de quadril.', ['DMO-HIP-SHELL-58', 'DMO-HIP-LINER-58', 'DMO-HIP-HEAD-CER-S', 'DMO-HIP-STEM-LAT-3']],
            [52, 0, 0, 'Artroplastia total de quadril.', ['DMO-HIP-SHELL-54', 'DMO-HIP-LINER-54', 'DMO-HIP-HEAD-CER-M', 'DMO-HIP-STEM-STD-3']],
            [45, 1, 1, 'Artroplastia total de quadril.', ['DMO-HIP-SHELL-56', 'DMO-HIP-LINER-56', 'DMO-HIP-HEAD-CER-L', 'DMO-HIP-STEM-STD-2']],
            [38, 2, 2, 'Artroplastia total de joelho.', ['EJS-KNEE-FEM-T3-R', 'EJS-KNEE-TIB-T3', 'EJS-KNEE-INS-T3-10', 'EJS-KNEE-PAT-33']],
            [30, 2, 2, 'Osteossíntese com placa bloqueada.', ['FTD-PLT-DCP-35-6F', 'FTD-SCR-LCK-35-16', 'FTD-SCR-LCK-35-16', 'FTD-SCR-COR-35-20']],
            [21, 1, 1, 'Reconstrução ligamentar artroscópica.', ['SMD-BUTTON-20', 'SMD-INTF-8-25']],
            [14, 0, 0, 'Artroplastia total de quadril com fixação complementar.', ['DMO-HIP-SHELL-52', 'DMO-HIP-LINER-52', 'DMO-HIP-HEAD-CER-M', 'DMO-HIP-STEM-LAT-4', 'SMD-ANCHOR-31']],
        ];

        $serial = 5000;

        foreach ($past as $i => [$daysAgo, $hospital, $surgeon, $notes, $codes]) {
            $date = now()->subDays($daysAgo)->setTime(8, 0);

            $surgery = Surgery::create([
                'data_hora'   => $date,
                'hospital'    => self::HOSPITALS[$hospital],
                'medico'      => self::SURGEONS[$surgeon],
                'paciente'    => sprintf('Paciente Demo H-%03d', $i + 101),
                'status'      => 'realizada',
                'observacoes' => $notes . ' Registro fictício.',
            ]);

            foreach ($codes as $codigo) {
                $serial++;
                $material = Material::create([
                    'nome'         => $this->productName($codigo),
                    'lote'         => sprintf('LOT-DEMO-HIST-%02d', $i + 1),
                    'numero_serie' => sprintf('SN-DEMO-HIST-%d', $serial),
                    'validade'     => $date->copy()->addYears(3),
                    'fabricante'   => $this->productManufacturer($codigo),
                    'status'       => 'implantado_usado',
                    'observacoes'  => 'Material fictício para demonstração.',
                ]);

                $surgery->materials()->attach($material->id, ['acao' => 'usado']);

                if ($actor) {
                    MaterialLifecycleEvent::create([
                        'event_type'  => 'material.used',
                        'material_id' => $material->id,
                        'surgery_id'  => $surgery->id,
                        'actor_id'    => $actor->id,
                        'actor_role'  => $actor->role ?? 'instrumentator',
                        'occurred_at' => $date->copy()->addHours(2),
                        'payload'     => [
                            'surgery_id'   => $surgery->id,
                            'codigo_item'  => $codigo,
                            'status_final' => 'implantado_usado',
                        ],
                    ]);
                }
            }
        }
    }

    /**
     * Scheduled surgeries with reserved materials, to exercise linking,
     * usage validation and the surgical-center panel.
     */
    private function seedUpcomingSurgeries(): void
    {
        $upcoming = [
            [2, 8, 0, 0, 'ATQ-201', 'Artroplastia total de quadril.', ['DMO-HIP-SHELL-54', 'DMO-HIP-LINER-54', 'DMO-HIP-HEAD-CER-M', 'DMO-HIP-STEM-LAT-3']],
            [4, 10, 2, 2, 'ATJ-202', 'Artroplastia total de joelho direito.', ['EJS-KNEE-FEM-T3-R', 'EJS-KNEE-TIB-T4', 'EJS-KNEE-INS-T3-12', 'EJS-KNEE-PAT-33']],
            [5, 14, 1, 1, 'TRM-203', 'Osteossíntese de tíbia distal.', ['FTD-PLT-TIBD-6F', 'FTD-SCR-LCK-35-24', 'FTD-SCR-CAN-70-40']],
        ];

        foreach ($upcoming as $i => [$daysAhead, $hour, $hospital, $surgeon, $patientCode, $notes, $codes]) {
            $surgery = Surgery::create([
                'data_hora'   => now()->addDays($daysAhead)->setTime($hour, 0),
                'hospital'    => self::HOSPITALS[$hospital],
                'medico'      => self::SURGEONS[$surgeon],
                'paciente'    => "Paciente Demo {$patientCode}",
                'status'      => 'agendada',
                'observacoes' => $notes . ' Registro fictício.',
            ]);

            foreach ($codes as $j => $codigo) {
                $material = Material::create([
                    'nome'         => $this->productName($codigo),
                    'lote'         => sprintf('LOT-DEMO-RES-%d%02d', $i + 1, $j + 1),
                    'numero_serie' => sprintf('SN-DEMO-RES-%d%02d', $i + 1, $j + 1),
                    'validade'     => now()->addMonths(24),
                    'fabricante'   => $this->productManufacturer($codigo),
                    'status'       => 'reservado',
                ]);

                $surgery->materials()->attach($material->id, ['acao' => 'reservado']);
            }
        }
    }

    private function productName(string $codigo): string
    {
        $product = ProductTemplate::where('codigo', $codigo)->first();

        return $product ? "{$product->nome} ({$codigo})" : $codigo;
    }

    private function productManufacturer(string $codigo): string
    {
        return ProductTemplate::where('codigo', $codigo)->value('fabricante') ?? 'Fabricante Demo';
    }
}

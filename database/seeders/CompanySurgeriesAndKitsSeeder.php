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

class CompanySurgeriesAndKitsSeeder extends Seeder
{
    public function run(): void
    {
        $instrumentador = User::where('role', 'instrumentator')->first() ?? User::first();

        $this->seedBancadaKits();
        $this->seedHistoricalHipSurgeries($instrumentador);
        $this->seedUpcomingCompanySurgeries();
    }

    /**
     * Cria os 4 Kits Cirúrgicos baseados nas Bancadas das planilhas
     */
    private function seedBancadaKits(): void
    {
        $kits = [
            [
                'nome'         => 'Bancada 1 e 4 — Kit Prótese Total de Quadril (Medacta)',
                'fabricante'   => 'Medacta',
                'procedimento' => 'Artroplastia Total de Quadril (ATQ)',
                'tipo_kit'     => 'implante',
                'descricao'    => 'Kit completo de implantes Medacta para Prótese de Quadril: Componentes Acetabulares (48 a 60mm), Liners DMF/DMI 28mm, Cabeças Femorais Cerâmica/Aço e Hastes LAT/STD.',
                'items'        => [
                    ['01.26.52MB', 1, 2, 'essencial', 'Componente Acetabular 52 DMF'],
                    ['01.26.54MB', 1, 2, 'essencial', 'Componente Acetabular 54 DMG'],
                    ['01.26.56MB', 1, 2, 'essencial', 'Componente Acetabular 56 DMH'],
                    ['01.26.58MB', 0, 2, 'sobressalente', 'Componente Acetabular 58 DMI'],
                    ['01.26.2852MHC', 1, 2, 'essencial', 'Liner 28mm DMF 52'],
                    ['01.26.2854MHC', 1, 2, 'essencial', 'Liner 28mm DMG 54'],
                    ['01.26.2856MHC', 1, 2, 'essencial', 'Liner 28mm DMH 56'],
                    ['01.26.2858MHC', 0, 2, 'sobressalente', 'Liner 28mm DMI 58'],
                    ['01.29.201', 1, 1, 'essencial', 'Cabeça Cerâmica S'],
                    ['01.29.202', 1, 2, 'essencial', 'Cabeça Cerâmica M'],
                    ['01.29.203', 0, 1, 'sobressalente', 'Cabeça Cerâmica L'],
                    ['01.12.022', 0, 1, 'sobressalente', 'Haste STD 2'],
                    ['01.12.023', 1, 1, 'essencial', 'Haste STD 3'],
                    ['01.12.033', 1, 2, 'essencial', 'Haste LAT 3'],
                    ['01.12.034', 1, 2, 'essencial', 'Haste LAT 4'],
                    ['01.12.035', 0, 2, 'sobressalente', 'Haste LAT 5'],
                ],
            ],
            [
                'nome'         => 'Bancada 2 e 3 — Kit Prótese Total de Joelho (Implanet)',
                'fabricante'   => 'Implanet',
                'procedimento' => 'Artroplastia Total de Joelho (ATJ)',
                'tipo_kit'     => 'implante',
                'descricao'    => 'Kit de Prótese de Joelho Implanet: Inserts Tibiais Ultra Congruentes (T2 a T6), Componentes Femorais ESQ/DIR, Bases Tibiais Cimentadas e Componentes Patelares.',
                'items'        => [
                    ['140206', 1, 2, 'essencial', 'Insert Tibial T2 10MM'],
                    ['140209', 1, 2, 'essencial', 'Insert Tibial T3 10MM'],
                    ['140212', 1, 2, 'essencial', 'Insert Tibial T4 10MM'],
                    ['140050', 1, 2, 'essencial', 'Comp. Femoral T3 ESQ'],
                    ['140058', 1, 2, 'essencial', 'Comp. Femoral T3 DIR'],
                    ['140107', 1, 2, 'essencial', 'Comp. Tibial Móvel Cimentado T4'],
                    ['140108', 0, 2, 'sobressalente', 'Comp. Tibial Móvel Cimentado T5'],
                    ['140145', 1, 2, 'essencial', 'Componente Patelar 33/10'],
                    ['140154', 0, 1, 'condicional', 'Haste Extensora Tibial 11/55mm'],
                ],
            ],
            [
                'nome'         => 'Caixa Trauma — Pequenos e Grandes Fragmentos (Ortosintese / IOL)',
                'fabricante'   => 'Ortosintese / IOL',
                'procedimento' => 'Osteossíntese de Fraturas (Trauma)',
                'tipo_kit'     => 'implante',
                'descricao'    => 'Composição de placas DCP/Tubo/Reconstrução e parafusos corticais, bloqueados e canulados 3.5mm, 4.5mm, 5.0mm e 7.0mm.',
                'items'        => [
                    ['6570/03', 1, 2, 'essencial', 'Placa DCP Peq. Frag. Bloq 6F'],
                    ['6578/03', 1, 2, 'essencial', 'Placa Reconstrução Bloqueada 6F'],
                    ['4207/05', 1, 2, 'essencial', 'Placa 1/3 Cana Tubo Bloq 6F'],
                    ['40203000072', 1, 2, 'essencial', 'Placa DCP Estreita Comum 7F (IOL)'],
                    ['4994', 4, 8, 'essencial', 'Parafuso Cortical Bloqueado 3,5x16'],
                    ['4998', 4, 8, 'essencial', 'Parafuso Cortical Bloqueado 3,5x24'],
                    ['4210/06', 4, 8, 'essencial', 'Parafuso Cortical Comum 3,5x20'],
                    ['6320', 4, 6, 'essencial', 'Parafuso Cortical Bloqueado 5.0x24'],
                    ['031950', 2, 4, 'condicional', 'Parafuso Canulado 7.0x50 R.16'],
                ],
            ],
            [
                'nome'         => 'Bancadas 1 a 5 — Kit Artroscopia e Reconstrução Ligamentar',
                'fabricante'   => 'Razek / Setormed / Engimplan / Iconacy',
                'procedimento' => 'Artroscopia e Ligamentoplastia (LCA / Ombro)',
                'tipo_kit'     => 'implante',
                'descricao'    => 'Kit de medicina esportiva e artroscopia com Shavers, Endobuttons, Parafusos de Interferência/Bioabsorvíveis, Âncoras e Fios de Sutura.',
                'items'        => [
                    ['SET-SHV-OSSO', 1, 2, 'essencial', 'Shaver Osso Setormed'],
                    ['SET-SHV-MOLES', 1, 2, 'essencial', 'Shaver Partes Moles Setormed'],
                    ['ICO-ENDO-20', 1, 2, 'essencial', 'Endobutton 20mm Iconacy'],
                    ['ENG-ENDO-25', 0, 2, 'sobressalente', 'Endobutton 25mm Engimplan'],
                    ['223825', 1, 2, 'essencial', 'Parafuso Interferência 8x25 Traumédica'],
                    ['BIO-PAR-9X28', 1, 2, 'essencial', 'Parafuso BioAbsorvível 9x28mm'],
                    ['C6170H', 1, 2, 'condicional', 'Âncora 3.1 Mini Revo'],
                    ['SUT-POL-N2', 2, 4, 'essencial', 'Fio Poliéster nº 2'],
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

            foreach ($kitData['items'] as [$codigo, $min, $rec, $crit, $obs]) {
                $product = ProductTemplate::where('codigo', $codigo)->first();
                if ($product) {
                    KitTemplateItem::updateOrCreate(
                        [
                            'kit_template_id'     => $kit->id,
                            'product_template_id' => $product->id,
                        ],
                        [
                            'quantidade_minima'      => $min,
                            'quantidade_recomendada' => $rec,
                            'criticidade'            => $crit,
                            'observacoes'            => $obs,
                        ]
                    );
                }
            }
        }
    }

    /**
     * Popula as 7 cirurgias reais da planilha de Prótese de Quadril (2018)
     * preservando a privacidade com nomes fictícios de médicos e pacientes.
     */
    private function seedHistoricalHipSurgeries(?User $actor): void
    {
        $historicalSurgeries = [
            [
                'data_hora'   => '2018-10-29 08:30:00',
                'hospital'    => 'Hospital Santa Casa Misericórdia',
                'medico'      => 'Dr. Henrique Vasconcelos (CRM 45812)',
                'paciente'    => 'Marcos Vinícius Alencar (Pct. #H-101)',
                'status'      => 'realizada',
                'observacoes' => 'Prótese Total de Quadril — Mapa cirúrgico 29/10/2018 (DMI 58 + Cerâmica S + Haste 3 LAT).',
                'materials'   => [
                    ['codigo' => '01.26.58MB',    'nome' => 'Componente Acetabular 58 — DMI (01.26.58MB)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.29.201',     'nome' => 'Cabeça do Componente S — Cerâmica (01.29.201)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.12.033',     'nome' => 'Haste do Componente 3 — LAT (01.12.033)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.26.2858MHC', 'nome' => 'Liner 28MM — DMI (01.26.2858MHC)', 'fabricante' => 'Medacta', 'qtd' => 1],
                ],
            ],
            [
                'data_hora'   => '2018-10-30 09:00:00',
                'hospital'    => 'Hospital Santa Casa Misericórdia',
                'medico'      => 'Dr. Henrique Vasconcelos (CRM 45812)',
                'paciente'    => 'Roberto Eduardo Peixoto (Pct. #H-102)',
                'status'      => 'realizada',
                'observacoes' => 'Prótese Total de Quadril — Mapa cirúrgico 30/10/2018 (Componentes 54 DMG / 56 DMH, Cabeças M/L Cerâmica e Hastes 3 STD / 5 LAT).',
                'materials'   => [
                    ['codigo' => '01.26.54MB',    'nome' => 'Componente Acetabular 54 — DMG (01.26.54MB)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.26.56MB',    'nome' => 'Componente Acetabular 56 — DMH (01.26.56MB)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.29.202',     'nome' => 'Cabeça do Componente M — Cerâmica (01.29.202)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.29.203',     'nome' => 'Cabeça do Componente L — Cerâmica (01.29.203)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.26.2854MHC', 'nome' => 'Liner 28mm — DMG (01.26.2854MHC)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.26.2856MHC', 'nome' => 'Liner 28mm — DMH (01.26.56MB/MHC)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.12.023',     'nome' => 'Haste do Componente 3 — STD (01.12.023)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.12.035',     'nome' => 'Haste do Componente 5 — LAT (01.12.035)', 'fabricante' => 'Medacta', 'qtd' => 1],
                ],
            ],
            [
                'data_hora'   => '2018-11-05 10:00:00',
                'hospital'    => 'Hospital São Lucas',
                'medico'      => 'Dr. Leonardo Tavares (CRM 51290)',
                'paciente'    => 'Cláudio Renato Monteiro (Pct. #H-103)',
                'status'      => 'realizada',
                'observacoes' => 'Prótese Total de Quadril — Mapa cirúrgico 05/11/2018 (DMH 56 + Cerâmica L + Haste 2 STD).',
                'materials'   => [
                    ['codigo' => '01.26.56MB',    'nome' => 'Componente Acetabular 56 — DMH (01.26.56MB)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.29.203',     'nome' => 'Cabeça do Componente L — Cerâmica (01.29.203)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.12.022',     'nome' => 'Haste do Componente 2 — STD (01.12.022)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.26.2856MHC', 'nome' => 'Liner 28mm — DMH (01.26.2856MHC)', 'fabricante' => 'Medacta', 'qtd' => 1],
                ],
            ],
            [
                'data_hora'   => '2018-11-07 08:00:00',
                'hospital'    => 'Hospital Regional Ortopédico',
                'medico'      => 'Dra. Beatriz Nogueira (CRM 60344)',
                'paciente'    => 'Gustavo Henrique Furtado (Pct. #H-104)',
                'status'      => 'realizada',
                'observacoes' => 'Prótese Total de Quadril — Mapa cirúrgico 07/11/2018 (DMF 52 + Cerâmica M + Haste 4 LAT).',
                'materials'   => [
                    ['codigo' => '01.26.52MB',    'nome' => 'Componente Acetabular 52 — DMF (01.26.52MB)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.29.202',     'nome' => 'Cabeça do Componente M — Cerâmica (01.29.202)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.12.034',     'nome' => 'Haste do Componente 4 — LAT (01.12.034)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.26.2852MHC', 'nome' => 'Liner 28mm — DMF (01.26.2852MHC)', 'fabricante' => 'Medacta', 'qtd' => 1],
                ],
            ],
            [
                'data_hora'   => '2018-11-14 13:30:00',
                'hospital'    => 'Hospital Regional Ortopédico',
                'medico'      => 'Dra. Beatriz Nogueira (CRM 60344)',
                'paciente'    => 'Otávio Augusto Siqueira (Pct. #H-105)',
                'status'      => 'realizada',
                'observacoes' => 'Prótese Total de Quadril — Mapa cirúrgico 14/11/2018 (DMH 56 + Cerâmica L + Haste 3 STD).',
                'materials'   => [
                    ['codigo' => '01.26.56MB',    'nome' => 'Componente Acetabular 56 — DMH (01.26.56MB)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.29.203',     'nome' => 'Cabeça do Componente L — Cerâmica (01.29.203)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.12.023',     'nome' => 'Haste do Componente 3 — STD (01.12.023)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.26.2856MHC', 'nome' => 'Liner 28mm — DMH (01.26.2856MHC)', 'fabricante' => 'Medacta', 'qtd' => 1],
                ],
            ],
            [
                'data_hora'   => '2018-11-19 11:00:00',
                'hospital'    => 'Hospital São Lucas',
                'medico'      => 'Dr. Leonardo Tavares (CRM 51290)',
                'paciente'    => 'Helena Cristina Magalhães (Pct. #H-106)',
                'status'      => 'realizada',
                'observacoes' => 'Prótese Total de Quadril — Mapa cirúrgico 19/11/2018 (DMG 54 + Cerâmica S + Haste 4 LAT).',
                'materials'   => [
                    ['codigo' => '01.26.54MB',    'nome' => 'Componente Acetabular 54 — DMG (01.26.54MB)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.29.201',     'nome' => 'Cabeça do Componente S — Cerâmica (01.29.201)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.12.034',     'nome' => 'Haste do Componente 4 — LAT (01.12.034)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.26.2854MHC', 'nome' => 'Liner 28mm — DMG (01.26.2854MHC)', 'fabricante' => 'Medacta', 'qtd' => 1],
                ],
            ],
            [
                'data_hora'   => '2018-12-12 07:30:00',
                'hospital'    => 'Hospital São Lucas',
                'medico'      => 'Dr. Leonardo Tavares (CRM 51290)',
                'paciente'    => 'Sérgio Murilo Cavalcanti (Pct. #H-107)',
                'status'      => 'realizada',
                'observacoes' => 'Prótese Total de Quadril c/ fixação complementar — Mapa cirúrgico 12/12/2018 (DMI 58 + Cerâmica M + Haste 5 STD + 2x Âncora 3.1 Mini Revo).',
                'materials'   => [
                    ['codigo' => '01.26.58MB',    'nome' => 'Componente Acetabular 58 — DMI (01.26.58MB)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.29.202',     'nome' => 'Cabeça do Componente M — Cerâmica (01.29.202)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.12.025',     'nome' => 'Haste do Componente 5 — STD (01.12.025)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => '01.26.2858MHC', 'nome' => 'Liner 28MM — DMI (01.26.2858MHC)', 'fabricante' => 'Medacta', 'qtd' => 1],
                    ['codigo' => 'C6170H',        'nome' => 'Âncora 3.1 Mini Revo (C6170H)', 'fabricante' => 'ConMed / Mini Revo', 'qtd' => 2],
                ],
            ],
        ];

        $serialCounter = 5000;

        foreach ($historicalSurgeries as $sIdx => $sData) {
            $surgeryDate = Carbon::parse($sData['data_hora']);

            $surgery = Surgery::create([
                'data_hora'   => $surgeryDate,
                'hospital'    => $sData['hospital'],
                'medico'      => $sData['medico'],
                'paciente'    => $sData['paciente'],
                'status'      => $sData['status'],
                'observacoes' => $sData['observacoes'],
            ]);

            foreach ($sData['materials'] as $mItem) {
                $qty = $mItem['qtd'] ?? 1;
                for ($i = 0; $i < $qty; $i++) {
                    $serialCounter++;
                    $material = Material::create([
                        'nome'         => $mItem['nome'],
                        'lote'         => sprintf('L18-%02d-%s', $sIdx + 1, preg_replace('/[^A-Za-z0-9]/', '', $mItem['codigo'])),
                        'numero_serie' => sprintf('SN-HIST-%d', $serialCounter),
                        'validade'     => $surgeryDate->copy()->addYears(3),
                        'fabricante'   => $mItem['fabricante'],
                        'status'       => 'implantado_usado',
                        'observacoes'  => 'Registro importado da planilha histórica de Prótese de Quadril.',
                    ]);

                    $surgery->materials()->attach($material->id, ['acao' => 'usado']);

                    if ($actor) {
                        MaterialLifecycleEvent::create([
                            'event_type'  => 'material.used',
                            'material_id' => $material->id,
                            'surgery_id'  => $surgery->id,
                            'actor_id'    => $actor->id,
                            'actor_role'  => $actor->role ?? 'instrumentator',
                            'occurred_at' => $surgeryDate->copy()->addHours(2),
                            'payload'     => [
                                'surgery_id'   => $surgery->id,
                                'codigo_item'  => $mItem['codigo'],
                                'status_final' => 'implantado_usado',
                            ],
                        ]);
                    }
                }
            }
        }
    }

    /**
     * Cria cirurgias agendadas atuais utilizando os produtos reais das bancadas (Quadril, Joelho e Trauma)
     * para permitir testes imediatos de vinculação, uso e painel de centro cirúrgico.
     */
    private function seedUpcomingCompanySurgeries(): void
    {
        $upcoming = [
            [
                'data_hora'   => now()->addDays(2)->setHour(8)->setMinute(30),
                'hospital'    => 'Hospital São Lucas',
                'medico'      => 'Dr. Leonardo Tavares (CRM 51290)',
                'paciente'    => 'Fernando Gabriel Ribeiro (Pct. #ATQ-201)',
                'status'      => 'agendada',
                'observacoes' => 'Artroplastia Total de Quadril (Bancada 1 Medacta — Kit 54 DMG reservado).',
                'reserved'    => [
                    ['nome' => 'Componente Acetabular 54 — DMG (01.26.54MB)', 'lote' => 'LOT-MED-2026A', 'sn' => 'SN-MED-9001', 'fab' => 'Medacta'],
                    ['nome' => 'Liner 28mm — DMG (01.26.2854MHC)',            'lote' => 'LOT-MED-2026B', 'sn' => 'SN-MED-9002', 'fab' => 'Medacta'],
                    ['nome' => 'Cabeça do Componente M — Cerâmica (01.29.202)', 'lote' => 'LOT-MED-2026C', 'sn' => 'SN-MED-9003', 'fab' => 'Medacta'],
                    ['nome' => 'Haste Lateralizada 3 — LAT (01.12.033)',      'lote' => 'LOT-MED-2026D', 'sn' => 'SN-MED-9004', 'fab' => 'Medacta'],
                ],
            ],
            [
                'data_hora'   => now()->addDays(4)->setHour(10)->setMinute(0),
                'hospital'    => 'Hospital Regional Ortopédico',
                'medico'      => 'Dra. Beatriz Nogueira (CRM 60344)',
                'paciente'    => 'Patrícia Vieira Mendonça (Pct. #ATJ-202)',
                'status'      => 'agendada',
                'observacoes' => 'Artroplastia Total de Joelho Direito (Bancada 2 e 3 Implanet — T3 DIR).',
                'reserved'    => [
                    ['nome' => 'Componente Fem. Reten. Cruz. Cim. T3 DIR (140058)', 'lote' => 'LOT-IMP-301', 'sn' => 'SN-IMP-9101', 'fab' => 'Implanet'],
                    ['nome' => 'Componente Tibial Móvel Cimentado T4 (140107)',     'lote' => 'LOT-IMP-302', 'sn' => 'SN-IMP-9102', 'fab' => 'Implanet'],
                    ['nome' => 'Ins Tibial Ultra Cong. T3 — 12MM (140210)',         'lote' => 'LOT-IMP-303', 'sn' => 'SN-IMP-9103', 'fab' => 'Implanet'],
                    ['nome' => 'Componente Patelar — 33/10 (140145)',               'lote' => 'LOT-IMP-304', 'sn' => 'SN-IMP-9104', 'fab' => 'Implanet'],
                ],
            ],
            [
                'data_hora'   => now()->addDays(5)->setHour(14)->setMinute(0),
                'hospital'    => 'Hospital Santa Casa Misericórdia',
                'medico'      => 'Dr. Henrique Vasconcelos (CRM 45812)',
                'paciente'    => 'Lucas Emanuel Cardoso (Pct. #TRM-203)',
                'status'      => 'agendada',
                'observacoes' => 'Osteossíntese de Tíbia Distal + Artroscopia Assistida (Caixa Ortosintese / Razek).',
                'reserved'    => [
                    ['nome' => 'Placa Distal Tibial Direita — 6F (6801/02)',         'lote' => 'LOT-ORT-401', 'sn' => 'SN-ORT-9201', 'fab' => 'Ortosintese'],
                    ['nome' => 'Parafuso Cortical Bloqueado 3,5 — 3,5x24 (4998)',   'lote' => 'LOT-ORT-402', 'sn' => 'SN-ORT-9202', 'fab' => 'Ortosintese'],
                    ['nome' => 'Parafuso Canulado 4,5 RC — 4,5x36 (IOL-PC45RC-45x36)', 'lote' => 'LOT-IOL-403', 'sn' => 'SN-IOL-9203', 'fab' => 'IOL'],
                ],
            ],
        ];

        foreach ($upcoming as $uData) {
            $surgery = Surgery::create([
                'data_hora'   => $uData['data_hora'],
                'hospital'    => $uData['hospital'],
                'medico'      => $uData['medico'],
                'paciente'    => $uData['paciente'],
                'status'      => $uData['status'],
                'observacoes' => $uData['observacoes'],
            ]);

            foreach ($uData['reserved'] as $rMat) {
                $material = Material::create([
                    'nome'         => $rMat['nome'],
                    'lote'         => $rMat['lote'],
                    'numero_serie' => $rMat['sn'],
                    'validade'     => now()->addMonths(24),
                    'fabricante'   => $rMat['fab'],
                    'status'       => 'reservado',
                ]);

                $surgery->materials()->attach($material->id, ['acao' => 'reservado']);
            }
        }
    }
}

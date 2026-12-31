<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Authorization\Application\Services\AuthorizationService;
use App\Modules\Identity\Domain\Models\Tenant;
use App\Modules\Kit\Domain\Models\KitTemplate;
use App\Modules\Kit\Domain\Models\KitTemplateItem;
use App\Modules\Kit\Domain\Models\SurgeryKit;
use App\Modules\Kit\Domain\Models\SurgeryKitItem;
use App\Modules\Material\Domain\Models\Material;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Surgery\Domain\Models\Surgery;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Itens sem tenant_id só são alcançados pelo registro pai da URL, e regras `exists`
 * não aceitam registro de outro tenant nem excluído.
 */
class NestedItemIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        'authorization_items', 'kit_template_items', 'surgery_kit_items', 'surgery_kits', 'stock_items',
        'material_items', 'surgery_material', 'material_lifecycle_events', 'audit_logs',
    ];

    /** Registros do tenant autenticado. */
    private array $own;

    /** Segundo conjunto no mesmo tenant: outro registro pai. */
    private array $sibling;

    /** Conjunto de outro tenant. */
    private array $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $tenantB = Tenant::create(['slug' => 'tenant-b-iso', 'name' => 'Tenant B Iso', 'active' => true]);
        $this->foreign = $this->makeSet($tenantB->id, 'B');
        app(AuthorizationService::class)->confirm($this->foreign['authorization'], 'complete');

        $this->sibling = $this->makeSet(Tenant::ensureDefault()->id, 'A2');
        $this->own = $this->makeSet(Tenant::ensureDefault()->id, 'A1');
    }

    public static function foreignParents(): array
    {
        return ['outro tenant' => ['foreign'], 'outro registro pai' => ['sibling']];
    }

    #[DataProvider('foreignParents')]
    public function test_authorization_item_is_removed_only_through_its_authorization(string $set): void
    {
        $this->assertRefused(fn () => $this->delete(route('authorizations.remove-item', [
            $this->own['authorization'], $this->{$set}['authorizationItem']->id,
        ])));
    }

    #[DataProvider('foreignParents')]
    public function test_stock_is_linked_only_to_a_slot_of_the_kit_in_the_url(string $set): void
    {
        $this->assertRefused(fn () => $this->post(
            route('surgery-kits.vincular-item', [$this->own['kit'], $this->{$set}['slot']->id]),
            ['stock_item_id' => $this->own['stock']->id],
        ));
    }

    #[DataProvider('foreignParents')]
    public function test_stock_is_unlinked_only_from_a_slot_of_the_kit_in_the_url(string $set): void
    {
        $slot = $this->{$set}['slot'];
        $slot->update(['stock_item_id' => $this->{$set}['stock']->id]);

        $this->assertRefused(fn () => $this->delete(
            route('surgery-kits.desvincular-item', [$this->own['kit'], $slot->id]),
        ));
    }

    #[DataProvider('foreignParents')]
    public function test_template_item_is_removed_only_through_its_template(string $set): void
    {
        // Item sem kit montado: sem a checagem, a exclusão passa.
        $item = KitTemplateItem::create($this->templateItem($this->{$set}['template'], $this->{$set}['product']));

        $this->assertRefused(fn () => $this->delete(
            route('kit-templates.remove-item', [$this->own['template'], $item->id]),
        ));
    }

    #[DataProvider('foreignParents')]
    public function test_results_are_recorded_only_for_slots_of_the_kit_and_all_or_nothing(string $set): void
    {
        // O item válido vem primeiro: nada pode ser gravado.
        $this->assertRefused(fn () => $this->post(route('surgery-kits.registrar-resultados', $this->own['kit']), [
            'itens' => [
                $this->own['slot']->id    => ['resultado' => 'descartado'],
                $this->{$set}['slot']->id => ['resultado' => 'descartado'],
            ],
        ]));
    }

    public function test_results_are_validated_for_every_item_before_the_first_write(): void
    {
        $spare = SurgeryKitItem::create([
            'surgery_kit_id'       => $this->own['kit']->id,
            'kit_template_item_id' => $this->own['titem']->id,
            'categoria'            => 'sobressalente',
            'resultado'            => 'pendente',
        ]);
        $before = $this->snapshot();

        $this->post(route('surgery-kits.registrar-resultados', $this->own['kit']), [
            'itens' => [
                $this->own['slot']->id => ['resultado' => 'descartado'],
                $spare->id             => ['resultado' => 'implantado_usado'],
            ],
        ])->assertSessionHas('error');

        $this->assertSame($before, $this->snapshot());
    }

    public function test_item_with_an_unreachable_authorization_is_never_removed(): void
    {
        $before = $this->snapshot();

        try {
            app(AuthorizationService::class)->removeItem($this->foreign['authorizationItem']->fresh());
            $this->fail('A remoção deveria ter sido recusada.');
        } catch (DomainException) {
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_items_of_the_own_parent_keep_working(): void
    {
        $slot = $this->own['slot'];

        $this->post(route('surgery-kits.vincular-item', [$this->own['kit'], $slot]), ['stock_item_id' => $this->own['stock']->id])
            ->assertSessionHas('success');
        $this->delete(route('surgery-kits.desvincular-item', [$this->own['kit'], $slot]))->assertSessionHas('success');
        $this->post(route('surgery-kits.registrar-resultados', $this->own['kit']), [
            'itens' => [$slot->id => ['resultado' => 'descartado']],
        ])->assertSessionHas('success');
        $this->delete(route('authorizations.remove-item', [$this->own['authorization'], $this->own['authorizationItem']]))
            ->assertSessionHas('success');

        $item = KitTemplateItem::create($this->templateItem($this->own['template'], $this->own['product']));
        $this->delete(route('kit-templates.remove-item', [$this->own['template'], $item]))->assertSessionHas('success');

        $this->assertSame('descartado', $slot->fresh()->resultado);
        $this->assertDatabaseMissing('authorization_items', ['id' => $this->own['authorizationItem']->id]);
        $this->assertDatabaseMissing('kit_template_items', ['id' => $item->id]);
    }

    /** campo => [campo, chave do registro, envio] */
    public static function existsFields(): array
    {
        return [
            'kit_template_id'     => ['kit_template_id', 'template', 'postKit'],
            'material_id'         => ['material_id', 'material', 'postLink'],
            'stock_item_id (link)' => ['stock_item_id', 'stock', 'postLinkStock'],
            'stock_item_id (kit)' => ['stock_item_id', 'stock', 'postSlot'],
            'product_template_id' => ['product_template_id', 'product', 'postTemplateItem'],
            'surgery_id'          => ['surgery_id', 'surgery', 'postStatus'],
        ];
    }

    #[DataProvider('existsFields')]
    public function test_id_of_another_tenant_fails_validation(string $field, string $key, string $send): void
    {
        $before = $this->snapshot();

        $this->{$send}($this->foreign[$key]->id)->assertSessionHasErrors($field);

        $this->assertSame($before, $this->snapshot());
    }

    /** Campos cuja tabela tem deleted_at. */
    public static function softDeletableFields(): array
    {
        return array_diff_key(self::existsFields(), ['kit_template_id' => null, 'product_template_id' => null]);
    }

    #[DataProvider('softDeletableFields')]
    public function test_id_of_a_deleted_record_fails_validation(string $field, string $key, string $send): void
    {
        $record = $this->sibling[$key];
        $record->delete();
        $before = $this->snapshot();

        $this->{$send}($record->id)->assertSessionHasErrors($field);

        $this->assertSame($before, $this->snapshot());
    }

    private function postKit(int $id)
    {
        return $this->post(route('surgery-kits.store', $this->own['surgery']), ['kit_template_id' => $id]);
    }

    private function postLink(int $id)
    {
        return $this->post(route('surgeries.link', $this->own['surgery']), ['material_id' => $id]);
    }

    private function postLinkStock(int $id)
    {
        return $this->post(route('surgeries.link_stock', $this->own['surgery']), ['stock_item_id' => $id]);
    }

    private function postSlot(int $id)
    {
        return $this->post(route('surgery-kits.vincular-item', [$this->own['kit'], $this->own['slot']]), ['stock_item_id' => $id]);
    }

    private function postTemplateItem(int $id)
    {
        return $this->post(route('kit-templates.add-item', $this->own['template']), [
            'product_template_id' => $id, 'quantidade_minima' => 1, 'quantidade_recomendada' => 1, 'criticidade' => 'essencial',
        ]);
    }

    private function postStatus(int $id)
    {
        return $this->post(route('materials.change_status', $this->own['material']), ['status' => 'reservado', 'surgery_id' => $id]);
    }

    private function assertRefused(callable $request): void
    {
        $before = $this->snapshot();

        $request()->assertNotFound();

        $this->assertSame($before, $this->snapshot());
    }

    private function snapshot(): array
    {
        $state = [];
        foreach (self::TABLES as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $state;
    }

    private function templateItem(KitTemplate $template, ProductTemplate $product): array
    {
        return [
            'kit_template_id' => $template->id, 'product_template_id' => $product->id,
            'quantidade_minima' => 1, 'quantidade_recomendada' => 1, 'criticidade' => 'essencial',
        ];
    }

    private function makeSet(int $tenantId, string $label): array
    {
        $user = User::factory()->create(['tenant_id' => $tenantId, 'role' => 'admin']);
        $this->actingAs($user);

        $product = ProductTemplate::create(['codigo' => "ISO-$label", 'nome' => "Produto $label", 'fabricante' => 'DemoMed', 'tipo' => 'consumivel', 'categoria' => 'trauma']);
        $stock = StockItem::create(['product_template_id' => $product->id, 'quantidade' => 1, 'status' => 'em_estoque']);
        $surgery = Surgery::factory()->create();
        $material = Material::factory()->create(['status' => 'em_estoque']);
        $template = KitTemplate::create(['nome' => "Kit $label", 'fabricante' => 'DemoMed', 'procedimento' => 'Procedimento Demo', 'tipo_kit' => 'implante']);
        $titem = KitTemplateItem::create($this->templateItem($template, $product));
        $kit = SurgeryKit::create(['surgery_id' => $surgery->id, 'kit_template_id' => $template->id, 'status' => 'em_separacao', 'created_by' => $user->id]);
        $slot = SurgeryKitItem::create(['surgery_kit_id' => $kit->id, 'kit_template_item_id' => $titem->id, 'categoria' => 'essencial', 'resultado' => 'pendente']);
        $authorization = app(AuthorizationService::class)->store($surgery, ['plano_saude' => 'Operadora Demo', 'status' => 'recebida'], [['descricao_produto' => 'Item Demo', 'quantidade_autorizada' => 1]]);
        $authorizationItem = $authorization->items->first();

        return compact('product', 'stock', 'surgery', 'material', 'template', 'titem', 'kit', 'slot', 'authorization', 'authorizationItem');
    }
}

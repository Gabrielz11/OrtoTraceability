<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\AuditEngine\Domain\Models\AuditRun;
use App\Modules\Kit\Domain\Models\KitTemplate;
use App\Modules\Stock\Domain\Models\ProductTemplate;
use App\Modules\Stock\Domain\Models\StockItem;
use App\Modules\Surgery\Domain\Models\Surgery;
use App\Modules\Traceability\Application\Services\CustodyLedgerService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Gate da Fase 1: roda o DatabaseSeeder e usa a aplicação por HTTP.
 */
class SeededEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    private const DEMO_ACCOUNTS = [
        'admin@demo.com'          => ['admin', 'tenant-demo-a'],
        'instrumentador@demo.com' => ['instrumentator', 'tenant-demo-a'],
        'auditor@demo.com'        => ['auditor', 'tenant-demo-a'],
        'admin.b@demo.com'        => ['admin', 'tenant-demo-b'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
    }

    public function test_seed_leaves_no_record_without_tenant(): void
    {
        $tables = ['users', 'surgeries', 'stock_items', 'product_templates', 'material_items', 'kit_templates'];

        foreach ($tables as $table) {
            $this->assertSame(0, DB::table($table)->whereNull('tenant_id')->count(), "tenant_id nulo em {$table}");
        }
    }

    public function test_seeded_surgeries_are_linked_to_their_hospital(): void
    {
        $this->assertSame(0, DB::table('surgeries')->whereNull('hospital_organization_id')->count());
        $this->assertSame(0, DB::table('surgeries as s')
            ->join('organizations as o', 'o.id', '=', 's.hospital_organization_id')
            ->whereColumn('s.tenant_id', '!=', 'o.tenant_id')->count());
    }

    public function test_seeded_stock_is_in_the_ledger_once(): void
    {
        $events = fn () => DB::table('custody_events')->where('source_system', 'backfill')->count();
        $loaded = $events();
        $this->assertGreaterThan(50, $loaded);

        // O almoxarifado é o do cenário demo, não um segundo.
        $tenant = User::where('email', 'admin@demo.com')->firstOrFail()->tenant_id;
        $this->assertSame(['OT-WH-A'], DB::table('locations')->where('tenant_id', $tenant)->where('kind', 'warehouse')->pluck('code')->all());

        Artisan::call('custody:backfill-stock');
        $this->assertSame($loaded, $events());
        $this->assertTrue(app(CustodyLedgerService::class)->reconstructBalances($tenant)['consistent']);
    }

    public function test_demo_accounts_are_unified(): void
    {
        foreach (self::DEMO_ACCOUNTS as $email => [$role, $slug]) {
            $user = User::where('email', $email)->firstOrFail();

            $this->assertSame($role, $user->role, $email);
            $this->assertSame($slug, $user->tenant->slug, $email);
            $this->assertTrue(Hash::check('password', $user->password), $email);
        }
    }

    public function test_every_visible_link_responds_ok_for_each_role(): void
    {
        $surgery = Surgery::where('paciente', 'Paciente A-001')->firstOrFail();

        foreach (['admin@demo.com', 'instrumentador@demo.com', 'auditor@demo.com'] as $email) {
            $this->actingAs(User::where('email', $email)->firstOrFail());

            $pages = [route('dashboard'), route('surgeries.index'), route('surgeries.show', $surgery)];
            $links = [];

            foreach ($pages as $page) {
                $html = $this->get($page)->assertOk()->getContent();
                preg_match_all('/<a\s[^>]*href="([^"#]+)"/', $html, $matches);
                $links = array_merge($links, $matches[1]);
            }

            $links = array_unique(array_map('html_entity_decode', $links));
            $this->assertNotEmpty($links);

            foreach ($links as $link) {
                $status = $this->get($link)->getStatusCode();
                $this->assertSame(200, $status, "{$email} -> {$link}");
            }
        }
    }

    public function test_two_audits_in_a_row_on_the_same_seeded_surgery(): void
    {
        $this->actingAs(User::where('email', 'admin@demo.com')->firstOrFail());
        $surgery = Surgery::where('paciente', 'Paciente C-003')->firstOrFail();

        $this->post(route('surgeries.audit.run', $surgery))->assertRedirect()->assertSessionHas('success');
        $this->post(route('surgeries.audit.run', $surgery))->assertRedirect()->assertSessionHas('success');

        $this->assertSame(2, AuditRun::where('surgery_id', $surgery->id)->count());
    }

    public function test_tenant_a_admin_cannot_open_tenant_b_product(): void
    {
        $productB = ProductTemplate::where('codigo', 'OT-SCREW-B')->firstOrFail();

        $this->actingAs(User::where('email', 'admin@demo.com')->firstOrFail());

        $this->get(route('stock.products.show', $productB->id))->assertNotFound();
    }

    public function test_demo_kits_have_stock_for_every_essential_item(): void
    {
        $kits = KitTemplate::where('nome', 'like', 'Kit Demo%')->with('items.productTemplate')->get();
        $this->assertCount(4, $kits);

        $missing = [];

        foreach ($kits as $kit) {
            foreach ($kit->items->where('criticidade', 'essencial') as $item) {
                $available = StockItem::where('product_template_id', $item->product_template_id)
                    ->where('status', 'em_estoque')
                    ->where('quantidade', '>=', $item->quantidade_minima)
                    ->get()
                    ->reject(fn (StockItem $stock) => $stock->isExpired());

                if ($available->isEmpty()) {
                    $missing[] = $item->productTemplate->codigo;
                }
            }
        }

        $this->assertSame([], $missing, 'Itens essenciais sem estoque suficiente em um único lote.');
    }

    public function test_layouts_do_not_depend_on_cdn_scripts(): void
    {
        $pages = [$this->get(route('login'))->assertOk()->getContent()];

        $this->actingAs(User::where('email', 'admin@demo.com')->firstOrFail());
        $pages[] = $this->get(route('dashboard'))->assertOk()->getContent();

        foreach ($pages as $html) {
            $this->assertStringNotContainsString('cdn.tailwindcss.com', $html);
            $this->assertStringNotContainsString('unpkg.com', $html);
        }
    }
}

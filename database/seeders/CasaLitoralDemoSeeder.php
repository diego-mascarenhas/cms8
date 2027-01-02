<?php

namespace Database\Seeders;

use App\Enums\AdPlatform;
use App\Enums\AdPublishStatus;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\ContactInteractionType;
use App\Enums\EmailFolder;
use App\Enums\GrowhitDepartmentKey;
use App\Enums\PaidAdCampaignStatus;
use App\Enums\PaidAdObjective;
use App\Enums\ProductCatalogStatus;
use App\Enums\ProductStockStatus;
use App\Models\Automation;
use App\Models\Brand;
use App\Models\CalendarEvent;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Contact;
use App\Models\ContactAbsence;
use App\Models\ContactIntent;
use App\Models\ContactInteraction;
use App\Models\ContactSentiment;
use App\Models\ContactSentimentHistory;
use App\Models\ContactStatus;
use App\Models\ContactValoration;
use App\Models\ContactWeeklyAvailability;
use App\Models\Conversation;
use App\Models\Country;
use App\Models\Currency;
use App\Models\Email;
use App\Models\Enterprise;
use App\Models\EnterpriseBillingAddress;
use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\Fare;
use App\Models\FareType;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\List60;
use App\Models\Mailbox;
use App\Models\Message;
use App\Models\MessageType;
use App\Models\Module;
use App\Models\Opportunity;
use App\Models\OpportunityStage;
use App\Models\Order;
use App\Models\PaidAdCampaign;
use App\Models\PaidAdCampaignPlatform;
use App\Models\Product;
use App\Models\Project;
use App\Models\Source;
use App\Models\Store;
use App\Models\Task;
use App\Models\TaskBoard;
use App\Models\Team;
use App\Models\TeamSnapshot;
use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Models\User;
use App\Services\AutomationFlowGraphSyncer;
use App\Services\DefaultAssistantFlowPromptsService;
use App\Services\Demo\DemoTeamReset;
use App\Services\Finance\FinancialProjectionHistoryGenerator;
use App\Services\ProductVariantCatalogService;
use App\Services\TeamSnapshotService;
use App\Support\CalendarEventDateTimeParser;
use App\Support\DemoTeam;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * Rebuilds the public Demo team as Casa Litoral, a multibrand clothing company.
 *
 * Run: php artisan db:seed --class=CasaLitoralDemoSeeder
 * Or:  php artisan demo:rebuild
 */
class CasaLitoralDemoSeeder extends Seeder
{
    public const TEAM_DISPLAY_NAME = 'Casa Litoral';

    public const WHATSAPP_LINE = '5493415550100';

    public const HISTORY_YEARS = 2;

    /**
     * @var list<string>
     */
    private const MODULES = [
        'today', 'contacts', 'clients', 'collaborators', 'list60', 'services', 'projects',
        'opportunities', 'tasks', 'surveys', 'meetings', 'products', 'stores', 'orders',
        'invoices', 'payments', 'incomes', 'expenses', 'financial', 'enterprises',
        'departments', 'users', 'campaigns', 'paid_ads', 'mailer', 'templates', 'mail',
        'chat', 'tickets', 'funnel', 'automations', 'prompts', 'landings', 'cms', 'academy',
        'affiliates', 'performance_insights',
    ];

    public function run(): void
    {
        $team = $this->ensureDemoTeam();
        $this->command?->info('🧹 Removing previous Demo team content...');
        app(DemoTeamReset::class)->wipe($team->fresh());

        $team = $team->fresh();
        $this->enableModules($team);
        $owner = $this->prepareOwner($team);
        $staff = $this->seedStaff($team, $owner);
        $departments = $this->seedDepartments($team);
        $this->seedPositions($team, $departments, $staff);
        $this->seedAvatars($team, $staff);

        $this->call(OpportunityStageSeeder::class);

        $currencyId = (int) (Currency::query()->where('code', 'ARS')->value('id') ?? Currency::query()->value('id'));
        $stores = $this->seedStores($team);
        $brands = $this->seedBrands($team);
        $products = $this->seedCatalog($team, $stores, $brands, $currencyId);
        $clients = $this->seedClients($team, $owner, $staff, $currencyId);
        $this->seedOrders($team, $stores, $products, $clients, $currencyId);
        $this->seedTickets($team, $owner, $staff, $clients);
        $this->seedCommunications($team, $owner, $clients);
        $this->seedMarketing($team, $owner);
        $this->seedProjectsAndTasks($team, $staff, $clients);
        $this->seedBoardTasks($team, $staff);
        $this->seedClientInsights($team, $owner, $staff);
        $this->seedCollaboratorProfiles($team);
        $this->seedAutomations($team);
        $this->seedPrompts($team);
        $this->seedMailerMessages($team);
        $this->seedMeetings($team, $staff);
        $this->seedFinance($team, $clients, $currencyId);

        $team->setSetting('mail_from_name', self::TEAM_DISPLAY_NAME, [
            'type' => 'string',
            'group' => 'mail',
        ]);
        $team->setSetting('whatsapp_from', self::WHATSAPP_LINE, [
            'type' => 'string',
            'group' => 'whatsapp',
        ]);
        $team->setSetting('demo_company_name', self::TEAM_DISPLAY_NAME, [
            'type' => 'string',
            'group' => 'demo',
        ]);
        $team->setSetting('finance_reporting_currency', DemoTeam::DEFAULT_CURRENCY, [
            'type' => 'string',
            'group' => 'finance',
        ]);

        $this->command?->info('📈 Seeding '.self::HISTORY_YEARS.'-year financial history for Casa Litoral...');
        app(FinancialProjectionHistoryGenerator::class)->seedForTeam($team->fresh(), self::HISTORY_YEARS, true);

        $this->command?->info('✅ Casa Litoral demo is ready.');
    }

    private function ensureDemoTeam(): Team
    {
        Role::firstOrCreate(['name' => 'admin']);
        Role::firstOrCreate(['name' => 'employee']);

        $owner = User::query()->firstOrCreate(
            ['email' => 'admin@growhit.net'],
            [
                'name' => 'Valentina Ríos',
                'password' => bcrypt('Simplicity!'),
                'email_verified_at' => now(),
            ],
        );

        if (! $owner->hasRole('admin'))
        {
            $owner->assignRole('admin');
        }

        $team = Team::query()->where('name', 'Demo')->orderBy('id')->first();
        if (! $team)
        {
            $team = Team::query()->create([
                'name' => 'Demo',
                'user_id' => $owner->id,
                'personal_team' => false,
            ]);
        }

        $owner->forceFill(['current_team_id' => $team->id])->save();
        if (! $team->users()->where('users.id', $owner->id)->exists() && (int) $team->user_id !== (int) $owner->id)
        {
            $team->users()->attach($owner->id, ['role' => 'admin']);
        }

        return $team;
    }

    private function enableModules(Team $team): void
    {
        foreach (self::MODULES as $moduleKey)
        {
            if (Module::query()->where('key', $moduleKey)->exists())
            {
                $team->enableModule($moduleKey);
            }
        }
    }

    private function prepareOwner(Team $team): User
    {
        $owner = User::withoutGlobalScopes()->findOrFail($team->user_id);
        $owner->update([
            'name' => 'Valentina Ríos',
            'phone' => '5493415550101',
        ]);

        return $owner->fresh();
    }

    /**
     * @return array<string, User>
     */
    private function seedStaff(Team $team, User $owner): array
    {
        $staff = ['direction-lead' => $owner];

        foreach ($this->staffRoster() as $row)
        {
            if ($row['key'] === 'direction-lead')
            {
                continue;
            }

            $user = User::withTrashed()->updateOrCreate(
                ['email' => $row['email']],
                [
                    'name' => $row['name'],
                    'password' => bcrypt('Simplicity!'),
                    'email_verified_at' => now(),
                    'phone' => $row['phone'],
                    'current_team_id' => $team->id,
                ],
            );

            if ($user->trashed())
            {
                $user->restore();
            }

            if (! $user->hasRole('employee'))
            {
                $user->assignRole('employee');
            }

            if (! $team->users()->where('users.id', $user->id)->exists())
            {
                $team->users()->attach($user->id, ['role' => 'employee']);
            }

            $staff[$row['key']] = $user;
        }

        $statusId = (int) (ContactStatus::query()->where('name', 'Cliente')->value('id') ?? 1);
        $sourceId = Source::query()->value('id');
        $countryId = $this->argentinaCountryId();

        foreach ($this->staffRoster() as $row)
        {
            $user = $staff[$row['key']];
            Contact::withoutGlobalScopes()->updateOrCreate(
                ['team_id' => $team->id, 'email' => $row['email'] === 'admin@growhit.net' ? 'direccion@casalitoral.demo' : $row['email']],
                [
                    'user_id' => $user->id,
                    'name' => explode(' ', $row['name'], 2)[0],
                    'surname' => explode(' ', $row['name'], 2)[1] ?? '',
                    'phone' => $row['phone'],
                    'title' => $row['position'],
                    'status_id' => $statusId,
                    'source_id' => $sourceId,
                    'country' => $countryId,
                    'language' => 'es',
                    'responsible_id' => $owner->id,
                    'creator_id' => $owner->id,
                ],
            );
        }

        return $staff;
    }

    /**
     * @return array<string, EnterpriseDepartment>
     */
    private function seedDepartments(Team $team): array
    {
        $wanted = [
            'direction' => 'Dirección',
            'administration' => 'Administración',
            'commercial' => 'Comercial',
            'operations' => 'Producción',
            'marketing' => 'Marketing',
            'customer_service' => 'Atención al cliente',
            'human_resources' => 'Recursos Humanos',
            'technology' => 'Tecnología',
        ];

        $departments = [];
        foreach ($wanted as $key => $name)
        {
            $department = EnterpriseDepartment::withoutGlobalScopes()
                ->where('team_id', $team->id)
                ->where(function ($query) use ($key, $name): void
                {
                    $query->where('key', $key)->orWhere('name', $name);
                })
                ->first();

            if (! $department)
            {
                $standard = GrowhitDepartmentKey::tryFrom($key);
                $keyTaken = EnterpriseDepartment::withoutGlobalScopes()->where('key', $key)->exists();
                $department = EnterpriseDepartment::withoutGlobalScopes()->create([
                    'team_id' => $team->id,
                    'key' => $keyTaken ? null : $key,
                    'name' => $name,
                    'color' => $standard?->color() ?? '#66cdff',
                    'icon' => $standard?->icon() ?? 'briefcase',
                ]);
            }

            $departments[$key] = $department;
        }

        return $departments;
    }

    /**
     * @param  array<string, EnterpriseDepartment>  $departments
     * @param  array<string, User>  $staff
     */
    private function seedPositions(Team $team, array $departments, array $staff): void
    {
        $order = 1;
        foreach ($this->staffRoster() as $row)
        {
            EnterpriseOrganization::query()->create([
                'team_id' => $team->id,
                'department_id' => $departments[$row['department']]->id,
                'name' => $row['position'],
                'description' => $row['position'].' de Casa Litoral.',
                'responsible_id' => $staff[$row['key']]->id,
                'time_allocation' => $row['hours'].' h semanales',
                'availability' => 'Lunes a viernes 9 a 18',
                'order' => $order++,
            ]);
        }
    }

    /**
     * @param  array<string, User>  $staff
     */
    private function seedAvatars(Team $team, array $staff): void
    {
        $snapshots = app(TeamSnapshotService::class);
        $presets = [
            ['hair' => '#2b1b12', 'shirt' => '#1f4e79', 'style' => 'long', 'accessory' => 'none'],
            ['hair' => '#1a1a1a', 'shirt' => '#3d6b4f', 'style' => 'short', 'accessory' => 'glasses'],
            ['hair' => '#6b3a2a', 'shirt' => '#8a3d5b', 'style' => 'long', 'accessory' => 'none'],
            ['hair' => '#3b2a1a', 'shirt' => '#c47b2b', 'style' => 'short', 'accessory' => 'cap'],
        ];

        $index = 0;
        foreach ($staff as $user)
        {
            $snapshots->store(
                $team->id,
                TeamSnapshot::TYPE_GROWHIT_AVATAR,
                ['avatar' => $presets[$index % count($presets)]],
                'player:'.$user->id,
            );
            $index++;
        }
    }

    /**
     * @return list<Store>
     */
    private function seedStores(Team $team): array
    {
        return [
            Store::withoutGlobalScope('team')->create([
                'team_id' => $team->id,
                'name' => 'Casa Central Rosario',
                'code' => 'MAIN',
                'address' => 'Córdoba 1450, Rosario',
                'status' => true,
                'is_main' => true,
            ]),
            Store::withoutGlobalScope('team')->create([
                'team_id' => $team->id,
                'name' => 'Local Paseo del Siglo',
                'code' => 'SIGLO',
                'address' => 'Córdoba 1100, Rosario',
                'status' => true,
                'is_main' => false,
            ]),
            Store::withoutGlobalScope('team')->create([
                'team_id' => $team->id,
                'name' => 'Showroom Palermo',
                'code' => 'PALERMO',
                'address' => 'Honduras 4800, CABA',
                'status' => true,
                'is_main' => false,
            ]),
        ];
    }

    /**
     * @return array<string, Brand>
     */
    private function seedBrands(Team $team): array
    {
        $brands = [];
        foreach (['Litoral', 'Norte Work', 'Pampa Kids', 'Costa Calzado', 'Río Accesorios'] as $name)
        {
            $brands[$name] = Brand::withoutGlobalScope('team')->create([
                'team_id' => $team->id,
                'name' => $name,
                'slug' => Str::slug($name),
                'status' => true,
            ]);
        }

        return $brands;
    }

    /**
     * @param  list<Store>  $stores
     * @param  array<string, Brand>  $brands
     * @return list<Product>
     */
    private function seedCatalog(Team $team, array $stores, array $brands, int $currencyId): array
    {
        $moduleId = (int) Module::query()->where('key', 'products')->value('id');
        $categories = [];
        foreach (['Ropa' => 'Prendas de las marcas que atiende Casa Litoral', 'Calzado' => 'Calzado urbano y de trabajo', 'Accesorios' => 'Complementos'] as $name => $description)
        {
            $categories[$name] = Category::query()->create([
                'name' => $name,
                'description' => $description,
                'module_id' => $moduleId,
                'team_id' => $team->id,
                'status' => true,
            ]);
        }

        $image = 'https://images.unsplash.com/photo-1521572163474-6864f9cf17ab?auto=format&fit=crop&w=640&q=80';
        $rows = $this->catalogRows();

        $products = [];
        $variantSync = app(ProductVariantCatalogService::class);

        foreach ($rows as $index => $row)
        {
            $product = Product::withoutGlobalScope('team')->create([
                'team_id' => $team->id,
                'name' => $row['name'],
                'code' => $row['code'],
                'description' => '<p>'.$row['name'].' de '.$row['brand'].'. Talles, colores y stock por variante.</p>',
                'short_description' => '<p>'.$row['brand'].' · '.$row['cat'].'</p>',
                'price' => $row['price'],
                'sale_price' => $row['sale'],
                'currency_id' => $currencyId,
                'category_id' => $categories[$row['cat']]->id,
                'brand_id' => $brands[$row['brand']]->id,
                'store_id' => $stores[$index % count($stores)]->id,
                'available_in_all_stores' => true,
                'status' => true,
                'catalog_status' => ProductCatalogStatus::Publish,
                'stock_status' => ProductStockStatus::InStock,
                'manage_stock' => true,
                'stock_quantity' => 0,
                'whatsapp_enabled' => true,
                'is_featured' => $index < 4,
                'image' => $image,
                'barcode' => '779'.str_pad((string) ($index + 1), 10, '0', STR_PAD_LEFT),
                'oem' => 'CL-'.$row['code'],
            ]);

            $options = [];
            if ($row['sizes'] !== [])
            {
                $options[] = ['name' => 'Talle', 'values' => $row['sizes']];
            }
            if ($row['colors'] !== [])
            {
                $options[] = ['name' => 'Color', 'values' => $row['colors']];
            }

            $variants = [];
            $sizes = $row['sizes'] !== [] ? $row['sizes'] : [null];
            $colors = $row['colors'] !== [] ? $row['colors'] : [null];
            $stockTotal = 0;
            $comboIndex = 0;
            foreach ($sizes as $size)
            {
                foreach ($colors as $color)
                {
                    $qty = [12, 7, 3, 1, 0, 18][$comboIndex % 6];
                    $status = $qty === 0 ? ProductStockStatus::OutOfStock : ($qty === 1 ? ProductStockStatus::OnBackorder : ProductStockStatus::InStock);
                    $optionValues = [];
                    if ($size !== null)
                    {
                        $optionValues['Talle'] = $size;
                    }
                    if ($color !== null)
                    {
                        $optionValues['Color'] = $color;
                    }
                    $skuParts = array_filter([$row['code'], $size, $color ? Str::upper(Str::slug($color)) : null]);
                    $variants[] = [
                        'option_values' => $optionValues,
                        'sku' => implode('-', $skuParts),
                        'price' => $row['price'],
                        'sale_price' => $row['sale'],
                        'manage_stock' => 1,
                        'stock_quantity' => $qty,
                        'stock_status' => $status->value,
                    ];
                    $stockTotal += $qty;
                    $comboIndex++;
                }
            }

            $variantSync->sync($product, $options, $variants);
            $product->update(['stock_quantity' => $stockTotal]);
            $products[] = $product->fresh(['variants']);
        }

        return $products;
    }

    /**
     * @return list<array{brand: string, cat: string, name: string, code: string, sizes: list<string>, colors: list<string>, price: int, sale: int|null}>
     */
    private function catalogRows(): array
    {
        $rows = [
            ['brand' => 'Litoral', 'cat' => 'Ropa', 'name' => 'Remera básica Litoral', 'code' => 'LIT-REM-001', 'sizes' => ['S', 'M', 'L', 'XL'], 'colors' => ['Blanco', 'Negro', 'Azul'], 'price' => 24990, 'sale' => 19990],
            ['brand' => 'Litoral', 'cat' => 'Ropa', 'name' => 'Camisa Oxford Litoral', 'code' => 'LIT-CAM-001', 'sizes' => ['S', 'M', 'L'], 'colors' => ['Celeste', 'Blanco'], 'price' => 54900, 'sale' => null],
            ['brand' => 'Litoral', 'cat' => 'Ropa', 'name' => 'Jean slim Litoral', 'code' => 'LIT-JEA-001', 'sizes' => ['38', '40', '42', '44'], 'colors' => ['Denim claro', 'Denim oscuro'], 'price' => 86900, 'sale' => null],
            ['brand' => 'Norte Work', 'cat' => 'Ropa', 'name' => 'Chomba corporativa', 'code' => 'NW-CHO-001', 'sizes' => ['S', 'M', 'L', 'XL', 'XXL'], 'colors' => ['Azul', 'Gris', 'Negro'], 'price' => 38900, 'sale' => null],
            ['brand' => 'Norte Work', 'cat' => 'Ropa', 'name' => 'Pantalón de trabajo', 'code' => 'NW-PAN-001', 'sizes' => ['38', '40', '42', '44', '46'], 'colors' => ['Azul', 'Negro'], 'price' => 62900, 'sale' => 57900],
            ['brand' => 'Norte Work', 'cat' => 'Ropa', 'name' => 'Campera softshell', 'code' => 'NW-CAM-001', 'sizes' => ['M', 'L', 'XL'], 'colors' => ['Negro', 'Azul'], 'price' => 119900, 'sale' => null],
            ['brand' => 'Pampa Kids', 'cat' => 'Ropa', 'name' => 'Buzo escolar', 'code' => 'PK-BUZ-001', 'sizes' => ['6', '8', '10', '12', '14'], 'colors' => ['Azul', 'Gris'], 'price' => 32900, 'sale' => null],
            ['brand' => 'Pampa Kids', 'cat' => 'Ropa', 'name' => 'Pantalón kids', 'code' => 'PK-PAN-001', 'sizes' => ['6', '8', '10', '12'], 'colors' => ['Azul', 'Beige'], 'price' => 28900, 'sale' => 24900],
            ['brand' => 'Costa Calzado', 'cat' => 'Calzado', 'name' => 'Zapatilla urbana Costa', 'code' => 'CC-ZAP-001', 'sizes' => ['36', '37', '38', '39', '40', '41', '42'], 'colors' => ['Blanco', 'Negro'], 'price' => 92900, 'sale' => 79900],
            ['brand' => 'Costa Calzado', 'cat' => 'Calzado', 'name' => 'Bota de trabajo', 'code' => 'CC-BOT-001', 'sizes' => ['39', '40', '41', '42', '43'], 'colors' => ['Negro', 'Marrón'], 'price' => 149900, 'sale' => null],
            ['brand' => 'Río Accesorios', 'cat' => 'Accesorios', 'name' => 'Tote Río', 'code' => 'RA-TOT-001', 'sizes' => [], 'colors' => ['Negro', 'Suela'], 'price' => 69900, 'sale' => 59900],
            ['brand' => 'Río Accesorios', 'cat' => 'Accesorios', 'name' => 'Gorra bordada', 'code' => 'RA-GOR-001', 'sizes' => [], 'colors' => ['Negro', 'Azul'], 'price' => 27900, 'sale' => null],
        ];

        $existingNames = array_column($rows, 'name');
        $families = [
            [
                'brand' => 'Litoral',
                'cat' => 'Ropa',
                'prefix' => 'LIT',
                'sizes' => ['S', 'M', 'L', 'XL'],
                'colors' => ['Blanco', 'Negro', 'Azul', 'Verde', 'Beige'],
                'base' => 22900,
                'names' => [
                    'Remera pima Litoral', 'Remera oversize Litoral', 'Remera manga larga Litoral', 'Musculosa Litoral',
                    'Camisa de lino Litoral', 'Camisola Litoral', 'Chino Litoral', 'Jean wide Litoral',
                    'Jean mom Litoral', 'Bermuda Litoral', 'Short denim Litoral', 'Jogging Litoral',
                    'Sweater liviano Litoral', 'Cardigan Litoral', 'Buzo canguro Litoral', 'Buzo cuello redondo Litoral',
                    'Campera de jean Litoral', 'Parka Litoral', 'Chaleco Litoral', 'Blazer Litoral',
                    'Pantalón sastrero Litoral', 'Palazzo Litoral', 'Pollera midi Litoral', 'Vestido camisero Litoral',
                    'Top Litoral', 'Body Litoral',
                ],
            ],
            [
                'brand' => 'Norte Work',
                'cat' => 'Ropa',
                'prefix' => 'NW',
                'sizes' => ['S', 'M', 'L', 'XL', 'XXL'],
                'colors' => ['Azul', 'Gris', 'Negro', 'Verde'],
                'base' => 31900,
                'names' => [
                    'Chomba manga larga', 'Camisa Oxford corporativa', 'Camisa de jean trabajo', 'Remera de trabajo',
                    'Remera térmica', 'Pantalón cargo', 'Pantalón de gabardina', 'Pantalón stretch',
                    'Bermuda de trabajo', 'Overol', 'Buzo polar', 'Buzo corporativo',
                    'Campera polar', 'Parka de trabajo', 'Chaleco reflectivo', 'Chaleco de trabajo',
                    'Delantal industrial', 'Campera de lluvia', 'Pantalón de lluvia', 'Camisa de vestir corporativa',
                    'Chomba dama corporativa',
                ],
            ],
            [
                'brand' => 'Pampa Kids',
                'cat' => 'Ropa',
                'prefix' => 'PK',
                'sizes' => ['6', '8', '10', '12', '14'],
                'colors' => ['Azul', 'Gris', 'Rojo', 'Verde'],
                'base' => 18900,
                'names' => [
                    'Remera kids', 'Remera manga larga kids', 'Camisa escolar', 'Chomba escolar',
                    'Short kids', 'Bermuda kids', 'Jogging kids', 'Calza kids',
                    'Pollera escolar', 'Vestido escolar', 'Jardinero kids', 'Buzo canguro kids',
                    'Sweater escolar', 'Campera kids', 'Campera inflable kids', 'Campera polar kids',
                    'Chaleco escolar', 'Pijama kids',
                ],
            ],
            [
                'brand' => 'Costa Calzado',
                'cat' => 'Calzado',
                'prefix' => 'CC',
                'sizes' => ['36', '37', '38', '39', '40', '41', '42', '43'],
                'colors' => ['Blanco', 'Negro', 'Marrón', 'Azul'],
                'base' => 74900,
                'names' => [
                    'Zapatilla running Costa', 'Zapatilla training Costa', 'Zapatilla de lona Costa', 'Mocasín Costa',
                    'Náutico Costa', 'Sandalia Costa', 'Ojota Costa', 'Zueco Costa',
                    'Guillermina Costa', 'Borcego Costa', 'Bota corta Costa', 'Bota de lluvia Costa',
                    'Bota texana Costa', 'Zapatilla kids Costa',
                ],
            ],
            [
                'brand' => 'Río Accesorios',
                'cat' => 'Accesorios',
                'prefix' => 'RA',
                'sizes' => [],
                'colors' => ['Negro', 'Suela', 'Azul', 'Natural'],
                'base' => 15900,
                'names' => [
                    'Mochila Río', 'Riñonera Río', 'Cinturón de cuero Río', 'Billetera Río',
                    'Neceser Río', 'Bufanda Río', 'Pañuelo Río', 'Gorro de lana Río',
                    'Medias pack x3 Río',
                ],
            ],
        ];

        $sequence = 20;
        foreach ($families as $family)
        {
            foreach ($family['names'] as $offset => $name)
            {
                if (in_array($name, $existingNames, true))
                {
                    continue;
                }

                $price = $family['base'] + (($offset % 7) * 3500);
                $rows[] = [
                    'brand' => $family['brand'],
                    'cat' => $family['cat'],
                    'name' => $name,
                    'code' => $family['prefix'].'-'.str_pad((string) $sequence, 3, '0', STR_PAD_LEFT),
                    'sizes' => $family['sizes'],
                    'colors' => array_slice($family['colors'], 0, 2 + ($offset % 3)),
                    'price' => $price,
                    'sale' => $offset % 4 === 0 ? (int) round($price * 0.85) : null,
                ];
                $existingNames[] = $name;
                $sequence++;
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, User>  $staff
     * @return array{enterprises: list<Enterprise>, contacts: list<Contact>}
     */
    private function seedClients(Team $team, User $owner, array $staff, int $currencyId): array
    {
        $leadStatus = (int) ContactStatus::query()->where('name', 'Lead')->value('id');
        $followStatus = (int) ContactStatus::query()->where('name', 'En seguimiento')->value('id');
        $clientStatus = (int) ContactStatus::query()->where('name', 'Cliente')->value('id');
        $sourceWhatsApp = Source::query()->where('name', 'WhatsApp')->value('id') ?? Source::query()->value('id');
        $sourceEmail = Source::query()->where('name', 'Email')->value('id') ?? $sourceWhatsApp;
        $sales = $staff['commercial-lead'] ?? $owner;

        $companies = [
            ['name' => 'Hotel Río Paraná', 'code' => 'HRP', 'email' => 'compras@hotelrioparana.demo', 'phone' => '5493415551001'],
            ['name' => 'Clínica del Parque', 'code' => 'CDP', 'email' => 'admin@clinicadelparque.demo', 'phone' => '5493415551002'],
            ['name' => 'Colegio San Martín', 'code' => 'CSM', 'email' => 'secretaria@colegiosanmartin.demo', 'phone' => '5493415551003'],
            ['name' => 'Logística Andina', 'code' => 'LAN', 'email' => 'rrhh@logisticaandina.demo', 'phone' => '5493415551004'],
            ['name' => 'Café Puerto Norte', 'code' => 'CPN', 'email' => 'hola@cafepuertonorte.demo', 'phone' => '5493415551005'],
        ];

        $enterprises = [];
        foreach ($companies as $company)
        {
            $enterprise = Enterprise::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'name' => $company['name'],
                'code' => $company['code'],
                'type_id' => 1,
                'email' => $company['email'],
                'phone' => $company['phone'],
                'whatsapp' => $company['phone'],
                'address' => 'Rosario',
                'locality' => 'Rosario',
                'province' => 'Santa Fe',
                'country' => 'AR',
                'status_id' => 2,
                'creator_id' => $owner->id,
                'responsible_id' => $sales->id,
            ]);
            EnterpriseBillingAddress::query()->create([
                'enterprise_id' => $enterprise->id,
                'name' => $company['name'],
                'identification_number' => '30-7'.$enterprise->id.'1234-5',
                'tax_status_type_id' => 1,
                'address' => 'Rosario',
                'postal_code' => '2000',
                'locality' => 'Rosario',
                'province' => 'Santa Fe',
                'country' => 'AR',
                'status' => 1,
            ]);
            $enterprises[] = $enterprise;
        }

        $people = [
            ['name' => 'Marina', 'surname' => 'Gómez', 'email' => 'marina.gomez@lead.demo', 'phone' => '5493415552001', 'status' => $leadStatus, 'source' => $sourceWhatsApp, 'enterprise' => null, 'title' => 'Particular'],
            ['name' => 'Julián', 'surname' => 'Paz', 'email' => 'julian.paz@lead.demo', 'phone' => '5493415552002', 'status' => $leadStatus, 'source' => $sourceEmail, 'enterprise' => null, 'title' => 'Particular'],
            ['name' => 'Rocío', 'surname' => 'Molina', 'email' => 'rocio.molina@lead.demo', 'phone' => '5493415552003', 'status' => $leadStatus, 'source' => $sourceWhatsApp, 'enterprise' => null, 'title' => 'Particular'],
            ['name' => 'Hernán', 'surname' => 'Suárez', 'email' => 'compras@hotelrioparana.demo', 'phone' => '5493415551001', 'status' => $followStatus, 'source' => $sourceEmail, 'enterprise' => 0, 'title' => 'Compras'],
            ['name' => 'Paula', 'surname' => 'Rivas', 'email' => 'admin@clinicadelparque.demo', 'phone' => '5493415551002', 'status' => $followStatus, 'source' => $sourceWhatsApp, 'enterprise' => 1, 'title' => 'Administración'],
            ['name' => 'Esteban', 'surname' => 'Luna', 'email' => 'secretaria@colegiosanmartin.demo', 'phone' => '5493415551003', 'status' => $clientStatus, 'source' => $sourceEmail, 'enterprise' => 2, 'title' => 'Secretaría'],
            ['name' => 'Natalia', 'surname' => 'Ferreyra', 'email' => 'rrhh@logisticaandina.demo', 'phone' => '5493415551004', 'status' => $clientStatus, 'source' => $sourceWhatsApp, 'enterprise' => 3, 'title' => 'RR.HH.'],
            ['name' => 'Iván', 'surname' => 'Cáceres', 'email' => 'hola@cafepuertonorte.demo', 'phone' => '5493415551005', 'status' => $clientStatus, 'source' => $sourceEmail, 'enterprise' => 4, 'title' => 'Dueño'],
            ['name' => 'Agustina', 'surname' => 'Benítez', 'email' => 'agus.benitez@cliente.demo', 'phone' => '5493415552004', 'status' => $clientStatus, 'source' => $sourceWhatsApp, 'enterprise' => null, 'title' => 'Particular'],
            ['name' => 'Franco', 'surname' => 'Arias', 'email' => 'franco.arias@cliente.demo', 'phone' => '5493415552005', 'status' => $followStatus, 'source' => $sourceEmail, 'enterprise' => null, 'title' => 'Particular'],
        ];

        $contacts = [];
        $countryId = $this->argentinaCountryId();
        foreach ($people as $person)
        {
            $enterpriseId = $person['enterprise'] !== null ? $enterprises[$person['enterprise']]->id : null;
            $contact = Contact::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'name' => $person['name'],
                'surname' => $person['surname'],
                'email' => $person['email'],
                'phone' => $person['phone'],
                'title' => $person['title'],
                'status_id' => $person['status'],
                'source_id' => $person['source'],
                'country' => $countryId,
                'language' => 'es',
                'current_enterprise_id' => $enterpriseId,
                'responsible_id' => $sales->id,
                'creator_id' => $owner->id,
            ]);
            $contacts[] = $contact;

            if (in_array($person['status'], [$followStatus, $clientStatus], true))
            {
                List60::query()->create([
                    'contact_id' => $contact->id,
                    'type_id' => 1,
                    'date_next' => now()->addDays(3),
                    'notes' => 'Seguimiento comercial Casa Litoral',
                    'status_id' => 1,
                    'responsible_id' => $sales->id,
                ]);
            }
        }

        Opportunity::query()->create([
            'team_id' => $team->id,
            'contact_id' => $contacts[3]->id,
            'responsible_id' => $sales->id,
            'opportunity_stage_id' => $this->opportunityStageId('proposal'),
            'name' => 'Uniformes Hotel Río Paraná',
            'opened_at' => now()->subDays(12),
            'estimated_amount' => 1850000,
            'currency_id' => $currencyId,
            'description' => 'Chombas, pantalones y camperas para recepción y housekeeping.',
            'expected_close_at' => now()->addDays(18),
            'probability' => 60,
        ]);
        Opportunity::query()->create([
            'team_id' => $team->id,
            'contact_id' => $contacts[4]->id,
            'responsible_id' => ($staff['commercial-b2b-1'] ?? $sales)->id,
            'opportunity_stage_id' => $this->opportunityStageId('negotiation'),
            'name' => 'Ambo Clínica del Parque',
            'opened_at' => now()->subDays(20),
            'estimated_amount' => 960000,
            'currency_id' => $currencyId,
            'description' => 'Reposición de ambos y calzado para enfermería.',
            'expected_close_at' => now()->addDays(9),
            'probability' => 75,
        ]);

        return ['enterprises' => $enterprises, 'contacts' => $contacts];
    }

    /**
     * @param  list<Store>  $stores
     * @param  list<Product>  $products
     * @param  array{enterprises: list<Enterprise>, contacts: list<Contact>}  $clients
     */
    private function seedOrders(Team $team, array $stores, array $products, array $clients, int $currencyId): void
    {
        $samples = [
            ['contact' => 8, 'product' => 0, 'qty' => 2, 'pay' => 'paid', 'delivery' => 'delivered', 'quote' => false],
            ['contact' => 0, 'product' => 8, 'qty' => 1, 'pay' => 'pending', 'delivery' => 'processing', 'quote' => false],
            ['contact' => 3, 'product' => 3, 'qty' => 40, 'pay' => 'pending', 'delivery' => 'processing', 'quote' => true],
            ['contact' => 5, 'product' => 6, 'qty' => 25, 'pay' => 'paid', 'delivery' => 'dispatched', 'quote' => false],
            ['contact' => 9, 'product' => 2, 'qty' => 1, 'pay' => 'paid', 'delivery' => 'out_for_delivery', 'quote' => false],
            ['contact' => 4, 'product' => 4, 'qty' => 18, 'pay' => 'pending', 'delivery' => 'processing', 'quote' => true],
        ];

        $payCycle = ['paid', 'paid', 'pending', 'paid', 'pending'];
        $deliveryCycle = ['delivered', 'dispatched', 'processing', 'out_for_delivery', 'delivered'];
        for ($extra = 0; $extra < 36; $extra++)
        {
            $samples[] = [
                'contact' => $extra % 10,
                'product' => ($extra * 3) % max(count($products), 1),
                'qty' => 1 + ($extra % 8),
                'pay' => $payCycle[$extra % count($payCycle)],
                'delivery' => $deliveryCycle[$extra % count($deliveryCycle)],
                'quote' => $extra % 9 === 0,
            ];
        }

        foreach ($samples as $index => $sample)
        {
            $product = $products[$sample['product']];
            $variant = $product->variants->first();
            $unit = (float) ($product->sale_price ?: $product->price);
            $total = $unit * $sample['qty'];
            Order::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'store_id' => $stores[$index % count($stores)]->id,
                'order_number' => 'CL-'.now()->format('ymd').'-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'contact_id' => $clients['contacts'][$sample['contact']]->id,
                'total_amount' => $total,
                'currency_id' => $currencyId,
                'payment_status' => $sample['pay'],
                'delivery_status' => $sample['delivery'],
                'notes' => $sample['quote'] ? 'Presupuesto corporativo' : 'Pedido Casa Litoral',
                'metadata' => [
                    'source' => $sample['quote'] ? 'quote' : 'whatsapp',
                    'quote' => $sample['quote'],
                    'items' => [[
                        'product_id' => $product->id,
                        'variant_id' => $variant?->id,
                        'name' => $product->name.($variant?->optionLabel() ? ' / '.$variant->optionLabel() : ''),
                        'quantity' => $sample['qty'],
                        'unit_price' => $unit,
                    ]],
                ],
            ]);
        }
    }

    /**
     * @param  array<string, User>  $staff
     * @param  array{enterprises: list<Enterprise>, contacts: list<Contact>}  $clients
     */
    private function seedTickets(Team $team, User $owner, array $staff, array $clients): void
    {
        $support = $staff['support-lead'] ?? $owner;
        $agent = $staff['support-agent'] ?? $support;
        $rows = [
            ['user' => $clients['contacts'][8], 'subject' => 'Cambio de talle zapatilla 40 a 41', 'status' => 'open', 'priority' => 'medium', 'assignee' => $agent],
            ['user' => $clients['contacts'][0], 'subject' => 'Consulta stock chomba azul talle M', 'status' => 'in_progress', 'priority' => 'high', 'assignee' => $support],
            ['user' => $clients['contacts'][5], 'subject' => 'Bordado de escudo en buzos escolares', 'status' => 'waiting_client', 'priority' => 'medium', 'assignee' => $support],
            ['user' => $clients['contacts'][3], 'subject' => 'Demora en entrega de uniformes', 'status' => 'open', 'priority' => 'urgent', 'assignee' => $agent],
            ['user' => $clients['contacts'][9], 'subject' => 'Jean con falla en cierre', 'status' => 'closed', 'priority' => 'low', 'assignee' => $agent],
        ];

        foreach ($rows as $row)
        {
            $ticket = Ticket::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'user_id' => $owner->id,
                'subject' => $row['subject'],
                'description' => $row['subject'].'. Contacto: '.$row['user']->name.' '.$row['user']->surname.'.',
                'status' => $row['status'],
                'priority' => $row['priority'],
                'assigned_to' => $row['assignee']->id,
                'closed_at' => $row['status'] === 'closed' ? now()->subDay() : null,
                'last_response_at' => now()->subHours(3),
            ]);
            TicketResponse::query()->create([
                'ticket_id' => $ticket->id,
                'user_id' => $row['assignee']->id,
                'message' => 'Estamos revisando stock y talle. Te confirmamos hoy.',
                'is_internal_note' => false,
            ]);
        }
    }

    /**
     * @param  array{enterprises: list<Enterprise>, contacts: list<Contact>}  $clients
     */
    private function seedCommunications(Team $team, User $owner, array $clients): void
    {
        $mailbox = Mailbox::query()->create([
            'team_id' => $team->id,
            'user_id' => $owner->id,
            'name' => 'Casa Litoral',
            'host' => 'imap.casalitoral.demo',
            'port' => 993,
            'encryption' => 'ssl',
            'username' => 'hola@casalitoral.demo',
            'password' => 'demo-mailbox-seed',
            'protocol' => 'imap',
            'folder' => 'INBOX',
        ]);

        $emails = [
            ['from' => 'marina.gomez@lead.demo', 'subject' => 'Consulta talle jean slim', 'body' => 'Hola, ¿tienen jean slim en 40 denim oscuro?'],
            ['from' => 'compras@hotelrioparana.demo', 'subject' => 'Presupuesto uniformes 2027', 'body' => 'Necesitamos renovar uniformes de recepción y pisos.'],
            ['from' => 'admin@clinicadelparque.demo', 'subject' => 'Reposición ambos', 'body' => 'Quedaron 6 ambos fuera de talle. ¿Pueden cotizar?'],
            ['from' => 'franco.arias@cliente.demo', 'subject' => 'Seguimiento pedido CL', 'body' => '¿Sale hoy el jean que compré por WhatsApp?'],
        ];

        foreach ($emails as $index => $email)
        {
            Email::query()->create([
                'mailbox_id' => $mailbox->id,
                'team_id' => $team->id,
                'message_id' => '<litoral-'.$index.'@casalitoral.demo>',
                'subject' => $email['subject'],
                'body_text' => $email['body'],
                'body_html' => '<p>'.$email['body'].'</p>',
                'from_address' => $email['from'],
                'to_address' => 'hola@casalitoral.demo',
                'message_date' => now()->subHours($index + 1),
                'seen' => $index > 1,
                'flagged' => $index === 1,
                'folder' => EmailFolder::Inbox,
            ]);
        }

        $threads = [
            ['peer' => '5493415552001', 'body' => 'Hola, ¿tienen la remera Litoral en talle M negra?'],
            ['peer' => '5493415551001', 'body' => 'Les mando el listado de talles del hotel.'],
            ['peer' => '5493415552004', 'body' => '¿Me confirman si el pedido ya salió?'],
            ['peer' => '5493415551002', 'body' => 'Necesito cotización de ambos talle S y M.'],
            ['peer' => '5493415552002', 'body' => 'Vi la pauta de Norte Work, ¿hacen envíos a Córdoba?'],
        ];

        foreach ($threads as $index => $thread)
        {
            Conversation::query()->create([
                'message_sid' => 'SM_LITORAL_'.$index.'_IN',
                'channel' => 'whatsapp',
                'from' => $thread['peer'],
                'to' => self::WHATSAPP_LINE,
                'body' => $thread['body'],
                'status' => 'received',
                'direction' => 'inbound',
            ]);
            Conversation::query()->create([
                'message_sid' => 'SM_LITORAL_'.$index.'_OUT',
                'channel' => 'whatsapp',
                'from' => self::WHATSAPP_LINE,
                'to' => $thread['peer'],
                'body' => 'Gracias por escribir a Casa Litoral. Te confirmo stock y talle.',
                'status' => 'delivered',
                'direction' => 'outbound',
            ]);
        }
    }

    private function seedMarketing(Team $team, User $owner): void
    {
        Campaign::query()->create([
            'team_id' => $team->id,
            'name' => 'Vuelta al cole Pampa Kids',
            'type' => CampaignType::Broadcasts->value,
            'status' => CampaignStatus::Sent->value,
            'summary' => 'Difusión a familias y colegios con buzos y pantalones.',
            'sends_count' => 840,
            'opened_rate' => 42.5,
            'clicked_rate' => 11.2,
            'unsubscribed_rate' => 0.4,
        ]);
        Campaign::query()->create([
            'team_id' => $team->id,
            'name' => 'Uniformes corporativos Norte Work',
            'type' => CampaignType::Sequences->value,
            'status' => CampaignStatus::Active->value,
            'summary' => 'Secuencia B2B para hoteles, clínicas y logística.',
            'sends_count' => 126,
            'opened_rate' => 51.0,
            'clicked_rate' => 18.4,
            'unsubscribed_rate' => 0.2,
        ]);

        $campaigns = [
            ['name' => 'Meta · Remeras Litoral verano', 'objective' => PaidAdObjective::Sales, 'platform' => AdPlatform::Meta, 'budget' => 18000],
            ['name' => 'Google · Uniformes empresas', 'objective' => PaidAdObjective::Leads, 'platform' => AdPlatform::GoogleAds, 'budget' => 22000],
            ['name' => 'Meta · Vuelta al cole', 'objective' => PaidAdObjective::Traffic, 'platform' => AdPlatform::Meta, 'budget' => 12000],
        ];

        foreach ($campaigns as $row)
        {
            $campaign = PaidAdCampaign::query()->create([
                'team_id' => $team->id,
                'created_by' => $owner->id,
                'name' => $row['name'],
                'objective' => $row['objective'],
                'status' => PaidAdCampaignStatus::Active,
                'budget_type' => 'daily',
                'budget_amount' => $row['budget'],
                'currency' => 'ARS',
                'start_at' => now()->subDays(10),
                'end_at' => now()->addDays(20),
                'targeting' => ['locations' => 'Rosario, CABA, Córdoba'],
                'creative' => ['headline' => $row['name']],
                'settings' => [],
            ]);
            PaidAdCampaignPlatform::query()->create([
                'paid_ad_campaign_id' => $campaign->id,
                'platform' => $row['platform'],
                'publish_status' => AdPublishStatus::Published,
                'external_campaign_id' => 'demo-'.$campaign->id,
                'last_synced_at' => now()->subHour(),
            ]);
        }
    }

    /**
     * @param  array<string, User>  $staff
     * @param  array{enterprises: list<Enterprise>, contacts: list<Contact>}  $clients
     */
    private function seedProjectsAndTasks(Team $team, array $staff, array $clients): void
    {
        $moduleId = Module::query()->where('key', 'projects')->value('id');
        $category = Category::query()->create([
            'name' => 'Cuentas corporativas',
            'description' => 'Proyectos de uniformes y aperturas',
            'module_id' => $moduleId,
            'team_id' => $team->id,
            'status' => true,
        ]);

        $projects = [
            ['name' => 'Uniformes Hotel Río Paraná', 'enterprise' => 0, 'owner' => 'commercial-lead', 'status' => 1, 'price' => 1850000],
            ['name' => 'Apertura showroom Palermo', 'enterprise' => 4, 'owner' => 'operations-lead', 'status' => 3, 'price' => 4200000],
            ['name' => 'Línea Pampa Kids 2027', 'enterprise' => 2, 'owner' => 'marketing-lead', 'status' => 3, 'price' => 2100000],
        ];

        foreach ($projects as $row)
        {
            $board = TaskBoard::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'name' => 'Board: '.$row['name'],
                'description' => $row['name'],
                'is_default' => false,
                'order' => 10,
            ]);
            $project = Project::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'enterprise_id' => $clients['enterprises'][$row['enterprise']]->id,
                'category_id' => $category->id,
                'board_id' => $board->id,
                'name' => $row['name'],
                'real_name' => $row['name'],
                'description' => 'Proyecto Casa Litoral: '.$row['name'],
                'price' => $row['price'],
                'responsible_id' => ($staff[$row['owner']] ?? $staff['direction-lead'])->id,
                'status_id' => $row['status'],
                'date_start' => now()->subDays(20),
                'date_end' => now()->addDays(40),
            ]);

            foreach (['Relevar talles', 'Armar presupuesto', 'Confirmar stock por color'] as $taskIndex => $title)
            {
                Task::withoutGlobalScopes()->create([
                    'team_id' => $team->id,
                    'board_id' => $board->id,
                    'title' => $title.' · '.$project->name,
                    'description' => $title,
                    'estimated_hours' => 4 + $taskIndex,
                    'status_id' => $taskIndex + 1,
                    'responsible_id' => ($staff[$row['owner']] ?? $staff['direction-lead'])->id,
                    'start_date' => now()->subDays(2)->toDateString(),
                    'due_date' => now()->addDays(5 + $taskIndex),
                    'order' => $taskIndex + 1,
                ]);
            }
        }
    }

    /**
     * @param  array<string, User>  $staff
     */
    private function seedMeetings(Team $team, array $staff): void
    {
        $zone = CalendarEventDateTimeParser::wallClockTimezone();
        $now = now($zone);
        $today = $now->copy()->startOfDay();
        $events = [
            ['title' => 'Comité comercial semanal', 'start' => $today->copy()->setTime(9, 30), 'end' => $today->copy()->setTime(10, 30), 'keys' => ['direction-lead', 'commercial-lead', 'commercial-b2b-1', 'marketing-lead']],
            ['title' => 'Revisión de stock y talles', 'start' => $today->copy()->setTime(11, 0), 'end' => $today->copy()->setTime(12, 0), 'keys' => ['operations-lead', 'warehouse', 'quality']],
            ['title' => 'Recorrido de áreas en vivo', 'start' => $now->copy()->subMinutes(12), 'end' => $now->copy()->addMinutes(48), 'keys' => ['direction-lead', 'commercial-lead', 'operations-lead', 'marketing-lead', 'support-lead', 'admin-lead']],
            ['title' => 'Seguimiento Hotel Río Paraná', 'start' => $today->copy()->setTime(15, 0), 'end' => $today->copy()->setTime(16, 0), 'keys' => ['commercial-lead', 'commercial-b2b-1', 'support-lead']],
            ['title' => 'Cierre de caja y cobranzas', 'start' => $today->copy()->setTime(17, 0), 'end' => $today->copy()->setTime(18, 0), 'keys' => ['admin-lead', 'collections', 'direction-lead']],
        ];

        foreach ($events as $event)
        {
            $calendar = CalendarEvent::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'title' => $event['title'],
                'start' => CalendarEventDateTimeParser::parseForStorage($event['start']->format('Y-m-d H:i:s')),
                'end' => CalendarEventDateTimeParser::parseForStorage($event['end']->format('Y-m-d H:i:s')),
                'all_day' => false,
                'label' => 'Business',
                'notes' => 'Reunión interna Casa Litoral',
            ]);

            $contactIds = [];
            foreach ($event['keys'] as $key)
            {
                $user = $staff[$key] ?? null;
                if (! $user)
                {
                    continue;
                }
                $contactId = Contact::withoutGlobalScopes()
                    ->where('team_id', $team->id)
                    ->where('user_id', $user->id)
                    ->value('id');
                if ($contactId)
                {
                    $contactIds[] = $contactId;
                }
            }
            $calendar->guests()->sync($contactIds);
        }
    }

    /**
     * @param  array{enterprises: list<Enterprise>, contacts: list<Contact>}  $clients
     */
    private function seedFinance(Team $team, array $clients, int $currencyId): void
    {
        foreach ($clients['enterprises'] as $index => $enterprise)
        {
            $billingId = EnterpriseBillingAddress::query()->where('enterprise_id', $enterprise->id)->value('id');
            $amount = 180000 + ($index * 45000);
            $invoice = Invoice::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'enterprise_id' => $enterprise->id,
                'billing_id' => $billingId,
                'type_id' => 1,
                'operation' => 'sell',
                'number' => 'CL-'.now()->format('Y').'-'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT),
                'date' => now()->subDays(8 + $index)->toDateString(),
                'due_date' => now()->addDays(20 - $index)->toDateString(),
                'gross_amount' => $amount,
                'discount' => 0,
                'total_amount' => round($amount * 1.21, 2),
                'balance' => $index % 2 === 0 ? 0 : round($amount * 1.21, 2),
                'status' => $index % 2 === 0 ? 2 : 1,
                'currency_id' => $currencyId,
            ]);
            InvoiceItem::query()->create([
                'invoice_id' => $invoice->id,
                'description' => 'Uniformes y reposición '.$enterprise->name,
                'quantity' => 1,
                'unit_price' => $amount,
                'discount' => 0,
                'tax_percentage' => 21,
            ]);
        }
    }

    /**
     * @param  array<string, User>  $staff
     */
    private function seedBoardTasks(Team $team, array $staff): void
    {
        $projectBoardIds = Project::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereNotNull('board_id')
            ->pluck('board_id');

        $board = TaskBoard::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('is_default', true)
            ->when($projectBoardIds->isNotEmpty(), fn ($query) => $query->whereNotIn('id', $projectBoardIds))
            ->first();

        if (! $board)
        {
            $board = TaskBoard::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'name' => 'Tablero Casa Litoral',
                'description' => 'Tareas internas de la operación diaria',
                'is_default' => true,
                'order' => 0,
            ]);
        }

        $moduleId = Module::query()->where('key', 'tasks')->value('id');
        $category = Category::query()->create([
            'name' => 'Operación diaria',
            'description' => 'Tareas del tablero general',
            'module_id' => $moduleId,
            'team_id' => $team->id,
            'status' => true,
        ]);

        $rows = [
            ['title' => 'Revisar stock de remeras Litoral', 'owner' => 'direction-lead', 'status' => 1],
            ['title' => 'Confirmar talles del Hotel Río Paraná', 'owner' => 'direction-lead', 'status' => 2],
            ['title' => 'Cerrar caja de locales', 'owner' => 'admin-lead', 'status' => 2],
            ['title' => 'Enviar factura a Clínica del Parque', 'owner' => 'collections', 'status' => 1],
            ['title' => 'Armar propuesta Colegio San Martín', 'owner' => 'commercial-lead', 'status' => 2],
            ['title' => 'Llamar a Logística Andina', 'owner' => 'commercial-b2b-1', 'status' => 3],
            ['title' => 'Reponer jean slim en Palermo', 'owner' => 'store-seller', 'status' => 1],
            ['title' => 'Controlar calidad de chombas', 'owner' => 'quality', 'status' => 2],
            ['title' => 'Ordenar depósito por marca', 'owner' => 'warehouse', 'status' => 1],
            ['title' => 'Publicar pauta de vuelta al cole', 'owner' => 'marketing-lead', 'status' => 3],
            ['title' => 'Responder tickets de talle', 'owner' => 'support-lead', 'status' => 2],
            ['title' => 'Actualizar fichas de producto', 'owner' => 'tech-lead', 'status' => 1],
        ];

        foreach ($rows as $index => $row)
        {
            Task::withoutGlobalScopes()->create([
                'team_id' => $team->id,
                'board_id' => $board->id,
                'category_id' => $category->id,
                'title' => $row['title'],
                'description' => $row['title'].' · Casa Litoral',
                'estimated_hours' => 2 + ($index % 4),
                'status_id' => $row['status'],
                'responsible_id' => ($staff[$row['owner']] ?? $staff['direction-lead'])->id,
                'start_date' => now()->subDays(1)->toDateString(),
                'due_date' => now()->addDays(3 + ($index % 5))->toDateString(),
                'order' => $index + 1,
            ]);
        }
    }

    /**
     * @param  array<string, User>  $staff
     */
    private function seedClientInsights(Team $team, User $owner, array $staff): void
    {
        foreach ([
            1 => 'Muy Negativo',
            2 => 'Negativo',
            3 => 'Neutral',
            4 => 'Positivo',
            5 => 'Muy Positivo',
        ] as $id => $name)
        {
            ContactSentiment::query()->updateOrCreate(['id' => $id], ['name' => $name]);
        }

        $moduleId = (int) Module::query()->where('key', 'contacts')->value('id');
        $categories = [];
        foreach (['Mayorista', 'Local', 'Uniformes', 'Particular', 'Colegio'] as $name)
        {
            $categories[$name] = Category::query()->create([
                'name' => $name,
                'description' => 'Contactos '.$name.' de Casa Litoral',
                'module_id' => $moduleId,
                'team_id' => $team->id,
                'status' => true,
            ]);
        }

        $intentIds = ContactIntent::query()->pluck('id', 'key');
        $sales = $staff['commercial-lead'] ?? $owner;
        $types = [
            ContactInteractionType::WhatsApp,
            ContactInteractionType::Email,
            ContactInteractionType::Call,
            ContactInteractionType::Meeting,
            ContactInteractionType::Note,
            ContactInteractionType::OrderPaid,
        ];
        $categoryCycle = ['Mayorista', 'Uniformes', 'Colegio', 'Local', 'Particular'];
        $intentCycle = ['buy', 'update', 'work', 'other', 'buy', 'unclear'];
        $sentimentCycle = [4, 5, 3, 4, 2, 5, 3, 4, 1, 4];

        $insightContacts = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->orderBy('id')
            ->get();

        foreach ($insightContacts as $index => $contact)
        {
            $contact->categories()->sync([$categories[$categoryCycle[$index % count($categoryCycle)]]->id]);

            ContactSentimentHistory::query()->create([
                'contact_id' => $contact->id,
                'sentiment_id' => $sentimentCycle[$index % count($sentimentCycle)],
                'intent_id' => $intentIds[$intentCycle[$index % count($intentCycle)]] ?? $intentIds->first(),
                'notes' => 'Seguimiento comercial Casa Litoral',
            ]);

            for ($day = 0; $day < 6; $day++)
            {
                $type = $types[($index + $day) % count($types)];
                ContactInteraction::query()->create([
                    'contact_id' => $contact->id,
                    'user_id' => $sales->id,
                    'type' => $type,
                    'subject' => $type->label().' · '.$contact->name,
                    'body' => 'Conversación de Casa Litoral sobre talles, stock y pedido.',
                    'occurred_at' => now()->subDays(($index + $day) % 28)->subHours($day + 1),
                ]);
            }
        }
    }

    private function seedCollaboratorProfiles(Team $team): void
    {
        $valorations = [
            ['id' => 1, 'name' => 'Top', 'icon' => '⭐'],
            ['id' => 2, 'name' => 'Validada', 'icon' => '✅'],
            ['id' => 3, 'name' => 'Interesante', 'icon' => '🕐'],
            ['id' => 4, 'name' => 'Ojo', 'icon' => '👁️'],
            ['id' => 5, 'name' => 'Lista negra', 'icon' => '❌'],
        ];

        foreach ($valorations as $valoration)
        {
            ContactValoration::query()->updateOrCreate(
                ['id' => ((int) $team->id * 10) + $valoration['id']],
                [
                    'team_id' => $team->id,
                    'name' => $valoration['name'],
                    'icon' => $valoration['icon'],
                ],
            );
        }

        $fareType = FareType::query()->firstOrCreate(['name' => 'Servicios Casa Litoral']);
        $fares = [];
        foreach (['Atención en local', 'Armado de uniformes', 'Control de calidad', 'Asesoría de imagen'] as $name)
        {
            $fares[] = Fare::withoutGlobalScope('team')->create([
                'team_id' => $team->id,
                'name' => $name,
                'type_id' => $fareType->id,
            ]);
        }

        $staffContacts = Contact::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->get();

        foreach ($staffContacts as $index => $contact)
        {
            $contact->update([
                'valoration_id' => ((int) $team->id * 10) + (($index % 4) + 1),
            ]);

            $fare = $fares[$index % count($fares)];
            $contact->fares()->syncWithoutDetaching([
                $fare->id => [
                    'price' => 15000 + ($index * 500),
                    'currency_code' => 'ARS',
                ],
            ]);

            ContactWeeklyAvailability::withoutGlobalScopes()->updateOrCreate(
                ['contact_id' => $contact->id],
                [
                    'team_id' => $team->id,
                    'monday' => true,
                    'tuesday' => true,
                    'wednesday' => true,
                    'thursday' => true,
                    'friday' => true,
                    'saturday' => $index % 3 === 0,
                    'sunday' => false,
                ],
            );

            ContactAbsence::withoutGlobalScopes()->create([
                'contact_id' => $contact->id,
                'team_id' => $team->id,
                'absence_date' => now()->addDays(4 + ($index % 10))->toDateString(),
                'reason' => 'Franco / capacitación Casa Litoral',
            ]);
        }
    }

    private function seedAutomations(Team $team): void
    {
        $definitions = [
            [
                'name' => 'Recepción WhatsApp Casa Litoral',
                'slug' => 'recepcion-whatsapp-litoral',
                'kind' => 'funnel',
                'entry_prompt_key' => null,
                'channels' => ['whatsapp' => true],
                'settings' => [
                    'welcome_message' => 'Hola, soy Casa Litoral. ¿Buscás talle, uniforme o un pedido?',
                    'description' => 'Entrada por WhatsApp: talle, uniforme o seguimiento de pedido.',
                ],
            ],
            [
                'name' => 'Consulta de talles y stock',
                'slug' => 'consulta-talles-stock',
                'kind' => 'funnel',
                'entry_prompt_key' => null,
                'channels' => ['whatsapp' => true, 'chat' => true, 'humano' => true],
                'settings' => [
                    'welcome_message' => 'Decime prenda, talle y color y te confirmo stock.',
                    'description' => 'Embudo de locales y e-commerce para disponibilidad.',
                ],
            ],
            [
                'name' => 'Uniformes corporativos',
                'slug' => 'uniformes-corporativos',
                'kind' => 'funnel',
                'entry_prompt_key' => null,
                'channels' => ['email' => true, 'whatsapp' => true, 'api' => true],
                'settings' => [
                    'welcome_message' => 'Armamos uniformes para empresas, hoteles y colegios.',
                    'description' => 'Califica pedidos B2B y deriva a presupuesto o cita.',
                ],
            ],
            [
                'name' => 'Registrar lead mayorista',
                'slug' => 'registrar-lead-mayorista',
                'kind' => 'action',
                'entry_prompt_key' => 'contacts:assistant_contactos',
                'channels' => ['whatsapp' => true, 'chat' => true, 'humano' => true],
                'settings' => [
                    'welcome_message' => 'Voy a registrar tus datos como cliente mayorista.',
                    'description' => 'Alta de lead comercial de Casa Litoral.',
                ],
            ],
            [
                'name' => 'Ticket de talle o cambio',
                'slug' => 'ticket-talle-cambio',
                'kind' => 'action',
                'entry_prompt_key' => 'tasks:assistant_tareas',
                'channels' => ['whatsapp' => true, 'email' => true, 'chat' => true],
                'settings' => [
                    'welcome_message' => 'Abro un ticket con tu consulta de talle o cambio.',
                    'description' => 'Crea una tarea de atención al cliente.',
                ],
            ],
            [
                'name' => 'Agendar cita en showroom',
                'slug' => 'agendar-cita-showroom',
                'kind' => 'action',
                'entry_prompt_key' => 'meetings:assistant_citas',
                'channels' => ['whatsapp' => true, 'humano' => true],
                'settings' => [
                    'welcome_message' => 'Coordinamos una visita al showroom.',
                    'description' => 'Agenda una cita comercial.',
                ],
            ],
        ];

        foreach ($definitions as $definition)
        {
            Automation::withoutGlobalScope('team')->updateOrCreate(
                [
                    'team_id' => $team->id,
                    'slug' => $definition['slug'],
                ],
                [
                    'name' => $definition['name'],
                    'kind' => $definition['kind'],
                    'entry_prompt_key' => $definition['entry_prompt_key'],
                    'is_active' => true,
                    'channels' => Automation::normalizeChannels($definition['channels']),
                    'settings' => $definition['settings'],
                    'public_token' => bin2hex(random_bytes(32)),
                ],
            );
        }

        $bySlug = fn (string $slug) => Automation::withoutGlobalScope('team')
            ->where('team_id', $team->id)
            ->where('slug', $slug)
            ->first();

        $this->seedFunnelGraph(
            $bySlug('recepcion-whatsapp-litoral'),
            'Saludá y preguntá si necesita talle, uniforme corporativo o seguimiento de pedido.',
            [
                ['id' => 'output_1', 'reply_type' => 'choice', 'match_value' => 'talle', 'label' => 'Talle', 'exit' => 'consulta-talles-stock'],
                ['id' => 'output_2', 'reply_type' => 'choice', 'match_value' => 'uniforme', 'label' => 'Uniforme', 'exit' => 'uniformes-corporativos'],
                ['id' => 'output_3', 'reply_type' => 'choice', 'match_value' => 'pedido', 'label' => 'Pedido', 'exit' => 'ticket-talle-cambio'],
                ['id' => 'output_4', 'reply_type' => 'fallback', 'match_value' => null, 'label' => 'Otra', 'exit' => null],
            ],
            $bySlug,
        );
        $this->seedFunnelGraph(
            $bySlug('consulta-talles-stock'),
            'Pedí prenda, talle y color. Si hay stock, ofrecé reserva. Si no, registrá el lead.',
            [
                ['id' => 'output_1', 'reply_type' => 'choice', 'match_value' => 'reserva', 'label' => 'Reserva', 'exit' => 'registrar-lead-mayorista'],
                ['id' => 'output_2', 'reply_type' => 'choice', 'match_value' => 'sin-stock', 'label' => 'Sin stock', 'exit' => 'ticket-talle-cambio'],
                ['id' => 'output_3', 'reply_type' => 'fallback', 'match_value' => null, 'label' => 'Otra', 'exit' => null],
            ],
            $bySlug,
        );
        $this->seedFunnelGraph(
            $bySlug('uniformes-corporativos'),
            'Calificá el pedido B2B: presupuesto, visita al showroom o seguimiento.',
            [
                ['id' => 'output_1', 'reply_type' => 'choice', 'match_value' => 'presupuesto', 'label' => 'Presupuesto', 'exit' => 'registrar-lead-mayorista'],
                ['id' => 'output_2', 'reply_type' => 'choice', 'match_value' => 'cita', 'label' => 'Cita', 'exit' => 'agendar-cita-showroom'],
                ['id' => 'output_3', 'reply_type' => 'fallback', 'match_value' => null, 'label' => 'Otra', 'exit' => null],
            ],
            $bySlug,
        );
    }

    /**
     * @param  list<array{id: string, reply_type: string, match_value: ?string, label: string, exit: ?string}>  $outputs
     * @param  callable(string): (?Automation)  $resolveExit
     */
    private function seedFunnelGraph(?Automation $funnel, string $instruction, array $outputs, callable $resolveExit): void
    {
        if (! $funnel)
        {
            return;
        }

        $mappedOutputs = [];
        $edges = [];
        foreach ($outputs as $output)
        {
            $exitAutomation = $output['exit'] ? $resolveExit($output['exit']) : null;
            $mappedOutputs[] = [
                'id' => $output['id'],
                'reply_type' => $output['reply_type'],
                'match_value' => $output['match_value'],
                'label' => $output['label'],
                'to_automation_id' => $exitAutomation?->id,
            ];

            if ($exitAutomation)
            {
                $edges[] = [
                    'from_client_id' => '1',
                    'from_output' => $output['id'],
                    'to_client_id' => null,
                    'to_automation_id' => $exitAutomation->id,
                ];
            } else
            {
                $edges[] = [
                    'from_client_id' => '1',
                    'from_output' => $output['id'],
                    'to_client_id' => '2',
                ];
            }
        }

        app(AutomationFlowGraphSyncer::class)->sync($funnel, [
            'nodes' => [
                [
                    'client_id' => '1',
                    'key' => 'inicio',
                    'label' => 'Inicio',
                    'prompt_key' => null,
                    'instruction' => $instruction,
                    'is_entry' => true,
                    'position_x' => 80,
                    'position_y' => 120,
                    'outputs' => $mappedOutputs,
                ],
                [
                    'client_id' => '2',
                    'key' => 'cierre',
                    'label' => 'Cierre',
                    'prompt_key' => null,
                    'instruction' => 'Agradecé y cerrá el flujo de forma breve.',
                    'is_entry' => false,
                    'position_x' => 520,
                    'position_y' => 120,
                    'outputs' => [],
                ],
            ],
            'edges' => $edges,
        ]);
    }

    private function seedPrompts(Team $team): void
    {
        PromptSeeder::seedForTeam($team);
        DefaultAssistantFlowPromptsService::syncForTeam((int) $team->id);
    }

    private function seedMailerMessages(Team $team): void
    {
        MessageType::query()->firstOrCreate(['id' => 1], ['name' => 'Mailer', 'status' => 1]);
        MessageType::query()->firstOrCreate(['id' => 2], ['name' => 'WhatsApp', 'status' => 1]);

        $rows = [
            ['name' => 'Newsletter verano Litoral', 'text' => 'Nueva temporada de remeras, jeans y calzado Costa.'],
            ['name' => 'Vuelta al cole Pampa Kids', 'text' => 'Buzos y pantalones escolares con stock por talle.'],
            ['name' => 'Uniformes corporativos 2027', 'text' => 'Armamos la reposición de hoteles, clínicas y logística.'],
            ['name' => 'Seguimiento de pedido Casa Litoral', 'text' => 'Tu pedido ya está en preparación. Te avisamos cuando sale.'],
        ];

        foreach ($rows as $index => $row)
        {
            Message::withoutGlobalScope('team')->create([
                'team_id' => $team->id,
                'name' => $row['name'],
                'type_id' => 1,
                'text' => $row['text'],
                'from_name' => self::TEAM_DISPLAY_NAME,
                'from_address' => 'hola@casalitoral.demo',
                'mail_html' => '<p>'.$row['text'].'</p>',
                'status_id' => $index < 2,
                'show_unsubscribe' => true,
                'enable_open_tracking' => true,
                'enable_click_tracking' => true,
            ]);
        }
    }

    private function argentinaCountryId(): int
    {
        $country = Country::query()->firstOrCreate(
            ['id' => 32],
            ['name' => 'Argentina', 'code' => 'AR'],
        );

        return (int) $country->id;
    }

    /**
     * @return list<array{key: string, name: string, email: string, phone: string, department: string, position: string, hours: int}>
     */
    private function staffRoster(): array
    {
        return [
            ['key' => 'direction-lead', 'name' => 'Valentina Ríos', 'email' => 'admin@growhit.net', 'phone' => '5493415550101', 'department' => 'direction', 'position' => 'Directora general', 'hours' => 40],
            ['key' => 'direction-assist', 'name' => 'Martín Acosta', 'email' => 'martin.acosta@casalitoral.demo', 'phone' => '5493415550102', 'department' => 'direction', 'position' => 'Asistente de dirección', 'hours' => 40],
            ['key' => 'admin-lead', 'name' => 'Lucía Fernández', 'email' => 'lucia.fernandez@casalitoral.demo', 'phone' => '5493415550103', 'department' => 'administration', 'position' => 'Responsable de administración', 'hours' => 40],
            ['key' => 'accountant', 'name' => 'Diego Herrera', 'email' => 'diego.herrera@casalitoral.demo', 'phone' => '5493415550104', 'department' => 'administration', 'position' => 'Contador', 'hours' => 30],
            ['key' => 'collections', 'name' => 'Camila Soto', 'email' => 'camila.soto@casalitoral.demo', 'phone' => '5493415550105', 'department' => 'administration', 'position' => 'Cobranzas', 'hours' => 40],
            ['key' => 'commercial-lead', 'name' => 'Pablo Méndez', 'email' => 'pablo.mendez@casalitoral.demo', 'phone' => '5493415550106', 'department' => 'commercial', 'position' => 'Gerente comercial', 'hours' => 40],
            ['key' => 'commercial-b2b-1', 'name' => 'Sofía Alvarez', 'email' => 'sofia.alvarez@casalitoral.demo', 'phone' => '5493415550107', 'department' => 'commercial', 'position' => 'Ejecutiva B2B', 'hours' => 40],
            ['key' => 'commercial-b2b-2', 'name' => 'Nicolás Ruiz', 'email' => 'nicolas.ruiz@casalitoral.demo', 'phone' => '5493415550108', 'department' => 'commercial', 'position' => 'Ejecutivo B2B', 'hours' => 40],
            ['key' => 'store-seller', 'name' => 'Julieta Paz', 'email' => 'julieta.paz@casalitoral.demo', 'phone' => '5493415550109', 'department' => 'commercial', 'position' => 'Vendedora de local', 'hours' => 36],
            ['key' => 'operations-lead', 'name' => 'Andrés Molina', 'email' => 'andres.molina@casalitoral.demo', 'phone' => '5493415550110', 'department' => 'operations', 'position' => 'Jefe de producción', 'hours' => 40],
            ['key' => 'warehouse', 'name' => 'Florencia Díaz', 'email' => 'florencia.diaz@casalitoral.demo', 'phone' => '5493415550111', 'department' => 'operations', 'position' => 'Encargada de depósito', 'hours' => 40],
            ['key' => 'quality', 'name' => 'Tomás Ibarra', 'email' => 'tomas.ibarra@casalitoral.demo', 'phone' => '5493415550112', 'department' => 'operations', 'position' => 'Control de calidad', 'hours' => 40],
            ['key' => 'marketing-lead', 'name' => 'Marina López', 'email' => 'marina.lopez@casalitoral.demo', 'phone' => '5493415550113', 'department' => 'marketing', 'position' => 'Responsable de marketing', 'hours' => 40],
            ['key' => 'marketing-ads', 'name' => 'Bruno Castro', 'email' => 'bruno.castro@casalitoral.demo', 'phone' => '5493415550114', 'department' => 'marketing', 'position' => 'Community y pauta', 'hours' => 40],
            ['key' => 'support-lead', 'name' => 'Elena Vargas', 'email' => 'elena.vargas@casalitoral.demo', 'phone' => '5493415550115', 'department' => 'customer_service', 'position' => 'Coordinadora de atención', 'hours' => 40],
            ['key' => 'support-agent', 'name' => 'Ramiro Benítez', 'email' => 'ramiro.benitez@casalitoral.demo', 'phone' => '5493415550116', 'department' => 'customer_service', 'position' => 'Agente de soporte', 'hours' => 40],
            ['key' => 'hr-lead', 'name' => 'Carla Núñez', 'email' => 'carla.nunez@casalitoral.demo', 'phone' => '5493415550117', 'department' => 'human_resources', 'position' => 'Responsable de RR.HH.', 'hours' => 30],
            ['key' => 'tech-lead', 'name' => 'Ignacio Peralta', 'email' => 'ignacio.peralta@casalitoral.demo', 'phone' => '5493415550118', 'department' => 'technology', 'position' => 'Responsable de sistemas', 'hours' => 40],
        ];
    }

    private function opportunityStageId(string $slug): int
    {
        $id = OpportunityStage::query()->where('slug', $slug)->value('id')
            ?? OpportunityStage::query()->orderBy('sort_order')->value('id');

        if (! $id)
        {
            throw new RuntimeException('Opportunity stages are missing.');
        }

        return (int) $id;
    }
}

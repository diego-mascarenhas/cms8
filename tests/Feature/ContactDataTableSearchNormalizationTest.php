<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactSentimentHistory;
use App\Models\Module;
use App\Models\User;
use Database\Seeders\ContactSentimentSeeder;
use Database\Seeders\ContactStatusSeeder;
use Database\Seeders\CountrySeeder;
use Database\Seeders\EnterpriseStatusSeeder;
use Database\Seeders\EnterpriseTypeSeeder;
use Database\Seeders\LanguageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContactDataTableSearchNormalizationTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            CountrySeeder::class,
            LanguageSeeder::class,
            ContactStatusSeeder::class,
        ]);

        Module::query()->firstOrCreate(
            ['key' => 'contacts'],
            [
                'name' => 'Contacts',
                'icon' => 'users',
                'description' => 'CRM contacts',
                'status' => 1,
            ],
        );

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->user = User::factory()->withPersonalTeam()->create();
        $team = $this->user->ownedTeams()->first();
        $this->user->forceFill(['current_team_id' => $team->id])->save();
        $this->user->assignRole('admin');
        $team->enableModule('contacts');
    }

    public function test_contact_datatable_search_matches_spanish_accents_when_query_has_none(): void
    {
        $team = $this->user->currentTeam;

        $matching = Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Ana',
            'surname' => 'López Fernández',
            'email' => 'ana.lopez@example.test',
            'profile' => '',
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);

        Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Other',
            'surname' => 'Person',
            'email' => 'other@example.test',
            'profile' => '',
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->contactDataTableUrl('fernandez'));

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('recordsFiltered'));
        $this->assertSame((string) $matching->id, (string) $response->json('data.0.DT_RowId'));
    }

    public function test_contact_datatable_name_column_links_to_show_when_user_can_view(): void
    {
        $team = $this->user->currentTeam;

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Ana',
            'surname' => 'López Fernández',
            'email' => 'ana.lopez-link@example.test',
            'profile' => '',
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get(route('contact-list').'?'.http_build_query($this->contactDataTableBaseQuery()));

        $response->assertOk();
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        $this->assertStringNotContainsString('contact_sources', $queries);

        $row = collect($response->json('data'))->firstWhere('DT_RowId', (string) $contact->id);
        $this->assertNotNull($row);
        $this->assertStringContainsString(route('contact.show', $contact->id), $row['name']);
        $this->assertStringContainsString('<a href', $row['name']);
        $this->assertStringContainsString('rounded-circle', $row['name']);
        $this->assertStringNotContainsString('title="', $row['name']);
        $this->assertStringNotContainsString('ti-mail', $row['action']);
        $eye = strpos($row['action'], 'ti-eye');
        $mood = strpos($row['action'], 'ti-mood-happy');
        $this->assertNotFalse($eye);
        $this->assertNotFalse($mood);
        $this->assertLessThan($mood, $eye);
    }

    public function test_contact_actions_keep_their_positions_when_chat_is_unavailable(): void
    {
        Module::query()->firstOrCreate(
            ['key' => 'list60'],
            ['name' => 'List 60', 'icon' => 'list', 'description' => 'Test', 'status' => 1],
        );
        $team = $this->user->currentTeam;
        $team->enableModule('list60');
        $contacts = Contact::factory()->state(['team_id' => $team->id]);
        $withChat = $contacts->create(['phone' => '5491112345678']);
        $withoutChat = $contacts->create(['phone' => null]);

        $rows = $this->actingAs($this->user)->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson(route('contact-list', $this->contactDataTableBaseQuery()))
            ->assertOk()->collect('data')->keyBy('DT_RowId');

        foreach ([$withChat, $withoutChat] as $contact)
        {
            $document = new \DOMDocument;
            $document->loadHTML($rows[$contact->id]['action']);
            $slots = (new \DOMXPath($document))->query('/html/body/div/*');
            $this->assertCount(4, $slots);
            $icons = [];
            foreach ($slots as $slot)
            {
                $this->assertStringContainsString('w-px-20', $slot->getAttribute('class'));
                $icons[] = $slot->getElementsByTagName('i')->item(0)?->getAttribute('class');
            }
            $this->assertSame([
                'ti ti-eye ti-sm',
                'ti ti-mood-happy ti-sm',
                $contact->is($withChat) ? 'ti ti-message-chatbot ti-sm' : null,
                'ti ti-list-check ti-sm',
            ], $icons);
        }
    }

    public function test_contact_datatable_name_cell_shows_avatar_with_sentiment_badge(): void
    {
        $this->seed(ContactSentimentSeeder::class);

        $team = $this->user->currentTeam;

        $contact = Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Jose',
            'surname' => 'Maria',
            'email' => 'jose.maria@example.test',
            'profile' => '',
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);

        ContactSentimentHistory::create([
            'contact_id' => $contact->id,
            'sentiment_id' => 4,
            'notes' => 'Positive',
        ]);

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get(route('contact-list').'?'.http_build_query($this->contactDataTableBaseQuery()));

        $response->assertOk();

        $row = collect($response->json('data'))->firstWhere('DT_RowId', (string) $contact->id);
        $this->assertNotNull($row);
        $this->assertStringContainsString('<img ', $row['name']);
        $this->assertStringContainsString('🙂', $row['name']);
        $this->assertStringContainsString('title="Positivo"', $row['name']);
        $this->assertSame('<span title="'.e(__('contact_intents.unclear')).'">❔</span>', $row['current_intent']);
    }

    public function test_contact_datatable_search_matches_linked_enterprise_name_without_accents(): void
    {
        $this->seed([
            EnterpriseTypeSeeder::class,
            EnterpriseStatusSeeder::class,
        ]);

        $team = $this->user->currentTeam;

        $enterpriseId = DB::table('enterprises')->insertGetId([
            'team_id' => $team->id,
            'type_id' => 1,
            'status_id' => 1,
            'name' => 'Distribución Ibérica SA',
            'code' => 'DIB',
            'creator_id' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $matching = Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Carlos',
            'surname' => 'Ruiz',
            'email' => 'carlos@example.test',
            'profile' => '',
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);
        $matching->enterprises()->attach($enterpriseId);

        Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Unrelated',
            'surname' => 'Contact',
            'email' => 'unrelated@example.test',
            'profile' => '',
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get($this->contactDataTableUrl('distribucion iberica'));

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('recordsFiltered'));
        $this->assertSame((string) $matching->id, (string) $response->json('data.0.DT_RowId'));
    }

    public function test_contact_datatable_filters_by_country(): void
    {
        $team = $this->user->currentTeam;

        Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'En',
            'surname' => 'España',
            'email' => 'en.espana@example.test',
            'profile' => '',
            'country' => 724,
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);

        Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'En',
            'surname' => 'Argentina',
            'email' => 'en.argentina@example.test',
            'profile' => '',
            'country' => 32,
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);

        $query = $this->contactDataTableBaseQuery();
        foreach ($query['columns'] as $index => $column)
        {
            if ($column['name'] === 'country')
            {
                $query['columns'][$index]['search'] = ['value' => '32', 'regex' => 'false'];
            }
        }

        $response = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get(route('contact-list').'?'.http_build_query($query));

        $response->assertOk();
        $this->assertSame(1, (int) $response->json('recordsFiltered'));
        $names = collect($response->json('data'))->pluck('name')->implode(' ');
        $this->assertStringContainsString('En Argentina', $names);
        $this->assertStringNotContainsString('En España', $names);
    }

    public function test_contact_list_can_filter_archived_contacts(): void
    {
        $team = $this->user->currentTeam;

        $active = Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Ignacio',
            'surname' => 'Activo',
            'email' => 'ignacio.activo@example.test',
            'birthday' => null,
            'profile' => '',
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);
        $archived = Contact::factory()->create([
            'team_id' => $team->id,
            'name' => 'Ignacio',
            'surname' => 'Archivado',
            'email' => 'ignacio.archivado@example.test',
            'birthday' => null,
            'profile' => '',
            'responsible_id' => $this->user->id,
            'creator_id' => $this->user->id,
        ]);
        $archived->delete();

        $page = $this->actingAs($this->user)
            ->get(route('contact-list'))
            ->assertOk()
            ->assertSee('filter.prepend(archiveWrapper)', false)
            ->assertSee("data.archived = $('#contact-archive-filter').val()", false)
            ->assertDontSee('data-archived=', false);

        $document = new \DOMDocument;
        $document->loadHTML($page->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $wrapper = '//*[@id="contact-archive-filter-wrapper"]';
        $this->assertStringContainsString('text-start', $xpath->evaluate('string('.$wrapper.'/@class)'));
        $filter = $wrapper.'//select[@id="contact-archive-filter" and contains(@class, "select2")]';
        $this->assertCount(2, $xpath->query($filter.'/option'));
        $this->assertSame('Activos', $xpath->evaluate('normalize-space('.$filter.'/option[@value="0" and @selected])'));
        $this->assertSame('Archivados', $xpath->evaluate('normalize-space('.$filter.'/option[@value="1"])'));
        $this->assertSame(1, substr_count($page->getContent(), 'assets/vendor/libs/select2/select2.js'));

        $activeResponse = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get(route('contact-list').'?'.http_build_query($this->contactDataTableBaseQuery()));

        $activeResponse->assertOk();
        $activeNames = collect($activeResponse->json('data'))->pluck('name')->implode(' ');
        $this->assertStringContainsString('Ignacio Activo', $activeNames);
        $this->assertStringNotContainsString('Ignacio Archivado', $activeNames);

        $query = $this->contactDataTableBaseQuery();
        $query['archived'] = 1;
        $archivedResponse = $this->actingAs($this->user)->withHeaders([
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ])->get(route('contact-list').'?'.http_build_query($query));

        $archivedResponse->assertOk();
        $this->assertSame(1, (int) $archivedResponse->json('recordsFiltered'));
        $archivedName = (string) $archivedResponse->json('data.0.name');
        $this->assertStringContainsString('Ignacio Archivado', $archivedName);
        $this->assertStringContainsString('Archivado', $archivedName);
        $this->assertStringContainsString(route('contact.restore', $archived->id), (string) $archivedResponse->json('data.0.action'));

        $this->actingAs($this->user)
            ->get(route('contact.show', $archived->id))
            ->assertOk()
            ->assertSee('Este contacto está archivado.')
            ->assertDontSee('Editar contacto')
            ->assertDontSee('cms7/empresa', false)
            ->assertDontSee('ti-database', false);

        $this->actingAs($this->user)
            ->post(route('contact.restore', $archived->id))
            ->assertRedirect(route('contact.show', $archived->id));

        $this->assertNull($archived->fresh()->deleted_at);
        $this->assertNotNull($active->fresh());
    }

    private function contactDataTableUrl(string $searchValue): string
    {
        $query = $this->contactDataTableBaseQuery();
        $query['search'] = ['value' => $searchValue, 'regex' => 'false'];

        return route('contact-list').'?'.http_build_query($query);
    }

    /**
     * @return array<string, mixed>
     */
    private function contactDataTableBaseQuery(): array
    {
        $columns = [];
        foreach ($this->contactDataTableColumnDefinitions() as $def)
        {
            $columns[] = array_merge($def, [
                'search' => ['value' => '', 'regex' => 'false'],
            ]);
        }

        return [
            'draw' => 1,
            'start' => 0,
            'length' => 25,
            'search' => ['value' => '', 'regex' => 'false'],
            'order' => [['column' => 1, 'dir' => 'asc']],
            'columns' => $columns,
        ];
    }

    /**
     * @return array<int, array{data: string, name: string, searchable: string, orderable: string}>
     */
    private function contactDataTableColumnDefinitions(): array
    {
        return [
            ['data' => 'id', 'name' => 'id', 'searchable' => 'false', 'orderable' => 'true'],
            ['data' => 'name', 'name' => 'name', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'current_sentiment', 'name' => 'current_sentiment', 'searchable' => 'true', 'orderable' => 'false'],
            ['data' => 'current_intent', 'name' => 'current_intent', 'searchable' => 'true', 'orderable' => 'false'],
            ['data' => 'responsible_name', 'name' => 'responsible_name', 'searchable' => 'false', 'orderable' => 'false'],
            ['data' => 'categories', 'name' => 'categories', 'searchable' => 'true', 'orderable' => 'false'],
            ['data' => 'country', 'name' => 'country', 'searchable' => 'true', 'orderable' => 'false'],
            ['data' => 'status_id', 'name' => 'status_id', 'searchable' => 'true', 'orderable' => 'true'],
            ['data' => 'action', 'name' => 'action', 'searchable' => 'false', 'orderable' => 'false'],
        ];
    }
}

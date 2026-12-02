<?php

namespace App\Http\Controllers\Api;

use App\Enums\AutomationKind;
use App\Http\Controllers\Controller;
use App\Models\AdPlatformConnection;
use App\Models\Automation;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\EnterpriseDepartment;
use App\Models\EnterpriseOrganization;
use App\Models\MeetingTranscript;
use App\Models\Multimedia;
use App\Models\Opportunity;
use App\Models\Page;
use App\Models\Post;
use App\Models\Prompt;
use App\Models\Server;
use App\Models\Survey;
use App\Models\Team;
use App\Models\User;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class SectionListController extends Controller
{
    public function show(Request $request, string $key): JsonResponse
    {
        $user = $request->user();
        $team = $user?->currentTeam;

        if (! $user || ! $team instanceof Team)
        {
            return response()->json([
                'success' => false,
                'message' => 'No hay un equipo activo.',
            ], 400);
        }

        $denied = $this->deny($user, $key);
        if ($denied instanceof JsonResponse)
        {
            return $denied;
        }

        $search = trim((string) $request->get('search', ''));

        return match ($key)
        {
            'collaborators' => $this->page($request, $this->collaborators($search), fn (Contact $contact): array => [
                'name' => trim($contact->name.' '.($contact->surname ?? '')),
                'email' => (string) ($contact->email ?? ''),
            ]),
            'opportunities' => $this->page($request, $this->opportunities($search), fn (Opportunity $opportunity): array => [
                'name' => (string) $opportunity->name,
                'contact' => trim((string) ($opportunity->contact?->name.' '.($opportunity->contact?->surname ?? ''))),
                'stage' => (string) ($opportunity->stage?->name ?? ''),
                'amount' => (string) ($opportunity->estimated_amount ?? ''),
                'responsible' => (string) ($opportunity->responsible?->name ?? ''),
            ]),
            'meetings' => $this->page($request, $this->meetings($search), fn (MeetingTranscript $meeting): array => [
                'title' => (string) $meeting->title,
                'status' => $this->text($meeting->status),
                'date' => $this->text($meeting->created_at),
            ]),
            'campaigns' => $this->page($request, $this->campaigns($search), fn (Campaign $campaign): array => [
                'name' => (string) $campaign->name,
                'type' => $this->text($campaign->type),
                'status' => $this->text($campaign->status),
                'sends' => (string) ($campaign->sends_count ?? ''),
            ]),
            'surveys' => $this->page($request, $this->surveys($search), fn (Survey $survey): array => [
                'title' => (string) $survey->title,
                'code' => (string) $survey->code,
                'expires' => $this->text($survey->expires_at),
                'status' => $survey->is_active ? 'Activa' : 'Inactiva',
                'responses' => (string) $survey->responses_count,
            ]),
            'servers' => $this->page($request, $this->servers($search), fn (Server $server): array => [
                'name' => (string) $server->name,
                'ip' => (string) ($server->ip ?? ''),
                'url' => (string) ($server->server_url ?? ''),
                'status' => $this->text($server->status_id),
            ]),
            'departments' => $this->page($request, $this->departments($search), fn (EnterpriseDepartment $department): array => [
                'name' => (string) $department->name,
            ]),
            'organization' => $this->page($request, $this->organization($team, $search), fn (EnterpriseOrganization $process): array => [
                'name' => (string) $process->name,
                'department' => (string) ($process->department?->name ?? ''),
                'responsible' => (string) ($process->responsible?->name ?? ''),
            ]),
            'funnels' => $this->page($request, $this->automations(AutomationKind::Funnel, $search), fn (Automation $automation): array => $this->automationRow($automation)),
            'automations' => $this->page($request, $this->automations(AutomationKind::Action, $search), fn (Automation $automation): array => $this->automationRow($automation)),
            'prompts' => $this->page($request, $this->prompts($search), fn (Prompt $prompt): array => [
                'section' => (string) $prompt->section_label,
                'key' => (string) $prompt->section_key,
                'active' => $prompt->is_active ? 'Sí' : 'No',
            ]),
            'integrations' => $this->page($request, $this->integrations($team, $search), fn (AdPlatformConnection $connection): array => [
                'platform' => $this->text($connection->platform),
                'account' => (string) ($connection->ad_account_name ?? ''),
                'status' => $this->text($connection->status),
            ]),
            'landing', 'pages' => $this->page($request, $this->landingPages($search), fn (Page $page): array => [
                'name' => (string) $page->name,
                'status' => $this->text($page->status_id),
            ]),
            'posts' => $this->page(
                $request,
                $this->posts($request->get('type') === 'page' ? 'page' : 'post', $search),
                fn (Post $post): array => $this->postRow($post),
            ),
            'media' => $this->page($request, $this->posts('attachment', $search), fn (Post $post): array => $this->postRow($post)),
            'multimedia' => $this->page($request, $this->multimedia($search), fn (Multimedia $item): array => [
                'title' => (string) $item->title,
                'type' => $this->text($item->type),
                'status' => $this->text($item->status),
            ]),
            'academy' => response()->json([
                'success' => true,
                'data' => [],
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'total' => 0,
                ],
            ]),
            default => response()->json([
                'success' => false,
                'message' => 'Esa sección no existe.',
            ], 404),
        };
    }

    private function deny(User $user, string $key): ?JsonResponse
    {
        $model = match ($key)
        {
            'collaborators' => Contact::class,
            'opportunities' => Opportunity::class,
            'surveys' => Survey::class,
            'departments' => EnterpriseDepartment::class,
            'funnels', 'automations' => Automation::class,
            'prompts' => Prompt::class,
            'posts', 'media' => Post::class,
            'multimedia' => Multimedia::class,
            default => null,
        };

        if ($model === null || Gate::getPolicyFor($model) === null)
        {
            return null;
        }

        if ($user->can('viewAny', $model))
        {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'No tenés acceso a esta sección.',
        ], 403);
    }

    /**
     * @param  Builder<Model>  $query
     * @param  callable(Model): array<string, string>  $map
     */
    private function page(Request $request, Builder $query, callable $map): JsonResponse
    {
        $paginator = $query->paginate(min(50, max(1, (int) $request->get('per_page', 20))));

        return response()->json([
            'success' => true,
            'data' => $paginator->getCollection()->map($map)->values(),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * @return Builder<Contact>
     */
    private function collaborators(string $search): Builder
    {
        $query = Contact::query()->whereHas('user.roles', function ($roles): void
        {
            $roles->where('name', 'collaborator');
        })->orderBy('name');

        if ($search !== '')
        {
            $query->where(function ($inner) use ($search): void
            {
                $inner->where('name', 'like', '%'.$search.'%')
                    ->orWhere('surname', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%');
            });
        }

        return $query;
    }

    /**
     * @return Builder<Opportunity>
     */
    private function opportunities(string $search): Builder
    {
        $query = Opportunity::query()->with(['contact:id,name,surname', 'responsible:id,name', 'stage:id,name'])->latest('id');

        if ($search !== '')
        {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<MeetingTranscript>
     */
    private function meetings(string $search): Builder
    {
        $query = MeetingTranscript::query()->latest();

        if ($search !== '')
        {
            $query->where('title', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<Campaign>
     */
    private function campaigns(string $search): Builder
    {
        $query = Campaign::query()->latest();

        if ($search !== '')
        {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<Survey>
     */
    private function surveys(string $search): Builder
    {
        $query = Survey::query()->withCount('responses')->latest('id');

        if ($search !== '')
        {
            $query->where('title', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<Server>
     */
    private function servers(string $search): Builder
    {
        $query = Server::query()->orderBy('name');

        if ($search !== '')
        {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<EnterpriseDepartment>
     */
    private function departments(string $search): Builder
    {
        $query = EnterpriseDepartment::query()->orderBy('name');

        if ($search !== '')
        {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<EnterpriseOrganization>
     */
    private function organization(Team $team, string $search): Builder
    {
        $query = EnterpriseOrganization::query()
            ->where('team_id', $team->id)
            ->with(['department:id,name', 'responsible:id,name'])
            ->orderBy('order')
            ->orderBy('name');

        if ($search !== '')
        {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<Automation>
     */
    private function automations(AutomationKind $kind, string $search): Builder
    {
        $query = Automation::query()->ofKind($kind)->orderBy('name');

        if ($search !== '')
        {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<Prompt>
     */
    private function prompts(string $search): Builder
    {
        $query = Prompt::query()->orderBy('order');

        if ($search !== '')
        {
            $query->where(function ($inner) use ($search): void
            {
                $inner->where('section_label', 'like', '%'.$search.'%')
                    ->orWhere('section_key', 'like', '%'.$search.'%');
            });
        }

        return $query;
    }

    /**
     * @return Builder<AdPlatformConnection>
     */
    private function integrations(Team $team, string $search): Builder
    {
        $query = AdPlatformConnection::query()
            ->where('team_id', $team->id)
            ->latest('id');

        if ($search !== '')
        {
            $query->where('ad_account_name', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<Page>
     */
    private function landingPages(string $search): Builder
    {
        $query = Page::query()->latest('updated_at');

        if ($search !== '')
        {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<Post>
     */
    private function posts(string $type, string $search): Builder
    {
        $query = Post::query()->where('post_type', $type)->latest('post_date');

        if ($search !== '')
        {
            $query->where('post_title', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return Builder<Multimedia>
     */
    private function multimedia(string $search): Builder
    {
        $query = Multimedia::query()->latest('id');

        if ($search !== '')
        {
            $query->where('title', 'like', '%'.$search.'%');
        }

        return $query;
    }

    /**
     * @return array{name: string, slug: string, active: string}
     */
    private function automationRow(Automation $automation): array
    {
        return [
            'name' => (string) $automation->name,
            'slug' => (string) ($automation->slug ?? ''),
            'active' => $automation->is_active ? 'Sí' : 'No',
        ];
    }

    /**
     * @return array{title: string, slug: string, status: string}
     */
    private function postRow(Post $post): array
    {
        return [
            'title' => (string) $post->post_title,
            'slug' => (string) ($post->post_name ?? ''),
            'status' => (string) ($post->post_status ?? ''),
        ];
    }

    private function text(mixed $value): string
    {
        if ($value instanceof BackedEnum)
        {
            return (string) $value->value;
        }

        if ($value instanceof UnitEnum)
        {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface)
        {
            return $value->format('Y-m-d');
        }

        if ($value === null)
        {
            return '';
        }

        return trim((string) $value);
    }
}

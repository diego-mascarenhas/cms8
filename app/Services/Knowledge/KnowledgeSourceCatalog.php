<?php

namespace App\Services\Knowledge;

use App\Enums\KnowledgeSourceType;
use App\Models\Note;
use App\Models\Post;
use App\Models\Project;
use Illuminate\Support\Facades\View;

class KnowledgeSourceCatalog
{
    public function __construct(
        protected KnowledgeHtmlText $htmlText,
    ) {}

    /**
     * Shared in-app help pages. team_id is null; every team can retrieve them.
     *
     * @return list<array{source_type: string, source_key: string, title: string, url: string, locale: string, permission: string, body: string}>
     */
    public function helpDocuments(): array
    {
        $documents = [];
        foreach ($this->helpPages() as $page)
        {
            $html = View::make($page['view'], $page['data'])->render();
            $body = $this->htmlText->fromHtml($html);
            if ($body === '')
            {
                continue;
            }

            $documents[] = [
                'source_type' => KnowledgeSourceType::Help->value,
                'source_key' => $page['key'],
                'title' => $page['title'],
                'url' => $page['url'],
                'locale' => (string) config('app.locale', 'es'),
                'permission' => 'team',
                'body' => $body,
            ];
        }

        return $documents;
    }

    /**
     * Team CMS pages/posts and project notes. Invoice tables are never indexed.
     *
     * @return list<array{source_type: string, source_key: string, title: string, url: ?string, locale: string, permission: string, body: string}>
     */
    public function teamDocuments(int $teamId): array
    {
        $documents = [];

        $posts = Post::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('post_type', ['post', 'page'])
            ->where('post_status', Post::STATUS_PUBLISH)
            ->orderBy('id')
            ->get(['id', 'post_title', 'post_content', 'post_excerpt', 'post_name', 'post_type']);

        foreach ($posts as $post)
        {
            $body = trim($this->htmlText->fromHtml(
                trim((string) $post->post_title."\n".(string) $post->post_excerpt."\n".(string) $post->post_content),
            ));
            if ($body === '')
            {
                continue;
            }

            $documents[] = [
                'source_type' => KnowledgeSourceType::CmsPost->value,
                'source_key' => (string) $post->id,
                'title' => (string) ($post->post_title ?: 'CMS '.$post->id),
                'url' => $post->post_name ? '/'.$post->post_name : null,
                'locale' => (string) config('app.locale', 'es'),
                'permission' => 'team',
                'body' => $body,
            ];
        }

        $projects = Project::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->orderBy('id')
            ->get(['id', 'name', 'description']);

        foreach ($projects as $project)
        {
            $body = trim((string) $project->name."\n".(string) $project->description);
            if (trim((string) $project->description) === '')
            {
                continue;
            }

            $documents[] = [
                'source_type' => KnowledgeSourceType::Project->value,
                'source_key' => (string) $project->id,
                'title' => (string) ($project->name ?: 'Project '.$project->id),
                'url' => null,
                'locale' => (string) config('app.locale', 'es'),
                'permission' => 'staff',
                'body' => $body,
            ];
        }

        $projectIds = $projects->pluck('id')->all();
        if ($projectIds !== [])
        {
            $notes = Note::query()
                ->where('module_id', 1)
                ->whereIn('reference', $projectIds)
                ->orderBy('id')
                ->get(['id', 'reference', 'name', 'description']);

            foreach ($notes as $note)
            {
                $body = trim((string) $note->name."\n".(string) $note->description);
                if ($body === '')
                {
                    continue;
                }

                $documents[] = [
                    'source_type' => KnowledgeSourceType::ProjectNote->value,
                    'source_key' => (string) $note->id,
                    'title' => (string) ($note->name ?: 'Note '.$note->id),
                    'url' => null,
                    'locale' => (string) config('app.locale', 'es'),
                    'permission' => 'staff',
                    'body' => $body,
                ];
            }
        }

        return $documents;
    }

    /**
     * @return list<array{key: string, view: string, title: string, url: string, data: array<string, mixed>}>
     */
    public function helpPages(): array
    {
        $token = ['apiToken' => 'YOUR_API_TOKEN'];

        return [
            ['key' => 'help.index', 'view' => 'help.index', 'title' => 'Help index', 'url' => '/help', 'data' => $token + ['showOnboardingRegistrationPaymentStep' => false]],
            ['key' => 'help.onboarding', 'view' => 'help.onboarding', 'title' => 'Onboarding', 'url' => '/help/onboarding', 'data' => $token],
            ['key' => 'help.usage', 'view' => 'help.usage', 'title' => 'Usage', 'url' => '/help/usage', 'data' => $token],
            ['key' => 'help.chat-assistant', 'view' => 'help.chat-assistant', 'title' => 'Chat assistant', 'url' => '/help/chat-assistant', 'data' => $token],
            ['key' => 'help.contacts', 'view' => 'help.contacts', 'title' => 'Contacts', 'url' => '/help/contacts', 'data' => $token],
            ['key' => 'help.api', 'view' => 'help.api', 'title' => 'API', 'url' => '/help/api', 'data' => $token],
            ['key' => 'help.api.authentication', 'view' => 'help.api-authentication', 'title' => 'API authentication', 'url' => '/help/api/authentication', 'data' => $token],
            ['key' => 'help.api.contacts', 'view' => 'help.api-contacts', 'title' => 'API contacts', 'url' => '/help/api/contacts', 'data' => $token],
            ['key' => 'help.api.posts', 'view' => 'help.api-posts', 'title' => 'API posts', 'url' => '/help/api/posts', 'data' => $token],
            ['key' => 'help.api.enterprises', 'view' => 'help.api-enterprises', 'title' => 'API enterprises', 'url' => '/help/api/enterprises', 'data' => $token],
            ['key' => 'help.api.payments', 'view' => 'help.api-payments', 'title' => 'API payments', 'url' => '/help/api/payments', 'data' => $token],
            ['key' => 'help.api.products', 'view' => 'help.api-products', 'title' => 'API products', 'url' => '/help/api/products', 'data' => $token],
            ['key' => 'help.api.orders', 'view' => 'help.api-orders', 'title' => 'API orders', 'url' => '/help/api/orders', 'data' => $token],
            ['key' => 'help.api.tasks', 'view' => 'help.api-tasks', 'title' => 'API tasks', 'url' => '/help/api/tasks', 'data' => $token],
            ['key' => 'help.api.prompts', 'view' => 'help.api-prompts', 'title' => 'API prompts', 'url' => '/help/api/prompts', 'data' => $token],
            ['key' => 'help.api.whatsapp', 'view' => 'help.api-whatsapp', 'title' => 'API WhatsApp', 'url' => '/help/api/whatsapp', 'data' => $token],
            ['key' => 'help.api.communications', 'view' => 'help.api-communications', 'title' => 'API communications', 'url' => '/help/api/communications', 'data' => $token],
            ['key' => 'help.environment-variables', 'view' => 'help.environment-variables-index', 'title' => 'Environment variables', 'url' => '/help/environment-variables', 'data' => $token],
            ['key' => 'help.environment-variables.google-analytics', 'view' => 'help.environment-variables-google-analytics', 'title' => 'Google Analytics', 'url' => '/help/environment-variables/google-analytics', 'data' => $token],
            ['key' => 'help.environment-variables.google-people-calendar', 'view' => 'help.environment-variables-google-people-calendar', 'title' => 'Google People and Calendar', 'url' => '/help/environment-variables/google-people-calendar', 'data' => $token],
            ['key' => 'help.team-social-networks', 'view' => 'help.team-social-networks', 'title' => 'Team social networks', 'url' => '/help/team-social-networks', 'data' => $token],
            ['key' => 'help.paid-ads-setup', 'view' => 'help.paid-ads-setup', 'title' => 'Paid ads setup', 'url' => '/help/paid-ads-setup', 'data' => $token],
            ['key' => 'help.woocommerce-configuration', 'view' => 'help.woocommerce-configuration', 'title' => 'WooCommerce', 'url' => '/help/woocommerce-configuration', 'data' => $token],
            ['key' => 'help.wordpress-mcp-cursor', 'view' => 'help.wordpress-mcp-cursor', 'title' => 'WordPress MCP and Cursor', 'url' => '/help/wordpress-mcp-cursor', 'data' => $token],
            ['key' => 'help.plugins', 'view' => 'help.plugins', 'title' => 'Plugins', 'url' => '/help/plugins', 'data' => $token + ['plugins' => []]],
            ['key' => 'help.postgresql-search-unaccent', 'view' => 'help.postgresql-search-unaccent', 'title' => 'PostgreSQL unaccent search', 'url' => '/help/postgresql-search-unaccent', 'data' => $token],
            ['key' => 'help.email-spf-dns', 'view' => 'help.email-spf-dns', 'title' => 'Email SPF and DNS', 'url' => '/help/email-spf-dns', 'data' => $token],
            ['key' => 'help.stripe-webhook', 'view' => 'help.stripe-webhook', 'title' => 'Stripe webhook', 'url' => '/help/stripe-webhook', 'data' => $token],
            ['key' => 'help.team-billing', 'view' => 'help.team-billing', 'title' => 'Team billing', 'url' => '/help/team-billing', 'data' => $token],
            ['key' => 'help.cfo-analysis', 'view' => 'help.cfo-analysis', 'title' => 'CFO analysis', 'url' => '/help/cfo-analysis', 'data' => []],
        ];
    }
}

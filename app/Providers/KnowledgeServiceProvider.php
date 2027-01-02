<?php

namespace App\Providers;

use App\Http\Middleware\EnsureMcpEnabled;
use App\Mcp\Servers\KnowledgeServer;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;

class KnowledgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $mcpEnabled = (bool) config('knowledge.mcp_enabled');
        if (! $mcpEnabled && ! $this->app->runningUnitTests())
        {
            return;
        }

        Mcp::web((string) config('knowledge.mcp_path', '/mcp/cms8'), KnowledgeServer::class)
            ->middleware([EnsureMcpEnabled::class, 'auth.api']);
    }
}

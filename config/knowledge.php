<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Knowledge RAG
    |--------------------------------------------------------------------------
    |
    | When false, cms8 skips ingest jobs, retrieval, and the assistant tool
    | search_team_knowledge. Default is off so current behavior is unchanged.
    |
    */

    'rag_enabled' => filter_var(env('KNOWLEDGE_RAG_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | First-party MCP
    |--------------------------------------------------------------------------
    |
    | Independent from RAG. When false, cms8 does not register MCP routes.
    | The legacy external MCP_ENDPOINT in config/services.php is unrelated.
    |
    */

    'mcp_enabled' => filter_var(env('MCP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'mcp_path' => '/mcp/cms8',

    /*
    |--------------------------------------------------------------------------
    | Demo MCP token
    |--------------------------------------------------------------------------
    |
    | Stable Demo team token restored by DemoMcpTokenSeeder. Keep the value in
    | .env so deploys and reseeds do not rotate the Cursor credential.
    |
    */

    'demo_mcp_token_name' => 'Cursor MCP',

    'demo_mcp_token' => env('DEMO_MCP_TOKEN', ''),

    'chunk_size' => 1200,

    'chunk_overlap' => 200,

    'search_limit' => 8,

    'embedding_dimensions' => (int) env('AI_EMBEDDING_DIMENSIONS', 1536),

];

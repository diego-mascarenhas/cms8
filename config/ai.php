<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default AI Provider Names
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the AI providers below should be the
    | default for AI operations when no explicit provider is provided
    | for the operation. This should be any provider defined below.
    |
    */

    'default' => 'openai',
    'default_for_images' => 'gemini',
    'default_for_audio' => 'openai',
    'default_for_transcription' => 'openai',
    'default_for_embeddings' => 'openai',
    'default_for_reranking' => 'cohere',

    /*
    |--------------------------------------------------------------------------
    | Task-based provider routing (with failover)
    |--------------------------------------------------------------------------
    |
    | Instead of hardcoding a provider (e.g. Lab::Anthropic) at every call site,
    | services declare the *task* they perform (see App\Support\AiTasks) and the
    | provider + failover chain is resolved from here. When the primary provider
    | is overloaded or rate limited, laravel/ai fails over to the next provider.
    |
    | - default_task_provider: primary provider used when a task omits its own.
    | - tasks_failover: comma-separated providers tried after the primary.
    | - tasks: optional per-task overrides ('provider' and/or 'failover').
    |
    */
    'default_task_provider' => env('AI_DEFAULT_TASK_PROVIDER', 'anthropic'),

    'default_task_model' => env('AI_DEFAULT_TASK_MODEL', 'cheapest'),

    'tasks_failover' => env('AI_TASKS_FAILOVER') !== null
        ? array_values(array_filter(array_map('trim', explode(',', (string) env('AI_TASKS_FAILOVER')))))
        : ['openai'],

    'tasks' => [
        'assistant' => [
            'provider' => env('AI_ASSISTANT_PROVIDER', 'anthropic'),
            'model' => env('AI_ASSISTANT_MODEL', 'cheapest'),
            'failover' => env('AI_ASSISTANT_FAILOVER') !== null
                ? array_values(array_filter(array_map('trim', explode(',', (string) env('AI_ASSISTANT_FAILOVER')))))
                : null,
        ],
        'insight' => [],
        'sentiment' => [
            'provider' => env('AI_SENTIMENT_PROVIDER', 'deepseek'),
        ],
        'summary' => [
            'provider' => env('AI_SUMMARY_PROVIDER', 'deepseek'),
        ],
        'shop' => [
            'provider' => env('AI_SHOP_PROVIDER', 'deepseek'),
        ],
        'template' => [],
        'vision' => [
            'provider' => env('AI_VISION_PROVIDER') ?: (filled(env('GEMINI_API_KEY')) ? 'gemini' : 'openai'),
            'model' => env('AI_VISION_MODEL'),
        ],
        'ocr' => [
            'provider' => env('AI_OCR_PROVIDER', 'openai'),
        ],
        'registration' => [],
        'image' => [
            'provider' => env('AI_IMAGE_TASK_PROVIDER', 'openai'),
        ],
        'embedding' => [
            'provider' => env('AI_EMBEDDING_PROVIDER', 'openai'),
            'model' => env('AI_EMBEDDING_MODEL', 'text-embedding-3-small'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Completion models by module
    |--------------------------------------------------------------------------
    |
    | /ai/complete uses the request model when the client sends one. Otherwise
    | it uses the module override below, then the assistant task model.
    | Values may be a model ID or the aliases cheapest, default, and smartest.
    | Empty env values keep the defaults below. Proposals, challenges, and
    | innovation use smartest so Fanyion innovation work is not tied to the
    | assistant Haiku.
    |
    */
    'completion_modules' => [
        'proposals' => [
            'model' => env('AI_MODULE_PROPOSALS_MODEL') ?: 'smartest',
        ],
        'challenges' => [
            'model' => env('AI_MODULE_CHALLENGES_MODEL') ?: 'smartest',
        ],
        'innovation' => [
            'model' => env('AI_MODULE_INNOVATION_MODEL') ?: 'smartest',
        ],
        'website' => [
            'model' => env('AI_MODULE_WEBSITE_MODEL') ?: null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Assistant Model Selection
    |--------------------------------------------------------------------------
    |
    | The chat assistant can use either a fixed model ID or "cheapest" to
    | automatically resolve the provider's cheapest text model at runtime.
    |
    */
    'assistant_provider' => env('AI_ASSISTANT_PROVIDER', 'anthropic'),
    'assistant_model' => env('AI_ASSISTANT_MODEL', 'cheapest'),
    'assistant_failover' => env('AI_ASSISTANT_FAILOVER') !== null
        ? array_values(array_filter(array_map('trim', explode(',', (string) env('AI_ASSISTANT_FAILOVER')))))
        : ['openai'],
    'assistant_timeout' => (int) env('AI_ASSISTANT_TIMEOUT', 60),

    /*
    |--------------------------------------------------------------------------
    | Photo / document OCR model
    |--------------------------------------------------------------------------
    |
    | WhatsApp photos, supplier price-list photos, and documents use this
    | vision model. Supplier photos do not use the shop text model.
    | If the primary model fails, ocr_failover_model is tried next.
    |
    */
    'ocr_model' => env('AI_OCR_MODEL', 'openai/gpt-4o-mini'),
    'ocr_failover_model' => env('AI_OCR_FAILOVER_MODEL', 'anthropic/claude-haiku-4-5-20251001'),
    'ocr_timeout' => (int) env('AI_OCR_TIMEOUT', 180),

    /*
    |--------------------------------------------------------------------------
    | Budget Spec Timeout
    |--------------------------------------------------------------------------
    |
    | Generating a project budget (dimension, times, resources, tasks, tokens)
    | can take longer than a normal assistant reply. Default is 180 seconds
    | to match GenerateProjectFunnelQuoteJob.
    |
    */
    'budget_spec_timeout' => (int) env('AI_BUDGET_SPEC_TIMEOUT', 180),

    /*
    |--------------------------------------------------------------------------
    | Caching
    |--------------------------------------------------------------------------
    |
    | Below you may configure caching strategies for AI related operations
    | such as embedding generation. You are free to adjust these values
    | based on your application's available caching stores and needs.
    |
    */

    'caching' => [
        'embeddings' => [
            'cache' => filter_var(env('AI_EMBEDDINGS_CACHE', false), FILTER_VALIDATE_BOOLEAN),
            'store' => env('AI_EMBEDDINGS_CACHE_STORE', 'redis'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Providers
    |--------------------------------------------------------------------------
    |
    | Below are each of your AI providers defined for this application. Each
    | represents an AI provider and API key combination which can be used
    | to perform tasks like text, image, and audio creation via agents.
    |
    */

    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
            'models' => [
                'text' => [
                    'default' => env('AI_ANTHROPIC_DEFAULT_MODEL', 'claude-haiku-4-5-20251001'),
                    'cheapest' => env('AI_ANTHROPIC_CHEAPEST_MODEL', 'claude-haiku-4-5-20251001'),
                    'smartest' => env('AI_ANTHROPIC_SMARTEST_MODEL', 'claude-opus-4-6'),
                ],
            ],
        ],

        'azure' => [
            'driver' => 'azure',
            'key' => env('AZURE_OPENAI_API_KEY'),
            'url' => env('AZURE_OPENAI_URL'),
            'api_version' => env('AZURE_OPENAI_API_VERSION', '2024-10-21'),
            'deployment' => env('AZURE_OPENAI_DEPLOYMENT', 'gpt-4o'),
            'embedding_deployment' => env('AZURE_OPENAI_EMBEDDING_DEPLOYMENT', 'text-embedding-3-small'),
        ],

        'cohere' => [
            'driver' => 'cohere',
            'key' => env('COHERE_API_KEY'),
        ],

        'deepseek' => [
            'driver' => 'deepseek',
            'key' => env('DEEPSEEK_API_KEY'),
        ],

        'eleven' => [
            'driver' => 'eleven',
            'key' => env('ELEVENLABS_API_KEY'),
            'node_binary' => env('ELEVENLABS_NODE_BINARY', 'node'),
        ],

        'gemini' => [
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
        ],

        'groq' => [
            'driver' => 'groq',
            'key' => env('GROQ_API_KEY'),
        ],

        'jina' => [
            'driver' => 'jina',
            'key' => env('JINA_API_KEY'),
        ],

        'mistral' => [
            'driver' => 'mistral',
            'key' => env('MISTRAL_API_KEY'),
        ],

        'ollama' => [
            'driver' => 'ollama',
            'key' => env('OLLAMA_API_KEY', ''),
            'url' => env('OLLAMA_BASE_URL', 'http://localhost:11434'),
        ],

        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
        ],

        'openrouter' => [
            'driver' => 'openrouter',
            'key' => env('OPENROUTER_API_KEY'),
        ],

        'voyageai' => [
            'driver' => 'voyageai',
            'key' => env('VOYAGEAI_API_KEY'),
        ],

        'xai' => [
            'driver' => 'xai',
            'key' => env('XAI_API_KEY'),
        ],
    ],

];

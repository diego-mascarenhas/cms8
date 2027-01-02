# Local Ollama assistant (deferred)

Status: **documented only**. Do not implement this until there is an explicit decision to do so.

This note records the January 2027 evaluation of running a local model on the Forge server `nidavellir` and connecting CMS8 to it for short, data-backed questions.

## Decision

CMS8 keeps the current assistant on the configured cloud provider (`AI_ASSISTANT_PROVIDER`, default Anthropic).

A local Ollama model is a possible later path for punctual backend questions such as:

1. Invoice number X
2. How much client X owes
3. A report of unpaid invoices

That path is deferred. The current server can host a small model for short prompts. It cannot host the full CMS8 assistant, and it cannot host Cursor Agent.

## What was tested

| Item | Value |
| --- | --- |
| Server | `nidavellir` (`ssh forge@nidavellir.revisionalpha.cloud`) |
| Hardware | 2 CPU, 7.3 GiB RAM, 2 GiB swap, no GPU |
| CMS8 on that server | `/home/forge/cms8.idoneo.dev` (`https://cms8.idoneo.dev`) |
| Ollama install | User-space binary, PM2 process `ollama`, bind `127.0.0.1:11434` |
| Models pulled | `llama3.2` (3B, 2.0 GB), `qwen3.5:4b` (3.3 GB) |
| Public proxy | `https://ollama.idoneo.dev/v1` and `/api`, VPN-restricted |
| Related repo | [idoneo-ollama](https://github.com/diego-mascarenhas/idoneo-ollama) |

Cursor Agent sent prompts of about 30,000 tokens and loaded `qwen3.5:4b` with a 32,768-token context. Prompt evaluation ran at about 15 tokens/s. Both CPUs stayed at 100% and swap filled. That workload is not usable on this machine.

After that test, Ollama was stopped so retries would not reload the model. Starting it again is `pm2 start ollama` on the server.

## Why invoice questions need the database

The model does not have invoice data. Asking it "how much does client X owe?" without a database lookup produces an invented amount.

The useful split is:

1. The user writes a short sentence.
2. The model maps that sentence to an action and its parameters.
3. CMS8 reads the team invoices.
4. The reply uses those figures. The model may phrase the answer, or CMS8 may return the data as-is.

CMS8 already has the tools for that lookup:

- `search_clients`
- `list_invoices`
- `get_invoice_summary`

They live in `app/Services/AssistantToolsService.php`. Authorization is in `app/Services/AssistantToolAuthorizationService.php`.

Totals, unpaid lists, and client balances belong to those tools and to `InvoiceSummaryService`. The model only needs to recognize which question was asked.

## Why the current assistant should stay on the cloud provider

`ChatAssistantReplyService` sends a long system prompt plus the full tool catalog (about 126 tools) through `laravel/ai`. That prompt size is the same class of load that made Cursor unusable on this server.

A later local path, if implemented, should be a separate short lane:

- Short system prompt
- Only the invoice tools, or a JSON action such as `invoice`, `client_balance`, `unpaid_report`
- Context of 2048 or 4096 tokens
- One request at a time
- `llama3.2`, already on the server, or a smaller tag such as `qwen3:1.7b`

The general assistant, WhatsApp flows, and other AI tasks stay on the current providers.

## How CMS8 would connect later

CMS8 and Ollama share `nidavellir`, so production CMS8 can call Ollama on localhost. `config/ai.php` already defines the provider:

```php
'ollama' => [
    'driver' => 'ollama',
    'key' => env('OLLAMA_API_KEY', ''),
    'url' => env('OLLAMA_BASE_URL', 'http://localhost:11434'),
],
```

If that lane is implemented later, the server `.env` would need:

```env
OLLAMA_BASE_URL=http://127.0.0.1:11434
OLLAMA_API_KEY=ollama
AI_ASSISTANT_MODEL=llama3.2
```

Notes for that future change:

- `App\Support\AiTasks::hasProviderKey()` skips a provider whose key is empty. Ollama needs a non-empty `OLLAMA_API_KEY` even though the local server does not check it.
- The `laravel/ai` Ollama aliases `cheapest`, `default`, and `smartest` resolve to `llama3.1:8b` or `llama3.1:70b`. Those models are not installed. A local lane must set an explicit tag such as `llama3.2`.
- Do not set `AI_ASSISTANT_PROVIDER=ollama` for the current full assistant.
- `https://cms8.test` on a Mac cannot reach `127.0.0.1:11434` on `nidavellir`. Local CMS8 would need Ollama on the Mac, or `https://ollama.idoneo.dev` through the VPN.
- Keep Ollama bound to localhost. The public `/v1` proxy is only for clients that cannot use localhost.

## Smaller models that fit this server

These sizes are for short prompts, not for the full assistant:

| Model | Disk | Fit |
| --- | --- | --- |
| `qwen3:0.6b` | 523 MB | Fast labels and yes/no |
| `gemma3:1b` | 806 MB | Light instruction following |
| `qwen3.5:0.8b` | 1.2 GB | Same family as the 4B tag, smaller |
| `qwen3:1.7b` | 1.4 GB | Better balance for Spanish instructions |
| `llama3.2` | 2.0 GB | Already installed; usable with a short prompt |

`qwen3.5:4b` stays on disk from the Cursor test. It is the wrong default for this server.

## Out of scope until implementation is approved

- Changing assistant provider, model, or tools
- Starting Ollama as a CMS8 dependency
- Pointing Cursor or the full CMS8 assistant at the local model
- Letting the model answer invoice amounts without a CMS8 lookup

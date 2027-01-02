# Knowledge RAG + minimal MCP (cms8)

Status: **implemented**. Flags default off (`KNOWLEDGE_RAG_ENABLED=false`, `MCP_ENABLED=false`). Filament admin for sources is still optional and not included.

This spec captures architecture decisions from the January 2027 design work. Use it on any Mac (MacBook or iMac): clone `cms8`, read this file, and tell the agent to follow it.

## Goals

- **RAG** inside cms8: team-scoped semantic search over documentation and unstructured content.
- **Minimal MCP** in the same Laravel app: expose knowledge tools to Cursor, not the full assistant tool catalog (~126 tools).
- **No Sun servers / no Ollama** for this feature: embeddings and chat routing use existing **cloud** providers via `laravel/ai`.
- **Feature flags**: RAG and MCP can be enabled or disabled independently. When disabled, cms8 must behave **exactly as today** (no extra prompts, no MCP routes, no embedding jobs).

## Non-goals

- RAG as primary store for structured business data (invoices, balances, clients). Keep using `AssistantToolsService` tools (`list_invoices`, `search_clients`, etc.).
- Duplicating IDONEO dev MCP in `mcp-server` for cms8 team knowledge.
- Running the full cloud assistant on a small Forge box (see `docs/LOCAL-OLLAMA-ASSISTANT.md` — deferred path, not part of this spec).

---

## Architecture

```text
MacBook (Cursor, git, light PHP)          Nidavellir (Forge)
────────────────────────────────          ───────────────────
Edit code, migrations, tests              cms8.idoneo.dev (staging/prod)
Flags OFF locally → same UX as today      Deploy from git (e.g. dev branch)
Optional: cms8.test + Herd                migrate --force, queue workers
                                          RAG/MCP ON when ready
                                          Embedding API calls from jobs

                    ┌──────────────── cms8 ────────────────┐
                    │ KnowledgeIngest / Retrieve (team_id) │
                    │ pgvector on PostgreSQL               │
                    │ Assistant: search_team_knowledge     │
                    │ laravel/mcp: knowledge_search, …     │
                    └──────────────────────────────────────┘
```

Single domain layer: `app/Services/Knowledge/*` used by the assistant tool, Filament (later), and MCP tools.

---

## Local vs Nidavellir (workflow)

Nidavellir exists because local machines lack capacity. **Develop on the MacBook IDE; run heavy work on the server.**

| Task | MacBook (local) | Nidavellir |
|------|------------------|------------|
| Edit PHP, migrations, rules, docs | Yes | No (avoid editing on server) |
| Git commit / push | Yes | Deploy pulls git |
| `php artisan migrate` (first pass) | Yes, on local Postgres (`cms8` on Herd) | `migrate --force` on deploy |
| `KNOWLEDGE_RAG_ENABLED` / `MCP_ENABLED` | `false` (default) | `true` when testing the feature |
| Queue workers / reindex / embeddings | No | Yes (`QUEUE_CONNECTION` not `sync`) |
| Large pgvector index | Optional tiny local smoke test | Staging DB on server |
| MCP endpoint for Cursor | Off or tunnel to staging URL | `https://cms8.idoneo.dev/...` when enabled |

### Recommended daily flow

1. Open `~/Sites/cms8` in Cursor on the MacBook.
2. Keep RAG and MCP **off** in local `.env` while building schema and services.
3. Push to the Forge-tracked branch (e.g. `dev`).
4. On nidavellir, enable flags in site `.env` only when ready to test ingestion and MCP.
5. Run **queue workers** on Forge for embedding and reindex jobs (Supervisor).

### Optional: SSH tunnel to staging database

If local Postgres is too heavy, point the Mac at **staging** Postgres through SSH (use a **dev/staging** database, not production with live customer data without a policy):

```bash
ssh -N -L 5433:127.0.0.1:5432 forge@nidavellir.revisionalpha.cloud
```

```env
DB_HOST=127.0.0.1
DB_PORT=5433
```

Only if Postgres on the server listens on localhost and you have a dedicated staging DB.

### Cursor “online servers” list

Forge **nidavellir** does not appear in Cursor Cloud Agents. It is a normal SSH host. Add `~/.ssh/config` on the MacBook and use terminal or Remote-SSH. Processing on nidavellir does not require the project to run in a cloud agent VM.

---

## RAG design

### Storage

- **PostgreSQL + pgvector** (cms8 already defaults to `pgsql`).
- Tables (planned): `knowledge_sources`, `knowledge_documents`, `knowledge_chunks` with **`team_id`** on every row used for retrieval.
- Metadata: `source_type`, `source_id`, `url`, locale, permission hints.

### Embeddings (cloud only)

- Task `embedding` in `config/ai.php` (to be added): provider e.g. `openai`, model e.g. `text-embedding-3-small`.
- Same model for **indexing** and **query** embedding.
- Jobs on nidavellir call the API; no Ollama/Sun.

### Sources (phased)

1. Help / in-app documentation.
2. Team-scoped content (pages, project notes) exportable to text.
3. Later: Media Library PDFs/HTML; sensitive modules with strict policies.

Do **not** index invoice tables as free text; use existing invoice tools.

### Assistant integration

- New tool: `search_team_knowledge` (only registered when `KNOWLEDGE_RAG_ENABLED=true`).
- Model decides when to search knowledge vs call invoice/client tools.
- Do not inject retrieved chunks into the system prompt for every request.

---

## Minimal MCP (cms8)

Package: **`laravel/mcp`** (streamable HTTP), auth via **Sanctum** + team scoping (same ideas as `AssistantToolAuthorizationService`).

### v1 tools

| Tool | Purpose |
|------|---------|
| `knowledge_search` | Semantic search; returns chunks + citations |
| `knowledge_list_sources` | Sources visible for the token’s team |

Optional later: `knowledge_get_chunk`, `knowledge_reindex_source` (admin).

Do **not** expose the full assistant tool set over MCP.

### Relation to `config/services.php`

Today: `MCP_ENABLED` and `MCP_ENDPOINT` (legacy external endpoint). This feature adds **first-party** MCP routes on cms8 when enabled. Align env and config when implementing; external `MCP_ENDPOINT` remains unrelated unless you proxy.

---

## Feature flags

| Env | Default | When false |
|-----|---------|------------|
| `KNOWLEDGE_RAG_ENABLED` | `false` | No ingest jobs, no retrieve, no `search_team_knowledge`, empty retrieval service |
| `MCP_ENABLED` | `false` | No MCP routes / tools registered |

Flags are **independent**. With both false, cms8 behaves as before implementation (migrations may add empty tables only).

Optional phase 2: per-team flags in the database.

Implementation pattern: check flags at registration time (service provider) and at the start of each knowledge job/service — not global middleware on the whole app.

---

## Implementation order

1. Migration: `CREATE EXTENSION vector` + knowledge tables (local migrate first, then deploy).
2. `config/knowledge.php` + services under `app/Services/Knowledge/`.
3. `search_team_knowledge` in `AssistantToolsService` (behind flag).
4. Queue jobs for chunk + embed; workers on nidavellir only for heavy use.
5. `laravel/mcp` + two tools (behind `MCP_ENABLED`).
6. Filament admin for sources (optional).

---

## Related docs

- `docs/LOCAL-OLLAMA-ASSISTANT.md` — separate deferred lane for local Ollama; **not** used by this RAG/MCP plan.
- `docs/FORGE-DEPLOYMENT.md` — `migrate --force` on deploy; never `migrate:fresh` in production.

---

## Agent instructions

When implementing this spec:

- Work in **`/Users/magoo/Sites/cms8`** (or the cloned path on the MacBook).
- Respect **Allman** braces, English code, `team_id` conventions, Spatie permissions.
- Do not enable RAG/MCP by default in `.env.example`.
- Do not run git commands (see `.cursor/rules/commit.mdc`).
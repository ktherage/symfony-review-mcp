<div align="center">

# Symfony Reviewer MCP

**A RAG-powered MCP server that reviews your Symfony code the way 20 years of core-team reviews would.**

Ask a LLM to review your code and you get generic advice. Give it thousands of real
code reviews from the Symfony core repository — and it reviews like `nicolas-grekas`, `stof` and
`xabbuh` were looking over your shoulder.

[![PHP](https://img.shields.io/badge/PHP-8.5-8892BF?logo=php&logoColor=white)](https://www.php.net/releases/8.5/)
[![Symfony](https://img.shields.io/badge/Symfony-8.2-000000?logo=symfony&logoColor=white)](https://symfony.com/)
[![MCP](https://img.shields.io/badge/MCP-Server-blue)](https://modelcontextprotocol.io)
[![Ollama](https://img.shields.io/badge/Ollama-embeddinggemma--300m-white)](https://ollama.com/)
[![Qdrant](https://img.shields.io/badge/Qdrant-vector%20store-white)](https://qdrant.tech/)
[![PHPUnit](https://img.shields.io/badge/PHPUnit-13.5-3C9CD7)](https://phpunit.de/)
[![PHPStan](https://img.shields.io/badge/PHPStan-2.4-4F5B93)](https://phpstan.org/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

</div>

---

## TL;DR

Symfony has **20+ years of public code reviews** on GitHub — every merged PR carries comments from
the core team (`nicolas-grekas`, `stof`, `dunglas`, `xabbuh`, …) and dozens of contributors. That's
a goldmine of domain-specific review patterns: which arguments convince, which patterns get rejected,
what the community considers *good* Symfony code.

**Symfony Reviewer MCP** turns that history into a searchable semantic index (RAG) and exposes it
through the [Model Context Protocol](https://modelcontextprotocol.io), so your LLM of choice can
review your code *as*:

> *"Review this code the way stof would"*
> — review `as` the most prolific core-team reviewer

> *"Review this code the way any Symfony contributor would"*
> — review `as` the whole community

> *"Review this code the way any core-team member would"*
> — get a panel of experts

Everything runs locally — **PHP 8.5 + Symfony 8.2**, [Ollama](https://ollama.com/) for embeddings
(`embeddinggemma-300m`, 768 dims), [Qdrant](https://qdrant.tech/) as the vector store.
**No GPU required**: the full historical indexing runs on CPU in a few days, then the MCP server
serves fast semantic lookups.

## Features

| Tool / Prompt | Role |
|---|---|
| `review_as_person` *(tool)* | Semantic search for reviews by a specific reviewer (`nicolas-grekas`, `stof`, …) |
| `review_as_group` *(tool)* | Semantic search by affiliation group (`MEMBER`, `CONTRIBUTOR`, `NONE`) |
| `review_as_person` *(prompt)* | Formatted prompt built on top of the matching tool |
| `review_as_group` *(prompt)* | Formatted prompt built on top of the matching tool |
| `get_stofed` *(prompt)* | Forces the reviewer persona to `stof` |
| `hq_review` *(prompt)* | Multi-review: queries **14 top reviewers** and synthesizes a markdown report |

## Architecture

Two big blocks share a single common point — the Qdrant collection:

1. **RAG generation** — fetch → dataset → vectorization → indexing
2. **MCP server** — semantic retrieval → tool results for the LLM client

```mermaid
flowchart TD
    subgraph Build[RAG generation]
        A["GitHub API (symfony/symfony)"] --> B["PullsFetcher (merged PRs only)"]
        B --> C["ReviewsFetcher (comments + replies)"]
        C --> D["DatasetGenerator (var/dataset/pull-{id}.txt)"]
        D --> E["Builder"]
        E --> F["Ollama (embeddinggemma-300m)"]
        F --> G["Qdrant (collection: reviews)"]
    end

    subgraph Serve[MCP server]
        H["MCP tool call (review_as_group / review_as_person)"] --> I["Retriever (semantic search)"]
        I --> G
        I --> J["LLM client (Claude Desktop, …)"]
    end
```

## Quick start

Requires [Docker](https://www.docker.com/) with the Qdrant and Ollama services reachable
(the compose file uses the external networks `shared_qdrant` and `shared_ollama`).

```bash
git clone https://github.com/ktherage/symfony-review-mcp
cd symfony-review-mcp

# 1. Install dependencies (host composer: the image ships without it)
make install

# 2. Build the image and start the log-tailing container
make up

# 3. Build the RAG (fetch → dataset → vectorize → index)
make build

# 4. Start the MCP server (stdio)
make serve
```

> The initial `mcp:build` runs through *every* historical review of the Symfony repository
> and vectorizes them one by one on CPU — expect it to take **several days** on the first run.
> The build is incremental and crash-safe (see [below](#how-it-works)), so you can stop and
> restart it freely.

### Makefile targets

| Target | Role |
|---|---|
| `make install` | `composer install` on the host |
| `make up` / `make down` | Rebuild the image (no cache) and start / stop the `cli` container |
| `make build` | `mcp:build` through `docker compose run --rm -T cli` |
| `make serve` | `mcp:server` (stdio) through `docker compose run --rm -T cli` |
| `make inspector` | [MCP Inspector](https://github.com/modelcontextprotocol/inspector) on the image, running as your host uid with `var/log` mounted |
| `make clean-logs` | Truncate `var/log/dev.log` and `var/log/prod.log` (so `tail -F` keeps following) |
| `make test` / `make stan` / `make cs` | PHPUnit, PHPStan and php-cs-fixer (dry-run) in the running container |

`make` exports your `UID`/`GID` (files written to the mounted `./var` belong to you) and
`APP_VERSION` (`git describe --tags --always --dirty`).

## Configuration

All configuration lives in `.env`:

| Variable | Role |
|---|---|
| `GITHUB_TOKEN` | [GitHub personal access token](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens) |
| `QDRANT_DSN` | Qdrant service URL (e.g. `http://qdrant_db:6333`) |
| `OLLAMA_DSN` | Ollama service URL (e.g. `http://ollama:11434`) |
| `HTTP_CACHE_TTL_RULES` | JSON object `{"regex on 'METHOD url'": ttl_seconds}`; first match wins, `0` = no cache, no match = 365 days |
| `EMBEDDING_MODEL` | Ollama embedding model (default `hf.co/ggml-org/embeddinggemma-300m-qat-q8_0-GGUF:Q8_0`) |
| `EMBEDDING_DIMENSIONS` | Vector dimension of that model (default `768`) |
| `QDRANT_COLLECTION` | Qdrant collection name (default `reviews`) |

`APP_VERSION` (version reported in the MCP metadata) is not read from `.env`: it is a Docker build
arg, defaulting to `dev` and set to `git describe --tags --always --dirty` by `make`.

### Logging

Monolog writes **only** to `var/log/{env}.log` (`debug` level in `dev`, `info` in `prod`): stdout is
reserved for the MCP JSON-RPC stream, and PHP errors go to stderr (`display_errors=stderr`). The `cli`
container just tails both log files, so follow them with:

```bash
docker compose logs -f cli
```

### Docker image

The image is slim on purpose: a `.dockerignore` allow-list ships only `composer.json`,
`composer.lock`, `bin/` and `src/` (no `.env`, no `.git`), dependencies are installed without dev
packages in a `composer` build stage, and the final `php:8.5-cli-alpine` stage runs as `www-data`
with the prod container compiled at build time.

## Usage

### Building the RAG

```bash
# Full pipeline: fetch → dataset → vectorization
php bin/console mcp:build

# Re-vectorize without re-fetching (uses the dataset cache)
php bin/console mcp:build --skip-generation -G

# Re-fetch without re-vectorizing (uses the ragged cache)
php bin/console mcp:build --skip-build -B
```

### Starting the MCP server

```bash
php bin/console mcp:server
```

or via Docker, wiring the services running on your host:

```bash
docker run -i --rm --init \
  --add-host=host.docker.internal:host-gateway \
  -e QDRANT_DSN=http://host.docker.internal:6333 \
  -e OLLAMA_DSN=http://host.docker.internal:11434 \
  symfony-reviewer-mcp-cli
```

Then register the server in Claude Desktop (`claude_desktop_config.json`) — or any MCP client:

```json
{
  "mcpServers": {
    "symfony-reviewer": {
      "command": "docker",
      "args": [
        "run", "-i", "--rm", "--init",
        "--add-host=host.docker.internal:host-gateway",
        "-e", "QDRANT_DSN=http://host.docker.internal:6333",
        "-e", "OLLAMA_DSN=http://host.docker.internal:11434",
        "symfony-reviewer-mcp-cli"
      ]
    }
  }
}
```

## How it works

### Data fetching

`PullsFetcher` pages `GET /repos/symfony/symfony/pulls?state=all&per_page=100`, keeping only PRs
whose `merged_at` is not null — no point training on rejected ideas. Instead of paging blindly, it
follows the `rel="next"` URL of the
[`Link` header](https://docs.github.com/en/rest/using-the-rest-api/using-pagination-in-the-rest-api)
(parsed with Symfony WebLink's `HttpHeaderParser`)
until the last page, which has none. PR list pages slide as new PRs land, so they get one day. Review comments of a merged PR
are frozen, so they keep the 365-day default.

`ReviewsFetcher` then walks `GET /repos/symfony/symfony/pulls/{id}/comments?per_page=100` per PR,
following `rel="next"` the same way until every page is collected, and rebuilds the
real conversation tree — parent comments with their replies attached. The catch: the GitHub API
does not guarantee comment order. If a reply arrives before its parent, it is parked in a temporary
pool (`$repliesTempPool`) and re-attached as soon as the parent shows up — otherwise any thread
where three people argue about tabs vs spaces, out of order, would silently lose replies.

### The HTTP decorator chain: logging & caching

Both fetchers go through a small chain of [HTTP decorators](https://symfony.com/doc/current/http_client.html#decorating-the-client):

```mermaid
flowchart TD
    A["GithubHttpClient (scoping + Bearer auth)"] --> B["CachedHttpClient (filesystem cache, TTL per rule)"]
    B --> C["LoggedHttpClient (structured logging)"]
    C --> D["HttpClient::create() (native Symfony)"]
```

Each decorator adds one responsibility. `CachedHttpClient` asks `CacheTtlResolver` for the TTL of the first matching
`HTTP_CACHE_TTL_RULES` regex (`0` skips the cache), never caches error responses (URL-only keys, fine for the GitHub GET fetchers), otherwise stores a serializable
`CachedResponse`. The serialization trap: [`HttpClient::getInfo()`](https://symfony.com/doc/current/http_client.html#information-related-to-the-response)
contains a `pause_handler` key holding a `Closure`, which cannot be serialized — `CachedResponse`
filters non-serializable values out:

```php
$this->info = array_filter($info, static fn ($v): bool => !$v instanceof \Closure);
```

Without that filter, `FilesystemAdapter` fails *silently* (the serialization exception is swallowed
by `DefaultMarshaller` with `throwOnSerializationFailure` set to `false`) and the cache key is
quietly dropped.

### Dataset generation

Once fetched, `DatasetGenerator` turns each PR and its reviews into a structured text file:

```
[PULL_REQUEST]
    id: 54321
    author: nicolas-grekas
    author_association: MEMBER
    description:
        [HttpKernel] Fix edge case in exception handling

[REVIEWS]
    [REVIEW_1234]
        replyTo:
        reviewer: stof
        reviewer_association: MEMBER
        file: src/Component/HttpKernel/Event/ExceptionEvent.php
        diff:
            @@ -88,7 +88,7 @@
             public function getThrowable(): ?\Throwable
             {
        comment:
            We should keep the original exception here,
            the wrapper is only for internal use.

        reactions:
            +1: 5
            -1: 0
            laugh: 0
            hooray: 0
            confused: 0
            heart: 0
            rocket: 0
            eyes: 0
```

These live in `var/dataset/pull-{id}.txt` and are the ground truth for vectorization.

### Vectorization & storage

Files are sent to Ollama with the exact same embedding model used at build time, so vectors stay
comparable at query time. The model, vector dimension and Qdrant collection come from `EMBEDDING_MODEL`,
`EMBEDDING_DIMENSIONS` and `QDRANT_COLLECTION` (defaults: `hf.co/ggml-org/embeddinggemma-300m-qat-q8_0-GGUF:Q8_0`,
`768`, `reviews`; distance is always `Cosine`). A model mismatch would silently compare apples with oranges:
changing the model or dimension means re-indexing into a new collection.

```mermaid
sequenceDiagram
    participant AI as Symfony AI (Builder)
    participant Ollama
    participant Model as embeddinggemma-300m
    participant Qdrant

    AI->>Ollama: vectorize(dataset file content)
    Ollama->>Model: model inference
    Model-->>Ollama: 768 float values
    Ollama-->>AI: Vector (768 dimensions)
    AI->>Qdrant: add(VectorDocument)
    Qdrant-->>AI: confirmation
```

Indexing is **sequential by design** — without a dedicated GPU, the iGPU/CPU does the matrix math
and only one vectorization fits at a time. It's a pragmatic trade-off, not a PHP/Qdrant limit.

### Crash-safety via atomic file renames

Instead of a database table to track processed files, the `Builder` uses atomic `rename()`s:

```
pull-{id}.txt                  → ready to process
processing_pull-{id}.txt       → being vectorized
ragged_pull-{id}.txt           → vectorized successfully
```

Crash-safe by construction: if the script dies mid-way, `recoverOrphanedProcessingFiles()` puts the
orphaned `processing_*` files back in queue on the next run. No locks, no database, no race
conditions.

## Project structure

```
src/
├── Command/
│   └── BuildCommand.php             # CLI command: mcp:build
├── HTTP/
│   ├── CacheTtlResolver.php         # HTTP_CACHE_TTL_RULES: first matching regex → TTL
│   ├── CachedHttpClient.php         # filesystem cache decorator (TTL from CacheTtlResolver)
│   ├── CachedResponse.php           # serializable response (filters Closures)
│   ├── GithubHttpClient.php         # GitHub scoping + Bearer auth
│   └── LoggedHttpClient.php         # structured logging decorator
├── Kernel.php                       # Symfony HTTP-less kernel & DI wiring
├── MCP/
│   ├── Prompts/
│   │   ├── GetStofedPrompt.php      # persona: stof
│   │   ├── HQReviewPrompt.php       # 14-reviewer synthesis
│   │   ├── ReviewAsGroupPrompt.php
│   │   └── ReviewAsPersonPrompt.php
│   └── Tools/
│       ├── ReviewAsGroupMatchingFileDiffTool.php
│       └── ReviewAsPersonMatchingFileDiffTool.php
└── RAG/
    ├── Builder.php                  # atomic vectorization pipeline
    ├── Dataset/
    │   └── DatasetGenerator.php     # pull-{id}.txt generation
    └── Fetcher/
        ├── PullsFetcher.php         # merged PRs (Link rel="next")
        └── ReviewsFetcher.php       # comment threads + replies (Link rel="next")
```

## Limitations & next steps

What worked well:
- **Atomic file-rename pattern** — elegant, crash-safe, zero infrastructure.
- **Incremental pipeline** — re-running `mcp:build` on existing files is a no-op.
- **Local Ollama embeddings** — 768 dims is fast yet rich enough for semantic review search.

What to improve:
- **Batch vectorization** — documents are added one by one; a batch upsert would be much faster.
- **No incremental RAG updates** — the pipeline is add-only; edited PR comments on GitHub are not
  purged/updated automatically.
- **Webhook updates** — listen to merged-PR events instead of periodic rebuilds.
- **Use Qdrant payloads** — store the raw GitHub JSON in the document `metadata` to filter/index by
  `reviewer_association`, date or reactions, without re-parsing the text.
- **Reaction-weighted scoring** — Qdrant *Formula Queries* could blend reaction counts into the
  final score, so community-validated reviews rank higher.
- **Add your own conventions** — swap the corpus for your own team's reviews to enforce your own
  review culture.

## Why PHP?

The most surprising takeaway: **PHP is a perfectly viable language for RAG pipelines.** Symfony's
`HttpClient`, `Cache` and `Console` components, combined with the
[`symfony/ai-*`](https://github.com/symfony/ai) packages, handle everything from HTTP decoration to
vector-store operations. You don't need Python for semantic search — sometimes the best tool for
the job is the one you already master.

## License

[MIT](LICENSE)

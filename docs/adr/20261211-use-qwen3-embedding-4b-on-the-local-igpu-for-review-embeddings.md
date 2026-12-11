# Use qwen3-embedding:4b on the local iGPU for review embeddings

- Status: accepted
- Deciders: Kévin Thérage
- Date: 2026-12-11
- Tags: rag, embeddings, ollama, gpu, performance

Technical Story: v2 of the RAG — index one point per review thread instead of one point per pull request.

## Context and Problem Statement

v1.0.0 embeds one document per merged pull request (`var/dataset/pull-{id}.txt`, up to 512 KB) with
`hf.co/ggml-org/embeddinggemma-300m-qat-q8_0-GGUF:Q8_0` (768 dimensions, ~2k tokens context).
Most documents are far longer than the model context, so their vector mostly reflects the beginning of the
pull request body rather than the reviews. Retrieval quality is poor and the MCP tools return far too much context.

v2 re-indexes everything with a much smaller unit: one point per review thread (root comment, its replies,
the last lines of the diff hunk and a short pull request context). Since the whole corpus is re-indexed anyway,
which embedding model should we use?

## Decision Drivers

- **Retrieval quality on code**: queries are a file path plus a diff, documents are diff hunks plus review comments.
- **Local only**: embeddings are computed by the Ollama container, no paid or remote API.
- **Hardware budget**: an Intel Core i5-1145G7 laptop with an Iris Xe iGPU (Tiger Lake GT2), used through Vulkan.
- **Indexing time**: ~41,000 review threads (lower bound from the v1 dataset, which is capped at 30 comments per pull request).
- **Query latency**: every MCP tool call embeds the query diff with the same model.

## Considered Options

- `embeddinggemma` 300M Q8 (current model)
- `qwen3-embedding:0.6b`
- `qwen3-embedding:4b`

## Decision Outcome

Chosen option: "`qwen3-embedding:4b`", because it is the strongest code retrieval model we can run locally
(Qwen3-Embedding paper: ~80 on MTEB Code v1 for the 4B model), and the one-off indexing cost is acceptable on a
best-effort basis once the iGPU is enabled. Indexing quality matters more than indexing duration: the index
is built once and then updated incrementally.

Benchmark run on 2026-12-11 with 50 review excerpts of ~1,500 characters each (fewer samples on CPU),
Ollama 0.40.22 in Docker, all model layers offloaded to the GPU (`ollama ps` reports `100% GPU`):

| Model | Dimensions | GPU (Vulkan, per text) | CPU only (per text) | GPU speed-up | ~41,000 threads on GPU |
|---|---|---|---|---|---|
| embeddinggemma 300M Q8 | 768 | 0.27 s | 2.4 s | ×9 | ~3 h |
| qwen3-embedding:0.6b | 1,024 | 0.67 s | 6.0 s | ×9 | ~8 h |
| **qwen3-embedding:4b** | **2,560** | **4.0 s** | **24.5 s** | **×6** | **~45 h** (~280 h on CPU) |

Batching inputs (10 per `/api/embed` call) brought no measurable gain: the GPU is the bottleneck.

GPU enablement (Ollama `compose.yaml`, outside this repository): `devices: /dev/dri`, `group_add` for the
`video` (44) and `render` (109) groups, `OLLAMA_VULKAN=1` and `OLLAMA_IGPU_ENABLE=1`. Without the last one,
Ollama detects the Iris Xe but drops it because it is an integrated GPU.

### Positive Consequences

- Better semantic matching between a query diff and indexed diff hunks and comments, compared to embeddinggemma.
- 32k tokens context: no silent truncation for long threads.
- Matryoshka embeddings: vectors can later be shortened (e.g. to 1,024 dimensions) to save Qdrant storage without re-training.

### Negative Consequences

- **Indexing takes about two days** of continuous GPU time. The pipeline must be resumable and idempotent
  (Messenger queue, point id = root comment id), and indexing must never be started on CPU only.
- **4 seconds per query embedding** on every MCP tool call. The `hq_review` prompt queries 14 reviewers with the
  same diff: the query vector must be computed once and reused with different reviewer filters.
  The model must stay loaded between calls (`OLLAMA_KEEP_ALIVE`).
- **Larger vectors**: 2,560 float32 values ≈ 10 KB per point, ~420 MB for 41,000 threads. Acceptable, and Qdrant
  scalar quantization can reduce it if needed.
- **Query instruction**: Qwen3 embedding models expect an instruction prefix on queries only
  (`Instruct: <task>\nQuery: <text>`). Documents are embedded without prefix.
- Model name and vector size can no longer be hard-coded (`768` in `Kernel.php` and `Builder.php`):
  they become `EMBEDDING_MODEL` and `EMBEDDING_DIMENSIONS` environment variables. The v1 `reviews` collection is
  kept untouched; v2 uses a new `review_threads` collection.

## Pros and Cons of the Options

### embeddinggemma 300M Q8

- Good, because it is the fastest option (~3 h for the whole corpus on GPU, 0.27 s per query).
- Good, because it is already used by v1 and has the smallest vectors (768).
- Bad, because its ~2k tokens context truncated most v1 documents.
- Bad, because it is the weakest of the three on code retrieval.

### qwen3-embedding:0.6b

- Good, because it is a realistic middle ground (~8 h, 0.67 s per query).
- Good, because it has a 32k context and is better than embeddinggemma on code according to published benchmarks.
- Bad, because it is noticeably below the 4B model on code retrieval.

### qwen3-embedding:4b

- Good, because it is the best code retrieval model that runs locally on this hardware.
- Good, because the 2,560-dimension vectors can be shortened later if storage becomes an issue.
- Bad, because indexing takes ~45 h on the iGPU, and is not realistic on CPU (~280 h).
- Bad, because each query costs ~4 s.

## Links

- Retrieval quality is still to be measured with the evaluation set (20 to 30 real threads, recall@5 and MRR).
  If `qwen3-embedding:4b` is not clearly better than `qwen3-embedding:0.6b` on it, this ADR should be superseded.
- [Qwen3 Embedding: Advancing Text Embedding and Reranking Through Foundation Models](https://arxiv.org/pdf/2506.05176)
- [EmbeddingGemma: Powerful and Lightweight Text Representations](https://arxiv.org/pdf/2509.20354)
- [Ollama Docker documentation (Vulkan)](https://docs.ollama.com/docker)
- [Building a RAG-powered code review assistant](https://ktherage.github.io/blog/2026/building-a-rag-powered-code-review-assistant/)

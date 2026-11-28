# Agama — Ask the Books

Front end for the Śaiva Āgamas RAG, served from
`https://agama.socialnews.xyz` on the Plesk box. The first book live is
the *Kirana Agama* (Kiranāgama); more Āgamas can be added the same way.

## What it does

Visitor asks a question → `ask.php` embeds it with the box gemma service
(`127.0.0.1:8797`, embeddinggemma-2) → retrieves the 5 closest passages
from `l9huvwhjjmwprag_embeddings_kirana` (`ORDER BY VEC_DISTANCE_COSINE`)
→ OpenRouter `openrouter/free` answers **only** from those passages, with
Part and PDF page numbers. Same pipeline as the Sanatana Dharma and Vemana
RAGs, and as the Kaggle notebook that built the index.

## The book

*Kirana Agama*, one of the 28 root Śaiva Āgamas, in the English translation
by Dr. S. P. Sabharathnam (Himalayan Academy, 2006). Four parts, 757 pages:
Part I Vidyā Pāda (193 pp), Part II Kriyā Pāda (196), Part III Caryā Pāda
(163), Part IV Yoga Pāda (213) — the four pādas together hold 64 chapters
(jñāna 12, kriyā 18, caryā 27, yoga 7).

The PDFs are scans with no text layer, including handwritten pages, so the
text was transcribed by a vision model (Gemini 2.5 Flash, Nov 27, 2026):
835 chunks, 768-dim embeddinggemma-2 vectors. The closing page (Part IV,
p.213) was hand-verified: "kriyā kāṇḍa – 18" (the page's own total of 64
chapters is the proof). Build: `~/workspace/kirana-rag/` — PDFs, vision
OCR, verification; index on Hugging Face `agk4444/kirana-agama-rag`
(`kirana_rag_chunks_gemma.json` + `kirana_rag_index_gemma.npz`). Retrieval
was tested on Kaggle first (Nov 27): four padas, sakala/niskala,
eligibility all correct; the internet question correctly refused.

## Files

- `index.html` — the page (no build step, no framework)
- `assets/style.css`, `assets/app.js` — look and behaviour
- `ask.php` — the JSON API (`POST {"question": "..."}`)
- `config.example.php` — optional key file (copy to `config.php`; see below)
- `data/.htaccess` — blocks web access to the rate-limit store
- `import_kirana_to_box.py` — loads the index into MariaDB (box step 1)
- `favicon.ico`, `favicon-32x32.png`, `favicon-512.png`, `apple-touch-icon.png`
  — cream आ (first syllable of Āgama) on burnt saffron, drawn with PIL +
  Noto Sans Devanagari; same tile style as the Vemana వే favicon, distinct
  mark and colour

## Deploy

Plesk subdomain `agama.socialnews.xyz`, doc root
`/var/www/vhosts/socialnews.xyz/agama.socialnews.xyz/`; upload these files,
then `php -l ask.php`. New subdomains inherit mod_pagespeed — if the page
comes back blank (HTTP 200, empty body), add `ModPagespeed off` in Additional
Apache directives (same fix as sanatana.socialnews.xyz, Nov 18).

## Box steps (after upload)

1. Copy `kirana_rag_index_gemma.npz` + `kirana_rag_chunks_gemma.json` to the
   box (from the Kaggle notebook Output panel, or the private HF dataset)
   and run `python3 import_kirana_to_box.py` (creates the table, inserts
   835 rows, runs a four-padas smoke test).
2. `ALTER TABLE l9huvwhjjmwprag_embeddings_kirana ADD VECTOR INDEX idx_kirana_vec (embedding) DISTANCE=cosine;`
3. Ask a test question on the live site: the four padas (expect jñāna 12,
   kriyā 18, caryā 27, yoga 7 = 64, from Part IV p.213), then the internet
   question (expect a refusal).

## Notes

- **Rate limit:** 20 questions per IP per hour, file-based in `data/`.
  It fails open (no limit) if the directory isn't writable — the page
  must be writable by PHP for the limit to work.
- **DB credentials** come from `wp-config.php` at its absolute path in
  `ask.php` (same file the importer uses). If the WordPress install ever
  moves, update it.
- **No answer cache** — the Sanatana/Vemana live sites run uncached too
  (Nov 25 call), so a repeat question re-runs the full pipeline.
- **Answer model:** `openrouter/free`, Gopi's live-site choice for the
  other two books. The Kaggle test used `qwen/qwen3.5-9b` and answered
  well — one-line change to `CHAT_MODEL` in `ask.php` if ever wanted.
- **OpenRouter key** — first hit wins: env var, `config.php`, or the
  WordPress option `wprag_openrouter_key` (already saved, so usually
  nothing to do).
- **Costs:** embeddings are free (local service). Answers cost nothing on
  the free model; the rate limit is the only guard.
- **No login, no tracking.** The translation is freely distributed by
  Himalayan Academy; the page keeps no logs beyond the rate-limit
  timestamps.

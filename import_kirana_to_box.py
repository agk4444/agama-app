"""Import the Kirana Agama Gemma index (vision OCR, built on Kaggle) into the
Plesk box.

Reads the two files the Kaggle notebook saves:
  kirana_rag_index_gemma.npz    (vectors, 835 x 768)
  kirana_rag_chunks_gemma.json  (835 chunks: text, part, pdf_page)

and INSERTs them into l9huvwhjjmwprag_embeddings_kirana.

Run on the box, from the directory holding the two files:
  python3 import_kirana_to_box.py

DB credentials: read from wp-config.php in the WordPress root by default
(same trick as the Sanatana/Vemana imports).
Override with env vars DB_HOST / DB_NAME / DB_USER / DB_PASSWORD.

Idempotent: UNIQUE KEY (part, pdf_page, chunk_index) + INSERT IGNORE, so a
re-run skips rows that are already there. Run it clear of the 8:00-8:10 PM
backup window; it takes seconds for 835 rows.

Requires: numpy, mysql-connector-python
  (both already on the box — the Sanatana import used them Nov 18)
"""
import json
import os
import re
import sys

import numpy as np

TABLE = "l9huvwhjjmwprag_embeddings_kirana"
MODEL = "google/embeddinggemma-2"
WP_ROOT = "/var/www/vhosts/socialnews.xyz/httpdocs/specpals.com/clickandbuilds/SocialNewsXYZ"

# One row per chunk. Page numbers restart in each part (every part starts at
# PDF p. 3), so (part, pdf_page) is the page key and chunk_index orders the
# chunks within a page. The HNSW index is deliberately NOT here — it goes on
# AFTER the load (see the reminder printed at the end).
TABLE_DDL = f"""CREATE TABLE IF NOT EXISTS {TABLE} (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  part TINYINT NOT NULL,
  pdf_page INT NOT NULL,
  chunk_index INT NOT NULL,
  chunk_text MEDIUMTEXT NOT NULL,
  embedding VECTOR(768) NOT NULL,
  dimensions INT NOT NULL DEFAULT 768,
  model VARCHAR(64) NOT NULL DEFAULT 'google/embeddinggemma-2',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_part_page_chunk (part, pdf_page, chunk_index)
) ENGINE=InnoDB"""


def wp_config_value(key):
    with open(os.path.join(WP_ROOT, "wp-config.php")) as f:
        for line in f:
            m = re.search(rf"define\(\s*'{key}'\s*,\s*'([^']+)'", line)
            if m:
                return m.group(1)
    raise RuntimeError(f"{key} not found in wp-config.php")


def db_params():
    return {
        "host": os.environ.get("DB_HOST", "127.0.0.1"),
        "database": os.environ.get("DB_NAME") or wp_config_value("DB_NAME"),
        "user": os.environ.get("DB_USER") or wp_config_value("DB_USER"),
        "password": os.environ.get("DB_PASSWORD") or wp_config_value("DB_PASSWORD"),
    }


def main():
    here = os.path.dirname(os.path.abspath(__file__))
    npz_path = os.path.join(here, "kirana_rag_index_gemma.npz")
    json_path = os.path.join(here, "kirana_rag_chunks_gemma.json")
    for p in (npz_path, json_path):
        if not os.path.exists(p):
            print(f"FAIL: missing {p} — copy the two index files here first")
            sys.exit(1)

    vectors = np.load(npz_path)["vectors"]
    chunks = json.load(open(json_path))
    assert vectors.shape[0] == len(chunks), "vector/chunk count mismatch"
    assert vectors.shape[1] == 768, f"expected 768 dims, got {vectors.shape[1]}"
    print(f"INFO: {len(chunks)} chunks, {vectors.shape[1]} dims, model {MODEL}")

    try:
        import mysql.connector
    except ImportError:
        print("FAIL: mysql-connector-python is not installed. Run:")
        print("  python3 -m pip install mysql-connector-python")
        print("then re-run this script.")
        sys.exit(1)

    conn = mysql.connector.connect(**db_params())
    cur = conn.cursor()
    cur.execute(TABLE_DDL)
    conn.commit()
    print(f"INFO: table {TABLE} ready")

    cur.execute(f"SELECT COUNT(*) FROM {TABLE}")
    before = cur.fetchone()[0]
    print(f"INFO: rows already in {TABLE}: {before}")

    # chunk_index: running count within each (part, pdf_page).
    counters = {}
    rows = []
    for vec, c in zip(vectors, chunks):
        key = (c["part"], c["pdf_page"])
        idx = counters.get(key, 0)
        counters[key] = idx + 1
        vec_text = "[" + ",".join(f"{v:.6f}" for v in vec) + "]"
        rows.append((c["part"], c["pdf_page"], idx, c["text"], vec_text, 768, MODEL))

    cur.executemany(
        f"INSERT IGNORE INTO {TABLE} "
        "(part, pdf_page, chunk_index, chunk_text, embedding, dimensions, model) "
        "VALUES (%s, %s, %s, %s, VEC_FromText(%s), %s, %s)",
        rows,
    )
    conn.commit()

    cur.execute(f"SELECT COUNT(*) FROM {TABLE}")
    after = cur.fetchone()[0]
    print(f"PASS: inserted {after - before} new rows, {after} total in {TABLE}")
    print("NEXT: add the vector index now that the load is done:")
    print(f"  ALTER TABLE {TABLE} ADD VECTOR INDEX idx_kirana_vec (embedding) DISTANCE=cosine;")

    # Smoke test: nearest neighbours for the four-padas question, embedded by
    # the box gemma service (same model as the build, so the spaces match).
    # Contract: POST /embed {"texts": [...], "task": "query"|"document"} ->
    # {"vectors": [[...]]}; the service applies the prompt itself.
    try:
        import requests

        r = requests.post(
            "http://127.0.0.1:8797/embed",
            json={"texts": ["What are the four padas of the Agama?"], "task": "query"},
            timeout=30,
        )
        r.raise_for_status()
        qvec = r.json()["vectors"][0]
        q_text = "[" + ",".join(f"{v:.6f}" for v in qvec) + "]"
        cur.execute(
            f"SELECT part, pdf_page, VEC_DISTANCE_COSINE(embedding, VEC_FromText(%s)) AS dist "
            f"FROM {TABLE} ORDER BY dist ASC LIMIT 3",
            (q_text,),
        )
        print("INFO: smoke test — nearest chunks for the four-padas question:")
        for part, pdf_page, dist in cur.fetchall():
            print(f"  Part {part}, PDF p.{pdf_page}  cosine distance {dist:.4f}")
        print("INFO: expect Part 4, PDF p.213 at the top (the closing page).")
    except Exception as e:  # noqa: BLE001 — smoke test only, import already done
        print(f"INFO: smoke test skipped ({e})")

    cur.close()
    conn.close()


if __name__ == "__main__":
    main()

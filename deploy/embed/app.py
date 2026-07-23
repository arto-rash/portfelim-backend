"""Tiny embedding sidecar for Portfelim curriculum retrieval.

Serves LocalDoc/LocRet-small (Apache-2.0), the strongest small general-purpose
Azerbaijani retrieval encoder (384-dim, based on multilingual-e5-small). The
backend calls POST /embed to turn a teacher's topic ("query") and the textbook
chapters ("document") into vectors, then ranks chapters by cosine similarity in
Postgres/pgvector. E5 models need "query:"/"passage:" prefixes — applied here.
"""

import os
from typing import List

from fastapi import FastAPI
from pydantic import BaseModel
from sentence_transformers import SentenceTransformer
from symspellpy import SymSpell

MODEL_ID = os.environ.get("EMBED_MODEL", "LocalDoc/LocRet-small")

model = SentenceTransformer(MODEL_ID, device="cpu")

# Azerbaijani spell correction (SymSpell-Azerbaijani, MIT — 80k-word frequency
# dictionary). Used to clean up teacher-typed topics before retrieval.
DICT_PATH = os.environ.get("SPELL_DICT", "frequency_dictionary_az_80k.txt")
sym_spell = SymSpell(max_dictionary_edit_distance=2, prefix_length=7)
_spell_ready = sym_spell.load_dictionary(DICT_PATH, term_index=0, count_index=1, encoding="utf-8")

app = FastAPI(title="portfelim-embed")


class EmbedRequest(BaseModel):
    texts: List[str]
    kind: str = "query"  # "query" (short teacher topic) | "document" (chapter text)


class SpellRequest(BaseModel):
    texts: List[str]


def _prefix(text: str, kind: str) -> str:
    # E5 convention: queries and passages carry different prefixes.
    return ("query: " if kind == "query" else "passage: ") + text


@app.get("/health")
def health() -> dict:
    return {
        "status": "ok",
        "model": MODEL_ID,
        "dim": model.get_sentence_embedding_dimension(),
        "spell": _spell_ready,
    }


@app.post("/spell")
def spell(req: SpellRequest) -> dict:
    """Best-effort Azerbaijani spelling/diacritic correction of short strings."""
    out = []
    for text in req.texts:
        text = (text or "").strip()
        if not text or not _spell_ready:
            out.append(text)
            continue
        # Sentence-level compound correction; keep the original if nothing better.
        suggestions = sym_spell.lookup_compound(text, max_edit_distance=2, transfer_casing=True)
        out.append(suggestions[0].term if suggestions else text)
    return {"corrected": out}


@app.post("/embed")
def embed(req: EmbedRequest) -> dict:
    if not req.texts:
        return {"embeddings": []}

    inputs = [_prefix(t or "", req.kind) for t in req.texts]
    vectors = model.encode(
        inputs,
        normalize_embeddings=True,  # cosine == dot product; matches pgvector <=>
        batch_size=16,
        convert_to_numpy=True,
    )
    return {"embeddings": [v.tolist() for v in vectors]}

"""Tiny embedding sidecar for Portfelim curriculum retrieval.

Serves LocalDoc/LocRet-small (Apache-2.0), the strongest small general-purpose
Azerbaijani retrieval encoder (384-dim, based on multilingual-e5-small). The
backend calls POST /embed to turn a teacher's topic ("query") and the textbook
chapters ("document") into vectors, then ranks chapters by cosine similarity in
Postgres/pgvector. E5 models need "query:"/"passage:" prefixes — applied here.
"""

import os
import re
from typing import List

from fastapi import FastAPI
from pydantic import BaseModel
from sentence_transformers import SentenceTransformer

MODEL_ID = os.environ.get("EMBED_MODEL", "LocalDoc/LocRet-small")

model = SentenceTransformer(MODEL_ID, device="cpu")

# Azerbaijani diacritic restoration. The dominant real error in typed topics is
# ASCII-ization (ə→e, ç→c, ğ→g, ı→i, ö→o, ş→s, ü→u), so instead of general
# frequency-based spell correction (which turns "nedir" into the commoner "edir")
# we ONLY restore diacritics: fold both the input and every dictionary word
# (SymSpell-Azerbaijani, MIT — 80k words) to ASCII and map an unknown token to the
# highest-frequency real word sharing its folded form. This never changes letters,
# so proper nouns and scientific terms are safe. "nedir"→"nədir", "kok"→"kök".
DICT_PATH = os.environ.get("SPELL_DICT", "frequency_dictionary_az_80k.txt")

_FOLD = str.maketrans({
    "ə": "e", "ç": "c", "ğ": "g", "ı": "i", "ö": "o", "ş": "s", "ü": "u",
    "Ə": "e", "Ç": "c", "Ğ": "g", "I": "i", "İ": "i", "Ö": "o", "Ş": "s", "Ü": "u",
})


def _fold(word: str) -> str:
    return word.translate(_FOLD).lower()


_known: set[str] = set()
_foldmap: dict[str, str] = {}  # folded form -> highest-frequency real word
_best: dict[str, int] = {}

try:
    with open(DICT_PATH, encoding="utf-8") as fh:
        for line in fh:
            parts = line.split()
            if len(parts) < 2 or not parts[1].isdigit():
                continue
            word, count = parts[0], int(parts[1])
            _known.add(word)
            folded = _fold(word)
            if folded not in _best or count > _best[folded]:
                _best[folded] = count
                _foldmap[folded] = word
    _spell_ready = len(_known) > 0
except OSError:
    _spell_ready = False

_WORD = re.compile(r"\w+|\W+", re.UNICODE)


def _correct_text(text: str) -> str:
    if not _spell_ready or not text:
        return text

    out = []
    for tok in _WORD.findall(text):
        if len(tok) < 3 or not tok[:1].isalpha():
            out.append(tok)
            continue
        if tok.lower() in _known:  # already a valid word — leave as typed
            out.append(tok)
            continue
        out.append(_foldmap.get(_fold(tok), tok))  # restore diacritics if we can

    return "".join(out)


app = FastAPI(title="portfelim-embed")


class EmbedRequest(BaseModel):
    texts: List[str]
    kind: str = "query"  # "query" (short teacher topic) | "document" (chapter text)


class SpellRequest(BaseModel):
    texts: List[str]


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
    """Best-effort, conservative Azerbaijani diacritic/spelling correction."""
    return {"corrected": [_correct_text((t or "").strip()) for t in req.texts]}


@app.post("/embed")
def embed(req: EmbedRequest) -> dict:
    if not req.texts:
        return {"embeddings": []}

    # The model declares its own E5 prompts ("query: " / "passage: "); let
    # sentence-transformers apply the right one so we never double-prefix.
    prompt_name = "query" if req.kind == "query" else "document"
    vectors = model.encode(
        [t or "" for t in req.texts],
        prompt_name=prompt_name,
        normalize_embeddings=True,  # cosine == dot product; matches pgvector <=>
        batch_size=16,
        convert_to_numpy=True,
    )
    return {"embeddings": [v.tolist() for v in vectors]}

# LocRet-small embedding sidecar. Kept deliberately small: CPU-only torch and the
# model weights baked into the image so the first request doesn't hit the network.
FROM python:3.11-slim

WORKDIR /app

ENV HF_HOME=/app/.hf \
    OMP_NUM_THREADS=2 \
    TOKENIZERS_PARALLELISM=false \
    PYTHONUNBUFFERED=1

# CPU-only torch first (the heaviest dep) from PyTorch's CPU wheel index.
RUN pip install --no-cache-dir torch==2.8.0 --index-url https://download.pytorch.org/whl/cpu

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt

# Pre-download the model into the image so startup is instant and offline-safe.
# Kept above the app/dict COPYs so editing them doesn't re-trigger the download.
ARG EMBED_MODEL=LocalDoc/LocRet-small
ENV EMBED_MODEL=${EMBED_MODEL}
RUN python -c "from sentence_transformers import SentenceTransformer; SentenceTransformer('${EMBED_MODEL}', device='cpu')"

COPY app.py .
COPY frequency_dictionary_az_80k.txt .

EXPOSE 8000

CMD ["uvicorn", "app:app", "--host", "0.0.0.0", "--port", "8000", "--workers", "1"]

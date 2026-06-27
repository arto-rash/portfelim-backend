#!/usr/bin/env bash
# Dev server with upload limits raised so teachers can upload phone-sized photos & PDFs.
exec php \
  -d upload_max_filesize=25M \
  -d post_max_size=30M \
  -d memory_limit=512M \
  artisan serve --port=8000

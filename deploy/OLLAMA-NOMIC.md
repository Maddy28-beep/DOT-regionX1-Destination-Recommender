# Server-local Nomic embeddings

Installed on the production DigitalOcean host on 2026-11-30. Ollama runs `nomic-embed-text` locally; no external embedding API token or running laptop is required. This is pretrained inference, not model training.

## What uses it

`DestinationEmbeddingService` embeds destination descriptions, category tags and amenities with the `search_document:` prefix. `InterestEmbeddingService` embeds the eight visitor interests with `search_query:`. The application stores normalized vectors in PostgreSQL. Interest matching, similar-place suggestions and `ThemeDayGrouper` use these stored vectors with cosine similarity. Ordinary trip requests do not need to call Ollama.

Ollama being available does not itself rebuild edited catalogue text: run the incremental refresh after catalogue changes. This installation does not change the separate optional Groq itinerary adviser, Apriori transactions, visitor statistics or survey records.

## Installed versions and service

- Ollama `0.40.19`, official stable Linux amd64 installer.
- Model: `nomic-embed-text:latest`, 137M F16, 274,302,450 bytes, 768 dimensions, 2,048-token context.
- Model manifest digest: `0a109f422b47e3a30ba2b10eca18548e944e8a23073ee3f3e947efcf3c45e59f`.
- Unit: `/etc/systemd/system/ollama.service`, source [ollama-nomic.service](ollama-nomic.service).
- Dedicated `ollama` user; model storage under `/usr/share/ollama/.ollama`.
- Only `127.0.0.1:11434`; no public port, proxy route or firewall opening.
- Cloud disabled, one loaded model, one parallel request, queue capped at eight, idle unload after 30 seconds.
- One-vCPU / 961-MiB host with existing 2-GiB swap: 70% CPU quota, nice 10, 384-MiB memory pressure threshold, 512-MiB hard limit, 1-GiB swap ceiling. These limits protect the web service; large chat models are outside this configuration.
- `ReadWritePaths=/usr/share/ollama` allows the model store while `ProtectSystem=full` keeps other system paths read-only.

Existing Laravel configuration was already correct: `services.embeddings.url=http://localhost:11434`, model `nomic-embed-text`, request timeout 120 seconds. No `.env` secrets were changed.

## Reproduce on a new compatible Linux host

Read the official installer before executing it. Check RAM, disk and existing services first. These commands assume the same `/usr/local/bin` layout and root access:

```sh
curl -fsSL https://ollama.com/install.sh -o /tmp/ollama-install.sh
less /tmp/ollama-install.sh
OLLAMA_VERSION=0.40.19 sh /tmp/ollama-install.sh
# From a checkout containing this deploy directory:
install -m 644 deploy/ollama-nomic.service /etc/systemd/system/ollama.service
systemctl daemon-reload
systemctl enable --now ollama
systemctl restart ollama
ollama pull nomic-embed-text
ollama --version
ollama list
ss -ltnp 'sport = :11434'
```

Verify the downloaded model digest against the recorded digest before rebuilding production vectors. A changed model under the same tag requires deliberate validation; the app's text hash does not encode the model's manifest digest. Do not mix embeddings from different model versions.

## Verify and refresh

Run on the server, using the scripts from this commit:

```sh
php deploy/check-server-nomic.php /var/www/exploredvo
sudo php deploy/refresh-server-embeddings.php /var/www/exploredvo
cd /var/www/exploredvo
sudo -u www-data php artisan embeddings:diagnose --json
systemctl show ollama -p MemoryCurrent -p MemoryPeak -p MemorySwapCurrent -p NRestarts
systemctl is-enabled ollama
systemctl is-active ollama php8.3-fpm postgresql
journalctl -u ollama -n 30 --no-pager
```

The smoke check uses the real Laravel service, checks finite unit-length 768-dimensional vectors, and verifies that a beach query ranks a beach above a museum. It does not store test data.

It also exercises interest matching and two-day theme grouping against stored catalogue vectors, checking that grouping preserves every selected stop and does not reduce theme similarity.

The refresh script takes a private backup of both embedding tables and the current JSON under `/var/backups/exploredvo/nomic-<UTC timestamp>/`. A host lock prevents overlapping runs. It rebuilds missing/changed destination and interest vectors using the existing application batch size of eight. Both table updates share one transaction; invalid vectors or model errors roll the changes back. After commit it atomically replaces the server JSON export. If that final file operation fails, the DB remains refreshed and the previous JSON remains backed up; re-export it before importing any packaged vectors.

Normal code deployments leave database vectors intact. **Do not use `-RefreshEmbeddings` with an old packaged JSON**, because that imports older vectors over the server-built rows. The server export can be copied back into a separately reviewed catalogue-data update when needed.

## Stop or recover

`systemctl disable --now ollama` stops inference and disables startup, without deleting models or stored database vectors. Trip similarity continues to use existing vectors. Restart with `systemctl enable --now ollama`.

The original installer-generated unit is backed up at `/var/backups/exploredvo/ollama-install-20261130/ollama.service.original`. Restore a unit only after reviewing its binding and resource settings. Never delete the existing database vectors to troubleshoot a model startup failure. Use the timestamped `rows.json` and JSON export backups for a deliberate embedding-only restoration if necessary.

Official references: [Linux installation](https://docs.ollama.com/linux), [configuration and local operation](https://docs.ollama.com/faq), [Nomic model](https://ollama.com/library/nomic-embed-text).

## Deployment verification, 2026-11-30

- Backup before the first build: `/var/backups/exploredvo/nomic-20261130T135946Z/`.
- First build: 198 destination vectors generated, 26 unchanged, total 224; all eight interest vectors already current.
- Second build: zero writes to embedding rows, all 224 destination and eight interest vectors unchanged.
- Diagnostics: healthy; all 116 plannable destinations covered (100%); no missing, stale or invalid vectors. Three previously known near-identical branch records remain informational diagnostics.
- Live Laravel model check: beach query similarity 0.8404 for beach content, 0.5078 for museum content; valid normalized 768-dimensional output.
- Stored interest matching and two-day theme grouping passed without creating any itinerary or visitor record.
- Ollama peak cgroup memory about 385 MiB, below its 512-MiB ceiling; some existing swap used during the build, no service restarts.
- After the 30-second idle window, `/api/ps` returned an empty model list, confirming automatic model unload; service remains enabled for boot.
- Home, planner, destinations and dining pages returned HTTP 200 after the refresh; PHP-FPM and PostgreSQL stayed active.

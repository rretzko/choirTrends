# Vapor → Laravel Cloud Migration Inventory

Inventory taken 2026-12-08. Migration is planned for **after June 2027** (quiet season — not during concert season).
Re-run the grep below before starting; line numbers will have drifted.

```bash
grep -rniE "vapor|signed-storage|lambda|cloudfront|sqs|short_open_tag|disk\('s3'\)" \
  app bootstrap/app.php config resources routes tests .github composer.json package.json
```

## Current Vapor setup (`vapor.yml`)

| Setting | Production | Staging |
|---|---|---|
| Domain | choirtrends.com | (vapor URL) |
| HTTP memory / timeout | 512MB / 30s | 512MB / default |
| CLI memory / timeout | 1024MB / 900s | 512MB / 900s |
| Queue | `default` (SQS), 2048MB, 900s | `choirTrends-staging` (SQS), 1024MB, 900s |
| Scheduler | on | — |
| Database | `mfr-prod` (Vapor RDS — **check if shared with other MFR apps**) | `mfr-staging` |
| Storage bucket | (Vapor default) | `choirtrends` |
| Deploy hook | — | `migrate:fresh --seed --force` |
| Cache | DynamoDB (`vapor_cache`) per 2026-01-29 debug notes | — |

Build steps (`composer install --no-dev …`, `event:cache`, `npm ci && npm run build`, strip tests/docs from vendor) map directly to Cloud build commands.

## 1. Must change — Vapor direct-to-S3 program upload (largest code change)

Browser uploads the program file straight to S3 via `Vapor.store()` (signed URL from `/vapor/signed-storage-url`), then submits the S3 key. Cloud has no signed-storage-url endpoint; storage is Cloudflare R2 (S3-compatible).

| File | What |
|---|---|
| `resources/js/app.js:1-3` | `import Vapor from 'laravel-vapor'; window.Vapor = Vapor;` |
| `resources/views/add-program.blade.php` ~47-49, ~117-205 | hidden `vapor_file_key/name/type` inputs + `Vapor.store()` upload script, gated by `config('filesystems.default') === 's3'` |
| `resources/views/founder/add-program.blade.php` ~32-34, ~126-190 | same, founder version |
| `app/Http/Controllers/AddProgramController.php` ~62-104 | handles `vapor_file_key`: exists → copy to permanent path → delete tmp |
| `app/Http/Controllers/FounderAddProgramController.php` ~66-87 | same, founder version |
| `app/Http/Requests/StoreProgramRequest.php` ~28-34, 67 | `vapor_file_*` rules + `required_without_all` cross-references |
| `app/Providers/AppServiceProvider.php` ~31-34 | `Gate::define('uploadFiles', …)` — required only by Vapor's signed URL endpoint |
| `config/vapor.php` | `middleware => ['web','auth']` for signed-storage-url, `redirect_to_root`, `redirect_robots_txt => false` |
| `tests/Feature/ProgramUploadTest.php` ~206-225 | "user can submit via vapor file key" |

**Options:** (a) plain multipart upload (simplest; check Cloud request size limit vs. largest PDFs), (b) own presigned-R2-URL endpoint keeping the "upload key" flow (rename `vapor_file_*` → `upload_file_*`), (c) Livewire `WithFileUploads` with an S3/R2 temporary disk.

## 2. Must change — Livewire temporary uploads (video up to 500MB)

On Vapor, Livewire auto-detects the runtime and sends temporary uploads directly to S3. On Cloud that auto-detection is gone.

- `config/livewire.php:131-134` — `temporary_file_upload.disk` = `env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK')`, max **512000 KB (500MB)** for videos.
- Components using `WithFileUploads`: `app/Livewire/Programs/SongMediaManager.php` (video/sheet music), `app/Livewire/Programs/Edit.php`, `app/Livewire/Feedback/Index.php`.
- Set `LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK` to the R2/S3 disk on Cloud and confirm direct-to-bucket uploads still work; verify 500MB uploads aren't hitting the app server's request limit.

## 3. Must change — storage disk & existing files

- Existing prod files (program PDFs/images, sheet music, videos, feedback attachments) live in Vapor's S3 bucket. Either migrate to R2 or keep S3 as a configured disk (AWS credentials then become explicit env vars — Vapor injected them implicitly).
- `app/Http/Controllers/SheetMusicController.php:18-22` and `app/Http/Controllers/VideoController.php:89-93` — `temporaryUrl()` on default disk (R2 supports it; just verify).
- `resources/views/livewire/founder/issues.blade.php:152-154` — hard-coded `Storage::disk('s3')->url(...)`; switch to default disk or ensure an `s3` disk still exists.
- `app/Jobs/ProcessProgram.php:69-82` — downloads from storage to temp file; works on any disk, only the comment mentions Vapor.

## 4. Must change — deploy pipeline & dependencies

- `.github/workflows/vapor.yml` — installs `laravel/vapor-cli`, runs `vapor deploy staging` (dev push) / `vapor deploy production` (main push), secret `VAPOR_CHOIRTRENDS_TOKEN`. Replace with Cloud's Git-push deploys (or Cloud deploy hook). Keep the Flux Pro auth step — Cloud build needs `composer.fluxui.dev` credentials too.
- `composer.json:18` — remove `laravel/vapor-core` (also clears `VaporServiceProvider` from `bootstrap/cache`).
- `package.json:14` — remove `laravel-vapor`.
- `config/vapor.php` — delete.
- Staging deploy hook `migrate:fresh --seed --force` → Cloud deploy command for staging only.

## 5. Must configure — queues, scheduler, env

- Queue: SQS → Cloud managed queue (or database/Redis). Confirm worker can run **900s timeout at ~2GB** (`ProcessProgram` timeout 300s, `ini_set('memory_limit','768M')`; `ProcessRepertoireSearch` 300s; `EnrichCatalogFromRepertoireSearch` 60s).
- Keep staging and prod queues isolated (the 2026-08 SQS collision bug).
- Scheduler (`routes/console.php`): `quicktips:send` daily 08:00, `stats:send-weekly` Mon 07:30, `survey:send` daily 07:30, `programs:nudge-spring` daily 08:00 (all America/New_York) → enable Cloud scheduler.
- Cache: DynamoDB → Cloud KV/Redis or `database`. Check `CACHE_STORE` and `SESSION_DRIVER` in Vapor env.
- Copy all Vapor environment variables/secrets (ANTHROPIC_API_KEY, FOUNDER, mail, etc.) to Cloud.
- Custom domain + DNS cutover for choirtrends.com (Growth plan or higher required); keep `www` → root redirect behaviour (currently `config/vapor.php` `redirect_to_root`).

## 6. Optional cleanup — Vapor workarounds that become unnecessary

These keep working on Cloud; simplify only if desired.

| File | Workaround |
|---|---|
| `app/Http/Controllers/RobotsController.php` + `routes/web.php:52` | robots.txt served via route because Vapor redirects `public/` files to CDN. Keep — it also blocks crawling on staging. |
| `app/Http/Controllers/SitemapController.php:14` + `routes/web.php:54` | avoids `<?xml` in Blade due to Vapor `short_open_tag`. Harmless; keep. |
| `tests/Feature/SitemapAndIndexingTest.php:11, 135-136` | imports `Laravel\Vapor\…\RedirectStaticAssets` and asserts `config('vapor.redirect_robots_txt')` — **will break when vapor-core is removed**; delete/rewrite these. |
| `app/Http/Controllers/AddProgramController.php:32-35` | `PROCESSING_TIMEOUT_SECONDS = 360` comment refers to SQS/Lambda overhead; re-tune for Cloud. |
| `app/Jobs/ProcessProgram.php:53-54` | Lambda-headroom memory comment. |
| `config/queue.php:56-62` | SQS connection block — leave or remove. |
| `docs/vapor-upload-debugging-2026-01-29.md` | historical; Vapor-specific. |

## 7. Data migration

- `mfr-prod` RDS: determine whether other MFR apps share it. Options: move to Cloud MySQL (dump/restore with a maintenance window) or keep RDS and connect from Cloud (residual AWS cost, cross-network latency).
- Note the legacy tables with user_id FK collisions — include them in any dump.

## Suggested order

1. Baseline: last 3 months of AWS + Vapor bills.
2. Stand up **staging** on Cloud first (staging reseeds, no data risk).
3. Replace the upload paths (§1, §2) behind tests; remove vapor-core/laravel-vapor; fix `SitemapAndIndexingTest`.
4. Decide DB + file storage strategy (§3, §7).
5. Production cutover in summer; keep Vapor live until DNS has propagated and queues/scheduler verified.

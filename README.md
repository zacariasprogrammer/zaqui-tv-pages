# ZaquiTV Web v1.5.2-php on EthioDeploy

Whole app (frontend + backend), PHP + MySQL, served by nginx + PHP-FPM
through the Dockerfile in this folder.

## Files

- `index.html` — the frontend (2026-11-17 build, ZaquiBlock guard built in).
- `zaquitv-api.php` — backend v1.5.2 (build md5 d8949d71, dualcoral.top).
- `admin.html` — the Requests & Users admin page (served at `/admin`).
- `zaquiblock-admin.html` — the blocklist admin page.
- `manifest.json`, `sw.js`, `icon-180.png`, `icon-192.png`,
  `icon-512.png`, `icon-512-maskable.png` — the PWA kit (install prompt,
  network-only service worker, caches nothing).
- `zaquitv.sql` — tables (users, sessions, movies, sources, favorites,
  account_requests).
- `zaquiblock-import.sql` — the 3,599 blocked ad hosts.
- `Dockerfile`, `nginx.conf`, `start.sh` — nginx rewrites `/api/*` to
  `zaquitv-api.php` and `/admin` to `admin.html`, the job `.htaccess`
  did on InfinityFree. The Dockerfile copies web files only, so the
  .sql files, README and build files are never served from the site.

## Verified against the live files (2026-11-27)

Zacarias exported the live htdocs and the package was checked against
them file by file:

- `index.html`: live matches this copy exactly except the two lines
  changed for same-origin (`API_BASE` and the adblock fetch). No live
  feature is missing here.
- `zaquitv-api.php`: every route in the live backend is in this copy
  too (route lists compared, identical), including all admin routes
  (`admin/requests`, `admin/users`, approve/reject, delete user,
  `admin/movies`, `admin/blocklist`). The live file itself is NOT in
  this package — this copy reads all secrets from env vars instead.
- **ZaquiBlock admin difference, kept on purpose:** the live
  `zaquiblock-admin.html` still cuts a pasted host down to its main
  domain before sending it. This package keeps the exact-host version
  from his 2026-11-16 rule (block the exact host pasted, no forced
  main-domain reduction) — the backend stores the exact host it is
  sent, so exact-host works end to end here. The live InfinityFree
  page was never updated with that fix; if he wants it there too,
  that is a separate upload to InfinityFree, not this deploy.

## What changed vs the InfinityFree files

- **Config reads `DATABASE_URL`** (injected by the MySQL addon).
  `TMDB_API_KEY` and `ADMIN_TOKEN` come from env vars. The `PASTE-*`
  values are placeholders only — no real keys in this file.
- **Portal blacklist off** (`PORTAL_DB_NAME` empty = fail open, by design).
- **`API_BASE` is now `""`** (same-origin — backend lives at this same
  address). The ZaquiBlock guard's adblock fetch and the admin page are
  same-origin too. CORS headers were already in the backend.

## EthioDeploy setup

1. Create an empty repo (private is fine) and have the files pushed in.
2. EthioDeploy → New Project → pick the repo. It builds the Dockerfile.
3. Add the **MySQL** addon (512 MB free). `DATABASE_URL` is injected.
4. Env vars: `TMDB_API_KEY` = your TMDB key, `ADMIN_TOKEN` = your admin
   token. (Values are in your live setup — set them in the dashboard,
   never in chat or the repo.) Leave `PORTAL_DB_NAME` empty.
5. Database tab → SQL editor → run `zaquitv.sql`, then
   `zaquiblock-import.sql`.
6. Deploy. Live at `https://<your-slug>.ethiodeploy.app`.

## Copy the users (InfinityFree is back as of 2026-11-27 ~10:12 AM)

In phpMyAdmin (InfinityFree), export from the ZaquiTV DB:
`users` + `sessions` — then import that SQL in the EthioDeploy Database
tab. Passwords are hashed, they carry over as-is. The ad hosts come from
`zaquiblock-import.sql` (step 5 above), not from the export.

## Notes

- **The Dockerfile is UNTESTED.** It was written from the platform docs,
  never deployed. If the build fails, send the log and I'll fix it.
- **Free plan sleeps after 30 min idle.** First visitor after a quiet
  spell waits a few seconds while it wakes.
- **VidFast proxy wall, still there:** the `/api/proxy` route fetches
  upstream from the server, and VidFast `/vd/` tokens are IP-locked to
  your home IP — so the proxy will still 403 on EthioDeploy's IP, same
  as it did from InfinityFree. No code fix; the ffmpeg-on-your-PC route
  is still the workaround.
- **Pages frontend copy:** set `API_BASE` in `index.html` to the
  EthioDeploy URL instead of `""`.

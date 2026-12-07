# sane_php_frontend

This is a SANE frontend using the `scanimage` shell utility. SANE PHP Frontend is a web user interface.

**Current stack:** PHP 8.5, Symfony 7.4 LTS, Twig, Stimulus, Bootstrap 5, Imagick (Docker), Redis cache in production.

The UI lists scanners, scans once at a chosen resolution, shows a preview, then lets you download JPEG, PNG, TIFF, or PDF. Cyrillic file names are supported.

The stored scan is a lossless PNG (`var/scans/{id}/canonical.png`, removed after 15 minutes). `scanimage --format=png` writes it. The preview is a JPEG thumbnail. A PNG download is that file unchanged. TIFF (LZW) and PDF (Flate) are converted from it, and JPEG is encoded once at quality 85 when that format is requested. PNG stays small enough for the 15-minute store and is readable by the GD fallback when Imagick is absent.

## Deploy

1. Create `compose.yaml` from `compose.yaml.dist`.
   Edit ports for the _php_ service if needed (you may want to place this app behind a proxy).
2. Set a real `APP_SECRET` in `compose.yaml` (see [Environment variables](#environment-variables)).
3. Create `etc/apache2/docker-backend.conf` from `etc/apache2/docker-backend.conf.dist`.
   Edit _ServerAlias_ and _ServerAdmin_. Compose bind-mounts this file into the container.
4. Create `etc/sane.d/net.conf` from `etc/sane.d/net.conf.dist`.
   Edit saned hosts to addresses where your SANE backend is placed.
   For further information on SANE over network see https://wiki.debian.org/SaneOverNetwork#socket
5. `docker compose pull && docker compose up -d`

The production image is environment-independent: it does not bake in secrets, Redis URLs, scanner hosts, or a site vhost. GitHub Actions publishes it to [`ghcr.io/anpoltanov/sane_php_frontend:latest`](https://github.com/anpoltanov/sane_php_frontend/pkgs/container/sane_php_frontend) on each push to `master` (that tag only). Compose pulls that image; it does not build locally. Set config at deploy via Compose `environment:` and the bind-mounts above.

Compose persists Apache logs in `sane_php_frontend-php_var_log` (`var/log` only). Do not mount all of `/var/www/html/var`: that overlays the image’s dumped prod container and can 500 after an upgrade (for example `ControllerListener` from the removed Sensio FrameworkExtraBundle). Copy the volume from `compose.yaml.dist`. If you still have the old `php_var` volume, remove it with `docker volume rm sane_php_frontend-php_var`.

### Environment variables

Symfony loads committed `.env*` files only as fallbacks. **Real** variables from Compose `environment:`, systemd, or the shell always win.

| File / source | Purpose |
|---------------|---------|
| `.env` | Local CLI defaults (`composer`, `phpunit`, `php -S`). `APP_ENV=dev`. Not used as-is in the production image. |
| `.env.prod` | Production defaults copied over `.env` in the image (`APP_ENV=prod`, placeholder `APP_SECRET` only). |
| `compose.yaml` `environment:` | What you set at deploy. Overrides everything in the image. |
| `.env.local` | Uncommitted local overrides. Do not copy secrets into the image. |

The production image sets `APP_ENV=prod` and `APP_DEBUG=0`, and ships a **placeholder** `APP_SECRET`. You must replace that secret at deploy. `REDIS_URL` is not stored in the image.

| Variable | Required at deploy | Default | Notes |
|----------|--------------------|---------|--------|
| `APP_ENV` | No | `prod` in the prod image and Compose; `dev` in `.env` for local CLI | Do not run the public container as `dev`. |
| `APP_DEBUG` | No | `0` in prod | Keep `0` in production. |
| `APP_SECRET` | **Yes** | `ThisTokenIsNotSoSecretChangeIt` | Used for CSRF and session signing. Generate with `openssl rand -hex 32` and put it in `compose.yaml`. |
| `REDIS_URL` | **Yes** in prod | `redis://sane_php_frontend-redis` in Compose | Must match the Redis hostname. Not baked into the image. |
| `TZ` | No | `Europe/Moscow` in Compose | Container timezone. |
| `SCAN_MOCK` | No | `0` | Set to `1` in `.env.local` to copy `tests/fixtures/sample.png` instead of calling `scanimage`. `.env.test` already does this. |

Do not commit a real `APP_SECRET`. `compose.yaml` is gitignored after you copy it from the dist file.

## Development

PHP 8.5 and Composer 2 are required on the host for CLI tests:

```bash
composer install
npm ci && npm run build
vendor/bin/phpunit
```

Set `SCAN_MOCK=1` in `.env.local` to use a fixture image instead of a physical scanner.

Local PHP server (serves Encore assets from `public/build`):

```bash
php -S 127.0.0.1:8000 -t public public/router.php
```

To run the stack in Docker instead of pulling GHCR, copy `compose.override.yaml.dist` to `compose.override.yaml` (gitignored) and use `docker compose up --build`. The override builds the `dev` target locally.

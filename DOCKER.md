# Docker (production, self-hosted)

Local development is unchanged (`composer run dev`, SQLite). Everything below is for the production stack in `docker-compose.yml`.

## Architecture

```mermaid
flowchart LR
    visitor[Visitor] --> cfEdge[Cloudflare edge]
    cfEdge --> cloudflared["cloudflared (athlete-api)"]
    subgraph edgeNet [Docker network edge]
        cloudflared --> api["laravel-api:80"]
    end
    subgraph internalNet [Docker network internal]
        api --> mysql["mysql:3306"]
    end
```

- `Dockerfile.prod` has three stages: Composer (`--no-dev --optimize-autoloader`, from `composer.lock`), a Node stage for the Vite build (the `/` welcome view uses `@vite`), and a runtime stage on `php:8.5-fpm-alpine`.
  - The runtime runs nginx and PHP-FPM in one container on port 80, as the non-root `www-data` user.
  - No `.env` or secrets are copied into the image.
- `docker-compose.yml` (project name `athlete-api-prod`) is standalone. It does not depend on `athlete-workout`.
  - `laravel-api`: joins `edge` and `internal`, publishes no ports, and waits for MySQL to be healthy.
  - `cloudflared`: this project's own Cloudflare Tunnel connector. It joins only `edge`, publishes no ports, and gets its token from `.env.tunnel`.
  - `mysql`: `mysql:8.4`, joins only `internal`, publishes no ports, data in the named volume `mysql-data`.
  - `laravel-storage` volume: mounted at `storage/app`, so future uploads survive rebuilds.
- The tunnel is outbound only. `cloudflared` connects to Cloudflare, so no router port forwarding is needed.
- `laravel-api` is reachable only through the tunnel and from containers on `edge`. MySQL is reachable only from `laravel-api`.
- No Docker socket is mounted.
- On start, the entrypoint runs `config:cache`, `event:cache` and `view:cache`. It exits with a clear message if `APP_KEY` is empty. `route:cache` is skipped because `routes/web.php` uses a closure.
- Queue, cache and sessions use the `database` driver. There is no Redis, queue worker or scheduler container because nothing dispatches jobs or defines scheduled tasks. Add one when that changes.

## Env files

```bash
cp .env.production.example .env.production
cp .env.tunnel.example .env.tunnel
php artisan key:generate --show   # paste the output into APP_KEY
```

Fill in `.env.production` (git-ignored, never copied into the image):

| Key | Value |
| --- | --- |
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` | `https://api.<my-domain>` |
| `APP_KEY` | output of `key:generate --show` |
| `LOG_CHANNEL` | `stderr` (so `docker compose logs` shows Laravel errors) |
| `DB_CONNECTION` / `DB_HOST` / `DB_PORT` | `mysql` / `mysql` / `3306` (the service name, never `localhost`) |
| `DB_DATABASE` / `DB_USERNAME` / `DB_PASSWORD` | your choice. `DB_USERNAME` must not be `root`. |
| `MYSQL_DATABASE` / `MYSQL_USER` / `MYSQL_PASSWORD` | must equal the three `DB_*` values above |
| `MYSQL_ROOT_PASSWORD` | strong password |
| `SESSION_DRIVER` / `QUEUE_CONNECTION` / `CACHE_STORE` | `database` |
| `CORS_ALLOWED_ORIGINS` | comma-separated, e.g. `https://app.<my-domain>,https://demo.<my-domain>` |

Fill in `.env.tunnel` (git-ignored). It holds only the tunnel token, so `cloudflared` never sees the app secrets:

| Key | Value |
| --- | --- |
| `TUNNEL_TOKEN` | token of the **athlete-api** tunnel (see below) |

Notes:
- The MySQL variables only take effect the first time the `mysql-data` volume is created. Changing the passwords later does not change the existing database users.
- The `mysql` container also receives the other keys in `.env.production` (including `APP_KEY`) as environment variables. It ignores them.
- The `cors.allowed_origins` default (used when `CORS_ALLOWED_ORIGINS` is unset) is `http://localhost:3000,http://127.0.0.1:3000`, for local Nuxt development.

## Cloudflare Tunnel (athlete-api)

This project has its own tunnel, separate from `athlete-workout`. Create it in the Zero Trust dashboard:

1. Go to **Networks → Connectors → Cloudflare Tunnels → Create a tunnel**.
2. Select **Cloudflared**, name it (for example `athlete-api`), and save.
3. Under **Choose your environment**, select **Docker**.
4. Copy the token (the long string after `--token`). Do not run the command shown; Compose runs it.
5. Paste it into `TUNNEL_TOKEN` in `.env.tunnel`.
6. Add the public hostname on **this** tunnel:

| Hostname | Service |
| --- | --- |
| `api.<my-domain>` | `http://laravel-api:80` |

If `api.<my-domain>` was previously added to the `athlete-workout` tunnel, remove it there first. Two tunnels with the same hostname causes unpredictable routing.

`bootstrap/app.php` trusts the proxy headers (`trustProxies(at: '*')`). That is safe here because the container publishes no ports, so only containers on `edge` can reach it.

## Commands

All commands are run from this folder. **Never use `down -v`: it deletes the database volume.**

```bash
# start / rebuild
docker compose up -d --build

# status (look for "healthy")
docker compose ps

# logs
docker compose logs -f laravel-api
docker compose logs -f cloudflared

# stop (keeps volumes)
docker compose down

# migrations (manual only, never automatic)
docker compose exec laravel-api php artisan migrate --force

# check the app from inside the stack
docker compose exec laravel-api wget -qO- http://127.0.0.1:80/up

# backup
docker compose exec mysql sh -c 'mysqldump -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' > backup.sql
```

Restore a backup (this overwrites data, so only run it when you mean to):

```bash
docker compose exec -T mysql sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < backup.sql
```

Do not run `migrate:fresh`, `db:wipe` or seeders against production.

### Local data

Local development uses **SQLite** (`database/database.sqlite`), so there is no `mysqldump` of local data. The MySQL database starts empty and `migrate --force` creates the tables. Moving SQLite rows into MySQL needs a separate one-off import. Don't do it without planning it first.

## Reboot behavior

All services use `restart: unless-stopped`, so they come back when the Docker daemon starts (`systemctl enable docker`). `laravel-api` waits for MySQL to be healthy. Data in `mysql-data` and `laravel-storage` survives reboots, `down` and rebuilds. A reboot does not run migrations.

Because the tunnel runs in this stack, the public API comes back as soon as this stack is up. `athlete-workout` is not needed.

## Troubleshooting

| Symptom | Likely cause and fix |
| --- | --- |
| Cloudflare error 1033 | The tunnel connector is offline. Check `docker compose ps` for `cloudflared`, then `docker compose logs cloudflared`. Look for `Registered tunnel connection`. If you see `Unauthorized` or `Invalid tunnel secret`, `TUNNEL_TOKEN` is wrong. |
| Cloudflare 502 | The tunnel is up but can't reach the app. Check that `laravel-api` is `healthy`, and that the service URL is `http://laravel-api:80`. |
| `cloudflared` restarts or exits | Read `logs cloudflared`. An empty `TUNNEL_TOKEN` is the most common cause. |
| Container restarts immediately | Read `logs laravel-api`. `APP_KEY is not set` means you need to set it in `.env.production`. |
| `env file .env.tunnel not found` | Run `cp .env.tunnel.example .env.tunnel` and fill in the token. |
| Browser CORS errors | The frontend origin is missing from `CORS_ALLOWED_ORIGINS` (exact scheme and host, no trailing slash). CORS only applies to `api/*` paths. Recreate the container after changing the env: `up -d`. |
| Wrong URLs or `http://` links | `APP_URL` is wrong in `.env.production`. Fix it and recreate the container (config is cached at start). |
| `Missing APP_KEY` / `No application encryption key` | `APP_KEY` is empty or malformed. Use `php artisan key:generate --show`. |
| `SQLSTATE[HY000] [2002] Connection refused` | `DB_HOST` is not `mysql`, or MySQL isn't healthy yet (`ps`). |
| `SQLSTATE[HY000] [1045] Access denied` | `DB_*` and `MYSQL_*` don't match, or the passwords were changed after the volume was created. |
| `Base table or view not found` | Migrations haven't been run yet. Run the migrate command above. |
| Config changes not applied | Config is cached at start. Run `up -d` (it recreates the container when `.env.production` changes), or `restart laravel-api`. |

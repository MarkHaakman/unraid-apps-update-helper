# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

An Unraid plugin ("App Update Helper") that adds a Docker tab page showing, for every running/stopped container, the locally installed version vs. the newest version available in the container's registry, with a classification of the update (Major/Minor/Patch/Build). It was scaffolded from [unraid-plugin-template](https://github.com/dkaser/unraid-plugin-template).

The `.references/` directory holds several independent git repositories vendored into this working copy for reference only. All are git-ignored (see `.gitignore`) and not part of this plugin's source or build:

- `unraid-plugin-development-guide` — a Jekyll docs site with general Unraid plugin conventions (`.page` file format, `event/*` hooks, PLG entity system, etc.); don't treat its example paths/scripts as this repo's actual build process.
- `ca.update.applications` — source of the Community Applications "Update Applications" plugin, another real-world example of an Unraid plugin that checks Docker container/app versions for updates.
- `unraid-appdata.backup` — source of the "Appdata Backup" Unraid plugin, useful as a reference for `.plg` structure, install/remove scripts, and PHP page conventions.

## Repository layout

- `src/usr/local/emhttp/plugins/app-update-helper/` — the actual plugin payload, deployed verbatim to that path on Unraid:
  - `include/versions.php` — the version lookup (`auhVersionRows()`), shared by `api.php` and the worker's nightly run: inspects all Docker containers via `docker inspect`, resolves each image's registry/repository/tag, queries the registry API (Docker Hub / GHCR / etc.) for the remote image's OCI labels, environment, creation date and manifest digest, extracts and compares semantic versions, and returns rows (`VersionRow` alias in `phpstan.neon`) in Unraid's start order (`auhContainerOrder()`). Results are cached in `/tmp/docker_versions_cache_v9.json` per `registry/repository:tag` key, each entry with its own timestamp: 1 hour after a successful lookup (even if the image has no labels), 10 minutes after a failed one. `auhAutoUpdateStatus()` decides whether the nightly run installs an update (Build/Patch/Minor only, at least `auto_min_days_<type>` days after the remote image's creation date — the table's Released column; an unknown date, or one before 2000 such as the 1970 placeholder of reproducible builds, → never).
  - `api.php` — returns `auhVersionRows()` as JSON for the Docker tab, each row with `auto` (the `auhAutoUpdateStatus()` result, when automatic updates are on and the row has an update) plus `auto.nights`: how many nights after the next nightly run the update is installed, on the first update day after the minimum age (`auhNightsUntilUpdate()`), or null if never. `?refresh=1` skips the cache.
  - `scripts/nightly.php` — run by cron at 03:00 (the `.cron` file the `.plg` install script writes; it always exists, the script exits when `auto_enabled` is off). Sleeps a random 0–3 h (`--now` skips it), then queues one `nightly` job (container `''`) for the worker.
  - `AUH-Docker.page` — the `.page` file (Unraid's PHP+HTML tab-page format) that renders the "Docker" tab UI; menu placement is controlled by the `Menu="Docker"` header line. It fetches `api.php` via jQuery `$.getJSON` and renders the results table client-side. Rows with a detected update get **Update** / **Backup & Update** buttons (swal confirm for Major/Minor/Update Available, or any update with an `update_note` → POST to `jobs.php`), every row gets **Backup** (no confirm, also for unmanaged containers) and, if managed, **Restore**; plus a job status badge and a live log modal that polls `jobs.php?action=status`. **Backup & Update All** below the table queues `backup_update` jobs for every Minor/Patch/Build update in table order, one request at a time; **Refresh All** next to it reloads the table without the version cache.
  - `AUH-Settings.page` — Settings > User Utilities page (`Menu="Utilities"`, also the plugin's `launch` target) saving backup and nightly options via Unraid's `/update.php` to `/boot/config/plugins/app-update-helper/app-update-helper.cfg`; `default.cfg` holds the defaults (nightly run off). Multi-value fields (`auto_update_days` as `date('w')` numbers, `auto_exclude`) are joined into a hidden comma-separated input on submit, because `/update.php` can't save arrays.
  - `include/common.php` — shared helpers (`auh*` functions): config loading, template detection (`templates-user/my-<name>.xml`), CSRF token, and the `flock`-protected job list in `/tmp/app-update-helper/` (`jobs.json`, `logs/<id>.log`). The `Job` array shape is a PHPStan type alias in `phpstan.neon`; page files require this file by absolute path, so it's listed under `scanFiles`.
  - `include/handlers.php` — per-app handling for the worker. `AuhContainerHandler` is the default (no-op) handler; `auhHandlerFor()` picks the first subclass whose `matches()` accepts the container (add new ones to its list). Hooks: extra tar options for backup *and* restore, whether exclusions apply, `beforeUpdate()` (throw `AuhJobFailed` to skip the update), `updateFailed()` (undo it), `notice()` (an Unraid alert on success — updates may later run unattended, so a handler never needs user input) and `updateNote()` (shown in the confirm dialog, which then also appears for Patch/Build updates; `api.php` returns it as `update_note`). Handlers live in `include/handlers/`, are required after the base class, and call the worker's helpers (except in `updateNote()`, which `api.php` calls without the worker loaded).
  - `include/handlers/opencloud.php` — OpenCloud (`opencloudeu/opencloud[-rolling]`): tar with `--xattrs --xattrs-include=user.* --numeric-owner` and no exclusions; before an update it pulls the new image and runs its `init --diff` in a throwaway `docker run --rm` (the container's user and config/data mounts). The patch is applied when `patch --dry-run` succeeds, even if it removes or changes lines (`init --diff` is a full diff against a regenerated config; the user keeps the config fully generated), with a copy of the old yaml kept and an alert raised; a failed dry-run skips the update. Skipping (or a failed update while the container still runs the old image ID) puts the old yaml back and re-tags the old image, because the pull already moved the tag; once the container runs the new image, the patched yaml stays. Never use `init --force-overwrite`: it regenerates every secret.
  - `jobs.php` — `POST action=enqueue` (validates container/template/destination, queues a job, spawns the worker) and `GET action=status` (job list + incremental log tail).
  - `scripts/worker.php` — detached CLI worker (single instance via `worker.lock`) that drains the queue: optional backup (stop container, `tar --ignore-case` of bind mounts under the configured appdata roots, retention; a `backup` job stops here), then Unraid's `dynamix.docker.manager/scripts/update_container <name>`, then restarts the container if it was running. Failures skip the update, restore the running state, and raise an Unraid notification. A `nightly` job (`auhProcessNightly()`) handles every running, non-excluded container with appdata or an eligible update: stops them all in reverse start order, backs up and (on an update day) updates each in start order, then starts them again in start order with the autostart waits (`auhStartWaits()`); stopped containers are never touched. It notifies only on problems or updates. It decides on a fresh (uncached) lookup, and right before each update checks that the tag still points to the digest it approved (`auhRemoteDigest()`), because `update_container` pulls whatever the tag points to then; otherwise the update waits a night. The list of stopped containers is saved to `nightly-stopped.json` before stopping; `auhRecoverNightly()` (shutdown function, every worker start, and `jobs.php` status starting a worker) starts them again if the worker died.
  - `README.md` — plugin description shown in the Unraid Community Applications listing.
- `src/install/slack-desc` — Slackware package description shown during package install.
- `plugin/plugin.json` — build-time metadata (plugin name, package name, author, min Unraid version, icon, launch page) consumed by the release tooling.
- `plugin/plugin.j2` — Jinja2 template that renders the final `.plg` XML descriptor (install/remove scripts, download URL, SHA256) using `plugin.json` values and env vars (`PLUGIN_VERSION`, `PLUGIN_CHANGELOG`, `PLUGIN_CHECKSUM`, `GITHUB_REPOSITORY`) injected by the release action.
- `phpstan.neon` / `.php-cs-fixer.dist.php` — static analysis and formatting config, scoped to `src/`.
- `commitlint.config.js` — enforces Conventional Commits on every commit message.

## No application names

This repository is public and must not reveal which Docker applications the maintainer runs. Don't mention application, container or image names in code, comments, docs, commit messages, PRs or release notes. That includes details that identify an app, such as its exact version number or its own environment variables. Describe the behaviour instead ("an image labelled with a branch name") or use a placeholder (`<name>`, `1.2.3.4567`, `APP_BUILD_VERSION`).

Exceptions: apps with their own handler in `include/handlers/`, and registries or image publishers the code has to handle (Docker Hub, GHCR, LinuxServer.io).

## Plugin description

When a change adds or alters a big user-visible feature, update the plugin description in the same commit. It lives in three places, which must stay in sync:

- `README.md` (repo root) — the intro above **Installation**.
- `src/usr/local/emhttp/plugins/app-update-helper/README.md` — the text shown in the Community Applications listing.
- `src/install/slack-desc` — the package description. Keep every line within the handy-ruler, and keep exactly 11 `unraid-apps-update-helper:` lines below the ruler; pad with empty ones.

The first sentence sums up the main features and says the same in all three places (only its opening words differ per file). Later sentences can add detail; `slack-desc` only has room for a short version.

## Build, package, and release

There are no local build scripts in this repo — packaging (`.txz` build) and PLG generation are handled entirely by the external [`dkaser/unraid-plugin-release-action`](https://github.com/dkaser/unraid-plugin-release-action) GitHub Action, triggered by `.github/workflows/release.yml` on `release: prereleased|released` events. It consumes `plugin/plugin.json` and `plugin/plugin.j2` to produce the package and `.plg` file and attaches them to the GitHub release. There is no local equivalent to run this build — don't attempt to write one unless asked.

## Linting and CI

`.github/workflows/lint.yml` ("Commit Quality") runs on every push to `main` and every PR, with three independent jobs:

- **PHP-CS-Fixer** — `docker run oskarstark/php-cs-fixer-ga --diff --dry-run`, using the ruleset in `.php-cs-fixer.dist.php` (PSR-12 plus a number of stricter rules — risky rules allowed). Locally: `composer install` then `vendor/bin/php-cs-fixer fix --diff --dry-run` (or drop `--dry-run` to apply fixes).
- **PHPStan** — level 9 analysis over `src/**/*.php` and `*.page` (see `phpstan.neon`; two ignore rules exist specifically for symbols only available inside a live Unraid environment — `require_once` of `/usr/local/emhttp/plugins/*.php` files and the `autov`/`parse_plugin_cfg` dynamix helper functions). Locally: `composer install` then `vendor/bin/phpstan analyse`.
- **Commitlint** — validates commit messages against `@commitlint/config-conventional` (Conventional Commits). Applies to the commit range being pushed/PR'd, so write commit messages in `type(scope): subject` form (e.g. `fix: ...`, `feat: ...`).

There is no automated test suite in this repository.

## Docker access conventions

- Anything that **changes** Docker state (start, stop, restart, pause, remove, pull, …) goes through Unraid's `DockerClient` class (`/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php`), not the `docker` CLI — that keeps it on the same code path as the Docker tab (stop timeout setting, WireGuard routes, cache flushing). See `auhDockerControl()` in `scripts/worker.php`. Updates go through Unraid's `update_container` script.
- Operations `DockerClient` has no method for (e.g. tagging an image) go through its public `getDockerJSON($url, $method)`, a raw Docker Engine API call over the socket; on failure Docker's reply carries the reason in `message`. See `auhTagImage()`. Pulls use `DockerClient::pullImage()` (`auhPullImage()`); containers are recreated with the command from Unraid's `xmlToCommand()`, which runs Unraid's `scripts/docker create` wrapper.
- **Read-only** queries (`docker inspect`, `docker ps`, …) may call the `docker` CLI directly.
- Exception: a handler's throwaway helper container (`docker run --rm`, e.g. OpenCloud's `init --diff`) uses the CLI; it touches no container Unraid manages.
- `DockerClient` only exists on a live Unraid; `phpstan.neon` ignores its `class.notFound` error.

## Working on `include/versions.php`

- Uncached images are looked up together by `fetchRemoteImageInfos()`, which runs each step of the registry flow for all of them in parallel via `curl_multi` (`curlMultiFetch()`). Don't add a per-host connection limit: queued requests would spend their timeout waiting for a connection.
- Registry auth follows the standard Docker Registry v2 Bearer token flow: probe `/v2/` for a `WWW-Authenticate` realm, fall back to `https://$registry/token` (needed for registries like GHCR that don't advertise the realm on an unauthenticated `HEAD /v2/`), then request a pull-scoped token.
- `lscr.io` images are silently rewritten to pull from `ghcr.io` — LinuxServer.io publishes to both, but only GHCR's config blob is reliably used here.
- Multi-arch manifest lists are resolved by picking the `amd64` platform entry (matches Unraid's target architecture).
- Version comparison (`compareVersions`) is intentionally not a full semver library — it does staged comparisons (major → minor → patch → build suffix) and returns one of `"Major"`, `"Minor"`, `"Patch"`, `"Build"`, `"Update Available"` (unparseable but different), or `""` (no update / unknown).
- Versions come from labels, then from env vars (`VERSION`, `APP_VERSION`, `IMAGE_VERSION`, `*BUILD_VERSION`; other `*_VERSION` vars are usually dependencies), then — when neither holds a real version — from the version tag whose digest matches (Docker Hub: Hub API, newest 100 tags; other registries: `/v2/<repo>/tags/list`, then a `HEAD` for the digests of the 50 highest version tags). The tags are looked up when either the remote or the installed image has no real version (`$needTags`), because a publisher may add or drop the label between releases. `auhIsAppVersion()` decides what is a real version: not a branch name (`main`), a `sha-` commit, or an Ubuntu release inherited from the base image (`24.04`). If only one side has a real version, the other is shown as `Unknown`. `"Build"` requires real versions on both sides; otherwise it's `"Update Available"`.
- `applyDigestCheck()` overrides the version comparison when both digests are known: the local image's `RepoDigests` containing the remote manifest digest (sha256 of the tag's manifest bytes) means up to date; a different digest means an update even if the versions don't show one (e.g. LinuxServer's `ls` counter restarting).
- The on-disk cache filename is versioned (`_v9`); bump the suffix if you change the cached data shape or what is looked up so stale caches from prior plugin versions aren't misread.

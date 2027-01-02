<picture>
  <source media="(prefers-color-scheme: dark)" srcset="resources/images/logo-dark.svg">
  <source media="(prefers-color-scheme: light)" srcset="resources/images/logo-light.svg">
  <img alt="Wire Up Logo" src="resources/images/logo.svg" width="257" height="32">
</picture>

<br>

> The current version of Wire Up is [Wire Up for Rust](https://github.com/wire-up-dev/wire-up-rs). This repository holds the earlier PHP version. The [move guide](https://wire-up.dev/guides/move-a-site-from-wire-up-for-php) explains how to switch. The Rust version doesn't have an MCP server yet.

**Wire Up** is an open-source, self-hosted CMS built on Laravel 13 and Livewire 4, for developers who build websites for clients. It is a complete app, not a package: install it on your own server and it updates itself from signed releases.

Your client gets an admin they can use on their own — pages built from blocks, their own content types, a shop, bookings, forms and more than one language — and stops calling you about copy changes. AI agents can build and edit the site through the built-in MCP server.

### [wire-up.dev](https://wire-up.dev)

The live site describes the Rust version. The [block catalogue](https://wire-up.dev/blocks) and the
[guides](https://wire-up.dev/guides) to running a site mostly apply here too. To install or update
this version, follow [Getting Started](#getting-started) and [Deployment](#deployment) below.

---

### Key Features

- **Block-based page builder** - Compose pages from 27 content blocks with a live desktop/tablet/mobile preview
- **Records & content types** - Define your own content types and fields in the admin, with public detail pages and categories
- **Shop and bookings** - Sell products through Stripe Checkout, or take bookings for services with weekly availability, a calendar feed and reminders
- **Forms and inbox** - Contact and newsletter forms that land in an inbox, with automatic replies, webhooks, and Mailchimp, Kit or Buttondown
- **Media library** - Crops, SVG sanitising, HEIC conversion, Pexels import, signed image URLs with a transform cache
- **Design settings** - Colour tokens, light/dark schemes with per-theme logos, fonts, and site-wide custom CSS
- **Multi-language** - Per-locale publishing, owner-editable interface translations
- **Users, roles & members** - Per-action abilities, two-factor authentication, passkeys, member accounts and members-only content
- **AI-native** - An in-admin AI assistant plus an MCP server with 48 tools, over SSH or HTTPS, so agents can build and edit the site
- **SEO & AI discoverability** - Meta, JSON-LD, sitemap, `llms.txt`, and Markdown responses for agents
- **Self-updating** - Install and update from signed release tags, with a database backup before every migration and a rollback if an update fails
- **Backups** - Daily or weekly backups of the database and media files, optionally copied off-site to S3-compatible storage

## Built With

- **[Laravel 13](https://laravel.com)** - The PHP framework for web artisans
- **[Livewire 4](https://livewire.laravel.com)** - Full-stack framework for Laravel
- **[Flux UI Pro](https://fluxui.dev)** - Beautiful UI components for Livewire
- **[Tailwind CSS v4](https://tailwindcss.com)** - Utility-first CSS framework
- **[Pest 5](https://pestphp.com)** - Delightful PHP testing framework
- **[PHPStan + Larastan](https://phpstan.org)** - Static analysis for Laravel applications
- **[Rector](https://getrector.com)** - Automated refactoring and code quality checks
- **[Laravel Pint](https://laravel.com/docs/pint)** - Code style fixer
- **[Vite](https://vitejs.dev)** - Fast build tool and dev server

## Requirements

- PHP 8.5+
- [Bun](https://bun.sh) 1.3+ and Node.js 22+ (see `.nvmrc`; the browser tests run Playwright on Node)
- Composer 2.0+
- MySQL/PostgreSQL/SQLite
- PHP `gd` extension (image resizing/cropping)
- PHP `zip` extension (site export/import bundles)
- A **[Flux UI Pro](https://fluxui.dev)** license — the admin is built on it, so `composer install` needs your credentials in `auth.json` (see [Installation](#installation))
- _Optional:_ PHP `imagick` extension built with `libheif` — enables HEIC/HEIF uploads (converted to JPEG on upload). Without it, HEIC uploads are rejected with a friendly message; all other image formats are unaffected.

## Getting Started

### Installation

1. **Clone the repository**

    ```bash
    git clone https://github.com/wire-up-dev/wire-up.git
    cd wire-up
    ```

2. **Add your Flux UI Pro credentials** to `auth.json` (gitignored)

    ```json
    {
        "http-basic": {
            "composer.fluxui.dev": {
                "username": "your-email",
                "password": "your-license-key"
            }
        }
    }
    ```

3. **Install PHP & frontend dependencies and Environment setup**

    ```bash
    composer setup
    ```

## Testing

Wire Up uses Pest v5 for testing, including browser testing capabilities:

```bash
# Run the full quality pipeline (type coverage, tests, lint, static analysis)
composer test

# Run just the Pest test suite
composer test:unit

# Run static analysis only
composer test:types
```

## Code Style

The project uses Laravel Pint + Prettier for formatting:

```bash
# Fix code style issues
vendor/bin/pint
bun run lint

# Check for style issues without fixing
composer test:lint
```

## Deployment

### Server installation

Requirements on the server: PHP 8.5 or 8.6, Composer, git. No database server is needed — Wire Up uses SQLite by default (MySQL and PostgreSQL are supported alternatives). Bun is only needed when the frontend has to be built on the server: an install from a branch instead of a release, or a fork that does not publish its own frontend assets. Releases older than v0.8.0 are built with Node.js and npm instead.

1. Add a **deploy key** (read-only SSH key) to the GitHub repository and clone it:

    ```bash
    git clone git@github.com:wire-up-dev/wire-up.git
    cd wire-up
    git checkout "$(git describe --tags --abbrev=0)"
    ```

2. Place your Flux UI Pro credentials in `auth.json` (gitignored):

    ```json
    {
        "http-basic": {
            "composer.fluxui.dev": {
                "username": "your-email",
                "password": "your-license-key"
            }
        }
    }
    ```

3. Create `.env` from `.env.example` and set `APP_URL`. It defaults to production (`APP_ENV=production`, warnings and errors only in the log); for local development set `APP_ENV=local`. SQLite is preconfigured; to use MySQL/PostgreSQL instead, set the `DB_*` variables.

4. Install PHP dependencies and run the installer:

    ```bash
    composer install --no-dev
    php artisan wireup:install
    ```

    The installer generates the app key if missing, asks for the default site language, creates the SQLite database when needed, migrates, links storage, downloads the release's prebuilt frontend assets (or builds them with Bun when the checkout is not a release), caches the app, and creates the first admin user.

5. Add the scheduler cron entry and a supervised queue worker:

    ```cron
    * * * * * cd /path/to/wire-up && php artisan schedule:run >> /dev/null 2>&1
    ```

    ```bash
    php artisan queue:work --tries=3
    ```

    The scheduler runs the daily checks and starts updates, backups and imports from the admin within a minute, each in a fresh process on the `system` queue. The queue worker sends e-mail and Slack notifications, webhooks, newsletter sign-ups and share images, all short jobs, so it needs no long timeout.

    Run the installer, the cron entry and the queue worker as the same user your web server runs as. Files they create (the SQLite database, caches, the frontend assets, the version file) are otherwise unwritable for the site. The dashboard warns when the scheduler hasn't run for ten minutes or when e-mails and webhooks have waited more than fifteen.

6. Behind Cloudflare or another proxy, set `TRUSTED_PROXIES=*` (or the proxy's IP ranges) in `.env`, so rate limits, the activity log and the visitor count see visitors' real addresses instead of the proxy's. Use `*` only when the server accepts traffic from the proxy alone.

### Updating

Releases are git tags (`v0.x.y`) with matching sections in `CHANGELOG.md`. The scheduler checks for new releases daily (`php artisan wireup:check`); when one is available, the admin shows a badge on **Settings → Updates** with the release notes.

- **From the admin:** Settings → Updates → *Update now* (the scheduler starts it within a minute).
- **From the CLI:** `php artisan wireup:update` (options: `--tag=vX.Y.Z`, `--force`).
- **Automatic:** enable *Automatic updates* on Settings → Updates; the daily check then installs new releases unattended.

Only one update runs at a time, also across sites: when several Wire Up sites share a server, each update takes a lock in the system temp folder (`WIREUP_SERVER_UPDATE_LOCK` moves it), and a site whose turn hasn't come waits and tries again every minute, so a small server never runs several updates at once. An update won't start with less than 500 MB of free disk space. An update first fetches the release tag and checks that it is signed by a key in `config/allowed_signers`, as listed in the installed version. An unsigned tag, or one signed by any other key, is refused before anything changes. This needs `ssh-keygen` on the server, which comes with OpenSSH. Then it downloads the release's prebuilt frontend assets (`build.tar.gz` on the GitHub Release), checks them against their published checksum, which must carry the same signature, and keeps a copy of the current ones. Then it puts the public site into maintenance mode (the admin stays reachable) and runs: **database backup** (`php artisan wireup:backup` → `storage/app/backups/db-backup-<date>-before-<tag>`, last 5 kept; MySQL needs `mysqldump` and `mysql` on the server, PostgreSQL needs `pg_dump` and `psql`), check out the tag, `composer install --no-dev`, `migrate --force`, swap in the new frontend assets, cache rebuild, `queue:restart`. A release without prebuilt assets is built on the server with `bun install` + `bun run build` instead, and the update checks for Bun before the site goes down. A new release is offered once its assets are published, a few minutes after the tag is pushed. If the download or the Bun check fails, the site stays live.

**If a later step fails, the update rolls back on its own:** it checks out the commit it started from, reinstalls that version's PHP dependencies, restores the pre-update database backup when the migrations had started, puts the previous frontend assets back, rebuilds the caches, restarts the queue workers and brings the site back up. Settings → Updates and the email say which step failed. Anything changed in the admin while the update ran is lost when the database is restored. **If the rollback fails too, the site stays in maintenance mode** — review the error on Settings → Updates (or the console), fix it, then run `php artisan up`. To roll back by hand:

```bash
git checkout vPREVIOUS
composer install --no-dev
# restore the pre-update database backup if the migrations already ran:
php artisan wireup:backup:restore-database db-backup-<date>-before-vNEW.sqlite
# releases before v0.8.0 have no prebuilt assets: run npm ci && npm run build instead
rm -rf public/build && curl -fsSL https://github.com/wire-up-dev/wire-up/releases/download/vPREVIOUS/build.tar.gz | tar -xz -C public
php artisan optimize --except=routes && php artisan up
```

`wireup:backup:restore-database` replaces the whole database with a `db-backup-*` file from `storage/app/backups` (`.sql` for MySQL and PostgreSQL, which it clears first, `.sqlite` for SQLite).

### Backups

`php artisan wireup:backup:create` writes `storage/app/backups/backup-<date>-manual.zip`: a dump of the database (`database.sql` or `database.sqlite`), the uploaded files from the media disk (`files/…`, when it is a local disk) and a `manifest.json`. Automatic backups are **off by default**; once switched on, the scheduler runs the same command with `--scheduled` at 03:00 (UTC) daily or weekly, keeps the newest automatic backups only (manual ones stay until deleted), refuses to start when the disk lacks room for another backup, and emails the contact address (and posts to Slack, if connected) when a run fails. Backups stay on the server unless you turn on **off-site copies** (Settings → Backups): then every backup, manual or automatic, is also copied to an S3-compatible bucket (Cloudflare R2, Backblaze B2, Amazon S3, Wasabi, DigitalOcean Spaces, MinIO), into a folder named after the site by default. The bucket keeps its own count of copies (14 by default, set on Settings → Backups), so deleting a backup on the server to free disk space leaves its off-site copy alone. A failed copy never fails the backup; it is shown on Settings → Backups with a Try again button, and a scheduled run emails the contact address (and posts to Slack). Use an access key that can only reach that bucket. Backups hold everything, including users and saved API keys, but not `.env` — keep your `APP_KEY` safe separately, because saved API keys only work with the key they were saved under.

Restore one with:

```bash
php artisan wireup:backup:restore backup-<date>-automatic.zip
```

If the server is gone, install Wire Up on a new one with the same `APP_KEY`, connect off-site backups again and download a copy first (the newest when no file is given):

```bash
php artisan wireup:backup:fetch backup-<date>-automatic.zip
```

Restoring puts the site in maintenance mode, loads the database (MySQL needs the `mysql` client, PostgreSQL needs `psql`), writes the uploaded files back, runs `migrate --force`, clears the cache and brings the site back up. It refuses a backup taken by a newer version of Wire Up or from a different database driver. If loading the database fails, the site stays in maintenance mode; fix the problem, then run `php artisan up`.

**Release routine:** add a `## vX.Y.Z` section to `CHANGELOG.md`, commit, tag with the release signing key (`git tag -s vX.Y.Z -m vX.Y.Z`), push with tags (`git push --follow-tags`). The `release` workflow then builds the frontend and publishes the GitHub Release with `build.tar.gz`, its checksum and that changelog section as the notes. When it is done, run `composer release:sign vX.Y.Z` to sign the checksum together with the tag. Sites are offered the release once that signature is published. To change the signing key, add the new key to `config/allowed_signers` in a release signed with the old one.

### Moving a site

A whole site — content, media, settings, menus, translations — travels as a single zip bundle, from **Settings → Export / Import** in the admin or from the CLI:

```bash
php artisan wireup:export --path=/tmp/site.zip
```

```bash
php artisan wireup:import /tmp/site.zip --dry-run
```

API keys and mail credentials are left out unless you pass `--with-secrets`. An import **replaces** the current site, so use `--dry-run` first to see what a bundle holds; run `php artisan storage:link` afterwards if imported media does not appear.

> **Pexels media library integration:** Add a free Pexels API key (from [pexels.com/api](https://www.pexels.com/api/)) under **Settings → Integrations** in the admin to enable the integration. Editors can then search Pexels photos and videos directly from the media picker and import them into the library. When no key is set, the Pexels option is hidden. Per the [Pexels API Guidelines](https://www.pexels.com/api/documentation/#guidelines), photographer attribution and a link back to Pexels are shown in the picker, and the photographer/source details are stored with each imported asset (in `media.metadata`) so credit can be surfaced wherever the media is used.

## SEO & AI discoverability

Every public page renders a full discovery layer from the head component, and the site exposes
machine-readable resources for crawlers and AI agents:

- **Social & search meta** - canonical URL, Open Graph, Twitter cards, `hreflang` alternates (for
  multi-locale sites), `theme-color`, and JSON-LD structured data (`Organization`, `WebSite`,
  `WebPage`, `BreadcrumbList`). Descriptions fall back to a clean excerpt derived from a page's
  content blocks when no description is set.
- **Block-level structured data** - Location, Team, Pricing, Video, Audio, and Gallery blocks emit
  matching Schema.org types (`LocalBusiness`, `Person`, `Offer`, `VideoObject`, `AudioObject`,
  `ImageObject`) into the page's JSON-LD.
- **Share images** - each page's Open Graph image is used when set; otherwise the **Default share
  image** from **Settings → Identity** is used.
- **`/sitemap.xml`** - dynamically lists published pages across their published locales with
  `lastmod` and `hreflang` alternates.
- **`/llms.txt`** - a Markdown index of published pages (title, URL, description) for AI crawlers.
- **`/llms-full.txt`** - the full plain-text content of every published page.
- **Markdown for agents** - every published page and record also serves a clean Markdown
  representation of its content blocks from the same URL via content negotiation: requests with an
  `Accept: text/markdown` header (as sent by AI agents) get Markdown instead of HTML, cutting token
  noise while keeping canonical URLs.
- **`/robots.txt`** - dynamic; references the sitemap and reflects the indexing settings below.

**MCP server for AI agents:**

Wire Up ships a local [MCP](https://modelcontextprotocol.io) server so AI agents (Claude Code,
Cursor, and other MCP clients) can build and edit the site programmatically:

- Start it with `php artisan mcp:start wire-up`, or point your MCP client at that command; debug
  it interactively with `php artisan mcp:inspector wire-up`.
- The `block-types` resource documents every content block and its JSON shape. Tools cover the
  full site-building workflow: pages (`list-pages`, `get-page`, `create-page`,
  `update-page-blocks`, `publish-page`), media (`list-media`, `import-media-from-url`,
  `search-pexels`, `import-pexels-media`), site settings (`get-settings`, `update-design`,
  `update-identity`, `update-social`), and navigation (`get-menus`, `update-menu`). Agents can
  verify their work by fetching page URLs with an `Accept: text/markdown` header (see above).
- **Remote MCP:** the same server answers at `https://your-site/mcp` once a developer turns on
  *Allow remote MCP* under **Settings → Developer → Remote MCP**. Each person makes a token under
  **Account → Security** (their role needs the *Remote MCP* ability; owners and developers always
  have it). A token is read only, edit or full access (full adds publishing, deleting and
  `replace-text`), expires after 30 days, 90 days or a year, and is shown once. Every call also
  checks the person's role, so a token never does more than they can in the admin, and orders are
  never available remotely. Add it to Claude Code with
  `claude mcp add --transport http my-site https://your-site/mcp --header "Authorization: Bearer <token>"`,
  or to Cursor with a `url` and an `Authorization` entry under `headers` in `mcp.json`.

**Controlling indexing:**

- **Settings → Identity** has a *Discourage search engines* toggle. When on, every page gets a
  `noindex` robots tag, `robots.txt` returns `Disallow: /`, images send an `X-Robots-Tag` header,
  and `/sitemap.xml` + `/llms.txt` are emptied.
- Each page's **SEO Settings** has its own *Discourage search engines from indexing this page*
  toggle, which adds `noindex` to that page only and drops it from the sitemap.

## Contributing

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/amazing-feature`)
3. Commit your changes (`git commit -m 'Add some amazing feature'`)
4. Push to the branch (`git push origin feature/amazing-feature`)
5. Open a Pull Request

### Development Guidelines

- Follow Laravel conventions and best practices
- Write tests for new features
- Use meaningful commit messages
- Ensure code passes all tests and style checks

## Documentation

- [Wire Up guides](https://wire-up.dev/guides) - Written for the Rust version; the guides to running a site mostly apply here too
- [Block catalogue](https://wire-up.dev/blocks) - Every block type, what it does and when to reach for it
- [Laravel Documentation](https://laravel.com/docs)
- [Livewire Documentation](https://livewire.laravel.com/docs)
- [Flux UI Documentation](https://fluxui.dev/docs)
- [Tailwind CSS Documentation](https://tailwindcss.com/docs)

## Built by Raz Iacob

Wire Up is built and maintained by [Raz Iacob](https://raziacob.com), a full-stack developer with more than 20 years of experience. If you'd like a Wire Up site built for you, an existing site moved off WordPress, or hosting and care for a site you already run, see [raziacob.com](https://raziacob.com).

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

## Acknowledgments

- [Laravel](https://laravel.com) team for the amazing framework
- [Livewire](https://livewire.laravel.com) team for making full-stack development delightful
- [Flux UI](https://fluxui.dev) for beautiful components
- [Tailwind CSS](https://tailwindcss.com) for excellent utility classes

---

Built with ❤️ using Laravel + Livewire by [Raz Iacob](https://raziacob.com)

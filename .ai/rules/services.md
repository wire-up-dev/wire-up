---
paths:
  - 'app/Services/*.php'
  - app/Services/SiteImporter.php
---

# Services

## Never serialise media preview or crop_src
Media items (App\Services\MediaItem::fromMedia) carry `preview` and `crop_src`. Both are computed accessors on the Media model that call ImageService::url(), which signs with URL::signedRoute — so the value is bound to this install's APP_KEY and host and 403s anywhere else.

They are derived cache values, not source data, and regenerate on read. Strip them from anything that leaves this install (bundles, API payloads, fixtures). They hide inside JSON columns: settings.value for favicon/logo_*/default_og_image/auth_image, blocks.content for any media field, records.data, and pages.metadata.layout.backgroundImage. App\Services\SiteExporter scrubs them recursively — reuse that rather than hand-rolling.

## Importing a bundle wipes every secret setting
`SiteImporter::replace()` deletes every row of each table in `SiteBundle::TABLES` — settings included — and reinserts only what the bundle carries. There is no merge mode. `SiteExporter` strips every integration setting that is not marked `SettingKind::EXPORTED` (`IntegrationRegistry::unexportedKeys()`, declared in the classes under `app/Integrations`) unless `--with-secrets` is passed.

So a normal export/import cycle silently destroys the target's mail credentials, AI provider and key, Pexels key, Slack webhook, Google Analytics service-account credentials and property id, the Google Maps key, Stripe keys and the developer's error report email and Slack webhook. Nothing warns about it, and the site keeps working until someone submits a form or opens the assistant.

Before importing into a live site, either write the secrets down to re-enter afterwards, or export with `--with-secrets` and treat the bundle as a credential file that must not leave the machine. `--dry-run` reports what the bundle holds without writing.

Note `google_analytics_id` (the public measurement id) is deliberately NOT secret and does travel; it is the GA credentials and property id that do not.

## The visitor stats endpoint runs without a session on purpose
`POST /pan/events` (VisitorStatsController) is registered in bootstrap/app.php next to the Stripe webhook, outside the `web` group. Inside `web`, every beacon would start a session: a Set-Cookie on a feature that promises no cookies, and an extra guest row in `sessions`, which VisitorCounter::onlineNow() counts as a visitor.

Without a session the endpoint cannot see who is signed in, so staff and impersonated visits are filtered where the page is rendered: `<x-site.head stats>` only emits `<meta name="wire-stats">` for guests and members, and resources/js/pan.js does nothing without that tag. The guest page cache never stores a signed-in response, so a cached page can't carry a staff member's markup. Do not move the route into `web` to "check the user properly".

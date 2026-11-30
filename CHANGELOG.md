# Changelog

## v4.25.0 - 2026-11-30

### Added
- Server-driven iOS Live Activities over APNs: `LiveActivities::register()` / `refresh()`, interface `LiveActivityDefinition`, queued job `RefreshLiveActivity` (start via push-to-start, update, end after quiet, replace before the 8-hour limit, remove tokens APNs rejects).
- Endpoints `POST api/v1/live-activities/push-to-start-token`, `POST api/v1/live-activities/token`, `POST api/v1/live-activities/ended`, `DELETE api/v1/live-activities/{activity_type}` and table `dashed__live_activity_tokens`.
- `ApnsClient` (HTTP/2, ES256 provider token) with config `dashed-mobile-api.apns` (`DASHED_APNS_KEY_ID`, `DASHED_APNS_TEAM_ID`, `DASHED_APNS_KEY_PATH`, `DASHED_APNS_BUNDLE_ID`). Without a key everything stays inert.

## v4.24.0 - 2026-11-25

### Added
- `POST api/v1/web-link` met `{url}`: eenmalige inloglink (60 s, één keer) voor een URL op de eigen host, zodat de app een CMS-pagina ingelogd kan openen. De doel-URL staat server-side bij het token.
- Pushes zonder `data.url` krijgen die afgeleid uit `route` (`/order/{id}`, `/return/{id}`) als ec-core aanwezig is.

## v4.23.0 - 2026-11-25

### Changed
- App-rechten worden afgeleid van de CMS-rechten via `registerAbilityPermissions()`; superadmin krijgt alles, een klant komt de app niet in. De koppeling op rolnaam (`registerRoleAbilities`) en de speciale behandeling van `admin` zijn weg. Dagoverzicht, assistent en copilot tonen alleen wat de gebruiker in het CMS mag zien. Nieuw: `PushNotification::toUsers()` voor pushes naar gekozen gebruikers, met voorkeuren, stille uren en inbox (vereist dashed-core ^4.124).


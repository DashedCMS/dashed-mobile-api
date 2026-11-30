# Changelog

## v4.26.0 - 2026-11-30

### Added
- `PushNotification::image(?string $url)`: own image for a push instead of the site logo (Expo `richContent.image`; Android shows it directly, iOS through the app's notification service extension).
- `PushNotification::mutableContent(bool = true)`: sends Expo `mutableContent: true` (iOS `mutable-content: 1`) so the notification service extension can load an image from `data.image_url`.
- `ExpoPushService::sendToTokens()`, `notifyAbility()` and `notifyUsers()` take a trailing `bool $mutableContent = false`; existing calls are unchanged.

## v4.25.2 - 2026-11-30

### Fixed
- Fresh install: `create_dashed_live_activity_tokens_table` now creates `device_id`, `dismissed_at` and the indexes `dashed_live_activity_tokens_lookup` (`user_id, activity_type, kind`) and `dashed_live_activity_tokens_type` itself. The v4.25.1 add-migration sorts before it by name, so on a database that got both at once it found no table and the columns were missing (500 on push-to-start, refresh job failing every minute). The add-migration stays, fully guarded, for databases created by v4.25.0.
- A push-to-start that the app has not confirmed with an update token is no longer retried within 15 minutes, also not for an alert: every push-to-start creates a new activity, so a locked phone stacked activities. The alert body still shows as `melding` once the activity runs.
- "Live Activities are inactive" logs at most once per day (cache), not once per process (every scheduler minute).
- The live-activities endpoints are throttled (`throttle:60,1`).

## v4.25.1 - 2026-11-30

### Fixed
- Live Activity removed by the user (device reports `ended`, or APNs 410 on an update) is no longer started again every refresh: new column `dismissed_at`; only an alert may restart it until the state has been null once.
- Push-to-start tokens are per device, no longer one per user: a second iPhone no longer replaces the first. Optional `device_id` lets a new token replace only that device's previous one. Start goes to every push-to-start token.
- Token endpoints only write and delete the signed-in user's own rows; a token registered to another account is refused with 422 (no silent takeover). Writes run in a transaction.
- `end` pushes always carry a `content-state` (last sent state, else the current one, else the empty contract state).
- APNs connection errors no longer log the full device token (`ApnsClient::redact()`); payload encoding uses `JSON_THROW_ON_ERROR`.
- Migration `add_device_id_and_dismissed_at_to_dashed_live_activity_tokens` (also adds index `user_id, activity_type, kind`).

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


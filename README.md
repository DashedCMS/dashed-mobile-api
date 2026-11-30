# dashed-mobile-api

Site-bewuste mobiele REST-API voor Dashed CMS. Levert de auth-, site-context- en
device-laag waarop een mobiele app (Flutter) de webshop beheert en livechat-gesprekken
overneemt. Domein-endpoints (e-commerce, livechat) worden door de betreffende packages
zelf geregistreerd; deze package biedt de gedeelde infrastructuur.

## Installatie

Path-repository in de root `composer.json`:

```json
"repositories": {
    "dashed/dashed-mobile-api": {
        "type": "path",
        "url": "./packages/dashed/dashed-mobile-api"
    }
}
```

```bash
composer require dashed/dashed-mobile-api
```

De provider `Dashed\DashedMobileApi\DashedMobileApiServiceProvider` wordt automatisch
ge-discovered.

## Wat deze package levert

- **Auth** — `POST /api/v1/auth/token`, `POST /api/v1/auth/logout`, `GET /api/v1/me`.
  Sanctum-tokens met abilities afgeleid uit de rollen van de gebruiker (`AbilityResolver`).
- **Site-context** — middleware `mobile.site` (`EnsureSiteContext`) leest de `X-Site-Id`
  header, valideert tegen `Sites::getSites()` en zet de actieve site, zodat alle bestaande
  `thisSite()`-scopes site-correct zijn. Cross-site toegang levert 404.
- **Abilities** — Sanctum `ability`/`abilities` middleware-aliassen.
- **Devices** — `POST /api/v1/devices` registreert een FCM device-token per gebruiker.
- **App-pagina's** — modules registreren met `MobileApiRegistry::registerAppPage()` een
  pagina in het app-menu; `GET /api/v1/app-pages` levert de lijst (gefilterd op ability),
  `POST /api/v1/app-pages/{key}/open` geeft een éénmalige magic-link (60 s, MFA-guard,
  host-check) die de web-sessie inlogt en doorstuurt naar de admin-pagina. Zie
  `docs/mobile-app/module-app-paginas.md` in de repo-root voor de gids.
- **Live Activities (iOS)** — de server start, ververst en beëindigt een Live Activity via
  APNs (push-to-start, iOS 17.2+). Het project registreert een type met
  `LiveActivities::register('productie', new MijnDefinitie())` (interface
  `LiveActivityDefinition`: `attributesType()`, `attributes()`, `recipients()`, `state($user)`;
  `state` null = beëindigen) en roept `LiveActivities::refresh('productie', $alert = null)` aan
  bij een wijziging. Met een alert (`['title' => …, 'body' => …]`) licht de activity op en wordt
  de body de regel `melding`. De app meldt tokens via `POST api/v1/live-activities/push-to-start-token`,
  `POST api/v1/live-activities/token`, `POST api/v1/live-activities/ended` en
  `DELETE api/v1/live-activities/{type}`. Config onder `dashed-mobile-api.apns`
  (`DASHED_APNS_KEY_ID`, `DASHED_APNS_TEAM_ID`, `DASHED_APNS_KEY_PATH` naar de .p8,
  `DASHED_APNS_BUNDLE_ID`); zonder sleutel gaat er niets uit (één logregel).
  Een push-to-start-token geldt per toestel (optioneel `device_id` meesturen, dan vervangt een
  nieuw token alleen dat van hetzelfde toestel). Een token van een ander account wordt geweigerd
  (422): de app verwijdert zijn tokens bij uitloggen. Haalt de gebruiker de activity zelf weg,
  dan start de server hem zonder alert pas weer nadat de state een keer leeg (null) is geweest.

## Conventies

- PHP 8.4, Laravel 12, `declare(strict_types=1)`.
- Tabellen met prefix `dashed__`.
- Geen businesslogica dupliceren: domein-acties lopen via de bestaande modellen/services.

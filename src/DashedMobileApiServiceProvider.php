<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi;

use Illuminate\Support\Facades\Event;
use Spatie\LaravelPackageTools\Package;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Dashed\DashedMobileApi\Http\Middleware\EnsureSiteContext;
use Dashed\DashedMobileApi\Http\Middleware\EnsureCurrentAbility;
use Dashed\DashedMobileApi\Commands\DispatchDigestPushCommand;

class DashedMobileApiServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('dashed-mobile-api')
            ->hasTranslations()
            ->hasConfigFile()
            ->hasRoutes(['api', 'web'])
            ->hasMigrations([
                'create_personal_access_tokens_table',
                'create_dashed_device_tokens_table',
                'dashed_device_tokens_add_access_token_id',
                'dashed_device_tokens_prune_sessionless',
                'create_user_notification_preferences_table',
                'create_user_order_origin_preferences_table',
                'add_site_id_to_user_notification_preferences_table',
                'ensure_site_id_on_user_notification_preferences_table',
                'create_mobile_notifications_table',
                'create_user_quiet_hours_table',
                'create_dashed_live_activity_tokens_table',
                'add_device_id_and_dismissed_at_to_dashed_live_activity_tokens',
            ])
            ->hasCommands([DispatchDigestPushCommand::class])
            ->runsMigrations();
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(MobileApiRegistry::class);
        $this->app->singleton(LiveActivities\LiveActivityRegistry::class);
    }

    public function bootingPackage(): void
    {
        $router = $this->app['router'];
        $router->aliasMiddleware('mobile.site', EnsureSiteContext::class);
        // Autoriseer op de ACTUELE rol-rechten (niet de in het token gebakken
        // abilities), zodat nieuwe rechten meteen werken zonder re-login/refresh.
        $router->aliasMiddleware('ability', EnsureCurrentAbility::class);
        $router->aliasMiddleware('abilities', CheckAbilities::class);

        /** @var MobileApiRegistry $registry */
        $registry = $this->app->make(MobileApiRegistry::class);
        $registry->registerAbilities(['dashboard.read', 'devices.write']);
        // Het dashboard heeft in het CMS geen eigen permissie: elke beheerder
        // ziet het. devices.write krijgt iedereen (AbilityResolver).
        $registry->registerAbilityPermissions([
            'dashboard.read' => MobileApiRegistry::PANEL_ACCESS,
        ]);

        // Secties van het dagoverzicht met besteldata. De AI-briefing vat alle
        // secties samen (omzet en bestellingen inbegrepen), en de verzend-
        // secties van MyParcel en Veloyd tonen zendingen: dat pakket meldt
        // zich zelf niet, dus staan ze hier.
        $registry->registerSummarySectionPermissions([
            'ai_briefing' => 'view_order',
            'myparcel' => 'view_order',
            'veloyd' => 'view_order',
            // Formulieren, popups en marketing melden hun sectie via
            // summaryContributors aan; de rechten staan hier zodat de app
            // dezelfde grens trekt als het CMS.
            'forms' => 'view_form',
            'popups' => 'view_popup',
            'marketing' => ['view_social_post', 'view_content_draft'],
        ]);

        // Telegram-pariteit: alle admin-meldingen die naar Telegram gaan, ook als
        // instelbare app-notificatietypes registreren (popups, exports, systeem, …).
        \Dashed\DashedMobileApi\Support\AdminNotificationCatalog::registerTypes($registry);

        // Dagelijkse digest-push (standaard uit: opt-in per gebruiker). De toggle
        // verschijnt vanzelf op het notificatiescherm; de push wordt verstuurd
        // door DispatchDigestPushCommand en gefilterd op recht + stille uren.
        if (method_exists($registry, 'registerNotificationTypes')) {
            $registry->registerNotificationTypes([
                ['key' => 'digest.daily', 'label' => 'Dagoverzicht', 'description' => 'Een dagelijkse samenvatting van je shop als push.', 'group' => 'Dagoverzicht', 'sound' => 'default', 'ability' => 'dashboard.read', 'default' => false],
            ]);
        }

        // Plan de dagelijkse digest-push. Alleen in console registreren (de
        // scheduler draait via `schedule:run`), zodat web-requests geen extra
        // boot-werk of DB-query krijgen. Het uur volgt de samenvatting-mail
        // (summary_dispatch_hour, default 9), met veilige terugval.
        $this->app->booted(function (): void {
            if (! $this->app->runningInConsole()) {
                return;
            }

            $hour = 9;
            try {
                $configured = (int) \Dashed\DashedCore\Models\Customsetting::get('summary_dispatch_hour', null, 9);
                if ($configured >= 0 && $configured <= 23) {
                    $hour = $configured;
                }
            } catch (\Throwable) {
                // Val terug op 9 als de settings-tabel (nog) niet klaar is.
            }

            app(\Illuminate\Console\Scheduling\Schedule::class)
                ->command(DispatchDigestPushCommand::class)
                ->dailyAt(sprintf('%02d:05', $hour))
                ->withoutOverlapping();
        });

        // Push-notificaties bij order-events (luisteren op classnaam, zodat er
        // geen harde dependency op dashed-ecommerce-core ontstaat). Elke push is
        // aan een type én de order-origin gekoppeld, zodat de per-gebruiker
        // voorkeuren (type aan/uit + gekozen origins) de ontvangers filteren.
        $orderPush = static function ($event, string $type, string $heading): void {
            $order = $event->order ?? null;
            if (! $order) {
                return;
            }
            $name = trim((string) (($order->first_name ?? '') . ' ' . ($order->last_name ?? ''))) ?: ($order->email ?? 'Onbekend');
            $total = number_format((float) ($order->total ?? 0), 2, ',', '.');

            app(\Dashed\DashedMobileApi\Support\NotificationCenter::class)->push()
                ->type($type)
                ->orderOrigin($order->order_origin ?? 'own')
                ->title($heading)
                ->body("€ {$total} — {$name}")
                ->route("/order/{$order->id}")
                ->data(['type' => 'order', 'id' => $order->id])
                ->send();
        };

        // Nieuwsbriefmeldingen. Zelfde vorm als de order-pushes: luisteren op
        // classnaam, zodat er geen harde dependency op dashed-newsletter komt.
        // De twee schakelaars op een lijst bepalen of er iets uitgaat; die stonden
        // er al in het scherm maar deden tot nu toe niets.
        if (method_exists($registry, 'registerNotificationTypes')) {
            $registry->registerNotificationTypes([
                ['key' => 'newsletter.subscribed', 'label' => 'Nieuwe aanmelding', 'description' => 'Iemand heeft zich aangemeld voor een nieuwsbrieflijst.', 'group' => 'Nieuwsbrief', 'sound' => 'default', 'ability' => 'newsletter.read', 'default' => false],
                ['key' => 'newsletter.unsubscribed', 'label' => 'Afmelding', 'description' => 'Iemand heeft zich afgemeld voor een nieuwsbrieflijst.', 'group' => 'Nieuwsbrief', 'sound' => 'default', 'ability' => 'newsletter.read', 'default' => false],
            ]);
        }

        $newsletterPush = static function ($event, string $type, string $heading, string $toggle): void {
            $subscriber = $event->subscriber ?? null;
            $list = $subscriber?->list;

            // Geen lijst of de schakelaar staat uit: dan hoort er niets uit te
            // gaan. Bij een drukke lijst is elke aanmelding anders een melding.
            if (! $subscriber || ! $list || ! $list->{$toggle}) {
                return;
            }

            app(\Dashed\DashedMobileApi\Support\NotificationCenter::class)->push()
                ->type($type)
                ->title($heading)
                ->body($subscriber->email . ' — ' . $list->name)
                ->route("/newsletter/subscriber/{$subscriber->id}")
                ->data(['type' => 'newsletter_subscriber', 'id' => $subscriber->id, 'list_id' => $list->id])
                ->send();
        };

        // Sitescan. Zelfde vorm: luisteren op classnaam, dus geen harde
        // dependency op dashed-seo. De frequentie staat per site in het CMS, of
        // de melding aankomt bepaalt de gebruiker in de app.
        if (method_exists($registry, 'registerNotificationTypes')) {
            $registry->registerNotificationTypes([
                // Standaard aan: een scan die je zelf hebt ingepland hoort ook
                // vanzelf iets van zich te laten horen. Uitzetten kan per
                // gebruiker in de app.
                ['key' => 'seo.audit_completed', 'label' => 'Sitescan afgerond', 'description' => 'Een technische sitescan is klaar, met de score en wat er gevonden is.', 'group' => 'SEO', 'sound' => 'default', 'ability' => 'dashboard.read', 'default' => true],
            ]);
        }

        Event::listen('Dashed\\DashedSeo\\Events\\SiteAuditCompleted', static function ($event): void {
            $audit = $event->audit ?? null;

            if (! $audit) {
                return;
            }

            $score = $audit->health_score;
            $previous = method_exists($audit, 'previous') ? $audit->previous() : null;
            $delta = ($previous && $previous->health_score !== null && $score !== null)
                ? (int) $score - (int) $previous->health_score
                : null;

            // Het verschil met de vorige scan is het hele punt van een
            // periodieke melding: een score van 82 zegt weinig, 82 na 91 wel.
            $verschil = $delta === null ? '' : sprintf(' (%s%d)', $delta >= 0 ? '+' : '', $delta);

            app(\Dashed\DashedMobileApi\Support\NotificationCenter::class)->push()
                ->type('seo.audit_completed')
                ->title(__('Sitescan afgerond'))
                ->body(__('Score :score:verschil — :fouten fouten, :waarschuwingen waarschuwingen op :paginas pagina\'s.', [
                    'score' => $score ?? '-',
                    'verschil' => $verschil,
                    'fouten' => (int) $audit->error_count,
                    'waarschuwingen' => (int) $audit->warning_count,
                    'paginas' => (int) $audit->pages_crawled,
                ]))
                ->site($audit->site_id)
                ->route('/notifications')
                ->data(['type' => 'site_audit', 'id' => $audit->id])
                ->send();
        });

        // Offertes. Zelfde vorm: luisteren op klassenaam, dus geen harde
        // dependency op dashed-ecommerce-core. De app heeft (nog) geen
        // offertescherm, dus de melding opent de meldingenlijst. Het recht
        // quotes.read bestaat alleen voor deze melding en volgt view_quote,
        // zoals de offertelijst in het CMS.
        $registry->registerAbilityPermissions(['quotes.read' => 'view_quote']);

        if (method_exists($registry, 'registerNotificationTypes')) {
            $registry->registerNotificationTypes([
                ['key' => 'quote.answered', 'label' => 'Offerte beantwoord', 'description' => 'Een klant heeft een offerte geaccepteerd of afgewezen.', 'group' => 'Offertes', 'sound' => 'default', 'ability' => 'quotes.read', 'default' => true],
            ]);
        }

        $quotePush = static function ($event, string $heading): void {
            $quote = $event->quote ?? null;

            if (! $quote) {
                return;
            }

            $klant = collect([$quote->company_name, trim(($quote->first_name ?? '').' '.($quote->last_name ?? ''))])->filter()->implode(', ') ?: ($quote->email ?? '');
            $total = number_format((float) ($quote->total ?? 0), 2, ',', '.');

            // Binnen rescue(): dit event is synchroon vanuit QuoteAcceptance, dus
            // een netwerkfout bij Expo mag het akkoord/de afwijzing en de
            // klantmail (volgende listener) niet omzetten in een 500.
            rescue(fn () => app(\Dashed\DashedMobileApi\Support\NotificationCenter::class)->push()
                ->type('quote.answered')
                ->title($heading)
                ->body($quote->displayNumber()." · € {$total} · {$klant}")
                ->site($quote->site_id)
                ->route('/notifications')
                ->data(['type' => 'quote', 'id' => $quote->id])
                ->send());
        };

        Event::listen('Dashed\\DashedEcommerceCore\\Events\\Quotes\\QuoteAccepted', static fn ($event) => $quotePush($event, __('Offerte geaccepteerd')));
        Event::listen('Dashed\\DashedEcommerceCore\\Events\\Quotes\\QuoteRejected', static fn ($event) => $quotePush($event, __('Offerte afgewezen')));

        // Herinneringen en taken uit dashed-core. Altijd naar de toestellen van
        // die ene ontvanger, los van meldingsvoorkeuren: hij heeft hem zelf
        // ingepland of een collega heeft hem een taak gegeven. Op klassenaam,
        // zodat een oudere dashed-core zonder dit event gewoon werkt.
        Event::listen('Dashed\\DashedCore\\Events\\ReminderDue', static function ($event): void {
            $reminder = $event->reminder ?? null;
            $tokens = $reminder ? \Dashed\DashedMobileApi\Models\DeviceToken::where('user_id', $reminder->user_id)->pluck('token')->all() : [];

            if ($tokens === []) {
                return;
            }

            rescue(fn () => app(\Dashed\DashedMobileApi\Support\NotificationCenter::class)->push()
                ->title(__('Herinnering: :label', ['label' => $reminder->label]))
                ->body((string) ($reminder->note ?: __('Open Mijn taken in het CMS.')))
                ->sound('default')
                ->route('/notifications')
                ->data(['type' => 'reminder', 'id' => $reminder->id])
                ->toTokens($tokens)
                ->send());
        });

        Event::listen('Dashed\\DashedNewsletter\\Events\\NewsletterSubscribedEvent', static function ($event) use ($newsletterPush): void {
            $newsletterPush($event, 'newsletter.subscribed', 'Nieuwe aanmelding', 'notify_on_subscribe');
        });
        Event::listen('Dashed\\DashedNewsletter\\Events\\NewsletterUnsubscribedEvent', static function ($event) use ($newsletterPush): void {
            $newsletterPush($event, 'newsletter.unsubscribed', 'Afmelding', 'notify_on_unsubscribe');
        });

        Event::listen('Dashed\\DashedEcommerceCore\\Events\\Orders\\OrderCreatedEvent', static function ($event) use ($orderPush): void {
            $orderPush($event, 'order.payment_started', 'Betaling gestart');
        });
        Event::listen('Dashed\\DashedEcommerceCore\\Events\\Orders\\OrderMarkedAsPaidEvent', static function ($event) use ($orderPush): void {
            $orderPush($event, 'order.paid', 'Bestelling betaald');
        });
        Event::listen('Dashed\\DashedEcommerceCore\\Events\\Orders\\OrderCancelledEvent', static function ($event) use ($orderPush): void {
            $orderPush($event, 'order.cancelled', 'Bestelling geannuleerd');
        });
    }
}

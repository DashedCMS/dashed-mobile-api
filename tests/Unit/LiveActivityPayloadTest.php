<?php

declare(strict_types=1);

namespace Dashed\DashedMobileApi\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Dashed\DashedMobileApi\Support\ApnsClient;
use Dashed\DashedMobileApi\Support\ApnsResult;
use Dashed\DashedMobileApi\LiveActivities\LiveActivityPayload;

class LiveActivityPayloadTest extends TestCase
{
    private const NOW = 1_764_500_000;

    private const STATE = [
        'printen' => 2, 'klaar' => 1, 'storing' => 0,
        'eersteKlaarOm' => '10:40', 'eersteKlaarPrinter' => 'P2S 2',
        'omzetVandaag' => '€ 1.234', 'bestellingenVandaag' => 5, 'teVerzenden' => 3,
        'melding' => null, 'bijgewerkt' => self::NOW,
    ];

    public function test_start_payload(): void
    {
        $payload = self::json(LiveActivityPayload::start('ProductieAttributes', ['siteNaam' => 'Lovora'], self::STATE, ['title' => 'Productie', 'body' => 'Live volgen gestart'], self::NOW));

        $this->assertSame([
            'aps' => [
                'timestamp' => self::NOW,
                'event' => 'start',
                'content-state' => self::STATE,
                'attributes-type' => 'ProductieAttributes',
                'attributes' => ['siteNaam' => 'Lovora'],
                'alert' => ['title' => 'Productie', 'body' => 'Live volgen gestart'],
                'stale-date' => self::NOW + 900,
            ],
        ], $payload);
    }

    public function test_update_payload_with_and_without_alert(): void
    {
        $plain = self::json(LiveActivityPayload::update(self::STATE, null, self::NOW));
        $this->assertSame(['timestamp', 'event', 'content-state', 'stale-date'], array_keys($plain['aps']));
        $this->assertSame('update', $plain['aps']['event']);
        $this->assertSame(self::NOW + 900, $plain['aps']['stale-date']);

        $lit = self::json(LiveActivityPayload::update(self::STATE, ['title' => 'Printer klaar', 'body' => 'P2S 2 is klaar', 'sound' => 'default'], self::NOW));
        $this->assertSame(['title' => 'Printer klaar', 'body' => 'P2S 2 is klaar', 'sound' => 'default'], $lit['aps']['alert']);
        $this->assertArrayNotHasKey('attributes', $lit['aps']);
    }

    public function test_end_payload(): void
    {
        $end = self::json(LiveActivityPayload::end(self::STATE, self::NOW));
        $this->assertSame('end', $end['aps']['event']);
        $this->assertSame(self::NOW + 300, $end['aps']['dismissal-date']);
        $this->assertSame(self::STATE, $end['aps']['content-state']);
        $this->assertArrayNotHasKey('alert', $end['aps']);

        // Without a known state iOS still gets a decodable, empty state.
        $bare = self::json(LiveActivityPayload::end(null, self::NOW));
        $this->assertSame([
            'printen' => 0, 'klaar' => 0, 'storing' => 0,
            'eersteKlaarOm' => null, 'eersteKlaarPrinter' => null,
            'omzetVandaag' => '', 'bestellingenVandaag' => 0, 'teVerzenden' => 0,
            'melding' => null, 'bijgewerkt' => self::NOW,
        ], $bare['aps']['content-state']);
        $this->assertSame(array_keys(self::STATE), array_keys($bare['aps']['content-state']));
    }

    public function test_empty_attributes_encode_as_object(): void
    {
        $json = json_encode(LiveActivityPayload::start('X', [], [], ['title' => 'a', 'body' => 'b'], self::NOW));
        $this->assertStringContainsString('"attributes":{}', (string) $json);
    }

    public function test_priority_and_state_hash(): void
    {
        $this->assertSame(10, LiveActivityPayload::priority(['title' => 'a', 'body' => 'b']));
        $this->assertSame(5, LiveActivityPayload::priority(null));

        $later = ['bijgewerkt' => self::NOW + 60] + self::STATE;
        $this->assertSame(LiveActivityPayload::stateHash(self::STATE), LiveActivityPayload::stateHash($later));
        $this->assertNotSame(LiveActivityPayload::stateHash(self::STATE), LiveActivityPayload::stateHash(['klaar' => 2] + self::STATE));
    }

    public function test_result_marks_invalid_tokens(): void
    {
        $this->assertTrue((new ApnsResult(200))->ok());
        $this->assertTrue((new ApnsResult(410, 'Unregistered'))->tokenInvalid());
        $this->assertTrue((new ApnsResult(400, 'BadDeviceToken'))->tokenInvalid());
        $this->assertFalse((new ApnsResult(400, 'PayloadTooLarge'))->tokenInvalid());
        $this->assertFalse((new ApnsResult(403, 'ExpiredProviderToken'))->tokenInvalid());
        $this->assertFalse((new ApnsResult(0, 'ConnectionFailed'))->tokenInvalid());
    }

    public function test_log_redaction_hides_the_full_token(): void
    {
        $token = str_repeat('ab', 40) . 'C0FFEE';
        $message = 'cURL error 28: timed out for https://api.push.apple.com/3/device/' . strtolower($token);

        $redacted = ApnsClient::redact($message, $token);

        $this->assertStringNotContainsString(strtolower($token), $redacted);
        $this->assertStringContainsString('/3/device/…', $redacted);
        $this->assertSame('…C0FFEE', ApnsClient::mask($token));
    }

    /** @return array<string, mixed> */
    private static function json(array $payload): array
    {
        return json_decode((string) json_encode($payload), true);
    }
}

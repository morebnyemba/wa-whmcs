<?php

namespace Tests\Unit;

use App\Logging\RedactSensitiveData;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class RedactSensitiveDataTest extends TestCase
{
    private function process(string $message, array $context = []): LogRecord
    {
        $record = new LogRecord(new DateTimeImmutable, 'test', Level::Info, $message, $context);

        return (new RedactSensitiveData)($record);
    }

    public function test_masks_international_phone_numbers_in_the_message(): void
    {
        $out = $this->process('Sending to +263771234123 now');

        $this->assertSame('Sending to +2637****123 now', $out->message);
    }

    public function test_masks_bare_digit_phone_numbers_and_spaced_numbers(): void
    {
        $this->assertSame('wa_id 2637****123', $this->process('wa_id 263771234123')->message);
        $this->assertStringNotContainsString('771 234', $this->process('call +263 771 234 123')->message);
    }

    public function test_masks_emails(): void
    {
        $this->assertSame('client j***@example.com', $this->process('client jane.doe@example.com')->message);
    }

    public function test_does_not_touch_short_numbers_like_ids_and_amounts(): void
    {
        $this->assertSame('invoice 12345 total 100.00', $this->process('invoice 12345 total 100.00')->message);
    }

    public function test_drops_bodies_tokens_and_secrets_at_any_depth(): void
    {
        $out = $this->process('x', [
            'body' => 'Hello, your password is hunter2',
            'Authorization' => 'Bearer EAAG...',
            'meta' => ['access_token' => 'EAAG...', 'nested' => ['secret' => 's', 'text' => 't']],
            'message_uuid' => '9b2f-uuid',
            'phone' => '+263771234123',
        ]);

        $c = $out->context;
        $this->assertSame(RedactSensitiveData::REDACTED, $c['body']);
        $this->assertSame(RedactSensitiveData::REDACTED, $c['Authorization']);
        $this->assertSame(RedactSensitiveData::REDACTED, $c['meta']['access_token']);
        $this->assertSame(RedactSensitiveData::REDACTED, $c['meta']['nested']['secret']);
        $this->assertSame(RedactSensitiveData::REDACTED, $c['meta']['nested']['text']);
        $this->assertSame('9b2f-uuid', $c['message_uuid']);
        $this->assertSame('+2637****123', $c['phone']);
    }
}

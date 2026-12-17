<?php

namespace Tests\Unit;

use App\Domain\WhatsApp\ErrorClassifier;
use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\GatewayException;
use PHPUnit\Framework\TestCase;

class FakeGatewayTest extends TestCase
{
    public function test_accepts_with_deterministic_wamids_and_records_sends(): void
    {
        $a = new FakeGateway;
        $b = new FakeGateway;

        $r1 = $a->sendTemplate('pn', '+263771234123', 'invoice_paid', 'en_US', [], 'uuid-1');
        $r2 = $b->sendTemplate('pn', '+263771234123', 'invoice_paid', 'en_US', [], 'uuid-1');

        $this->assertTrue($r1->isAccepted());
        $this->assertSame($r1->wamid, $r2->wamid);
        $this->assertSame(FakeGateway::wamidFor('uuid-1', 1), $r1->wamid);
        $a->assertSentCount(1);
        $a->assertSentTo('263771234123', 'template');
        $this->assertSame('uuid-1', $a->sent[0]['biz_opaque_callback_data']);
    }

    public function test_failure_injection_is_consumed_in_order(): void
    {
        $fake = (new FakeGateway)->timeoutAfterWrite()->timeoutBeforeWrite()->failNextSendWithCode(132015);

        $this->assertSame(ErrorClassifier::CLASS_UNKNOWN_OUTCOME, $fake->sendText('pn', '1', 'x', 'u')->outcome());
        $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $fake->sendText('pn', '1', 'x', 'u')->outcome());
        $this->assertSame(ErrorClassifier::CLASS_TERMINAL, $fake->sendText('pn', '1', 'x', 'u')->outcome());
        $this->assertTrue($fake->sendText('pn', '1', 'x', 'u')->isAccepted());
        $fake->assertSentCount(4);
    }

    public function test_non_send_calls_and_media(): void
    {
        $fake = (new FakeGateway)
            ->setTemplates('waba', [['name' => 't']])
            ->setPhoneNumbers('waba', [['id' => 'pn', 'quality_rating' => 'GREEN']])
            ->addMedia('m1', 'foo');

        $this->assertSame([['name' => 't']], $fake->listTemplates('waba'));
        $this->assertSame('GREEN', $fake->phoneInfo('pn')['quality_rating']);
        $info = $fake->getMedia('m1');
        $path = tempnam(sys_get_temp_dir(), 'wagw');
        $this->assertSame(3, $fake->downloadMedia($info['url'], $path, 10));
        @unlink($path);

        $fake->failNextCall(ErrorClassifier::CLASS_AUTH, 190);
        $this->expectException(GatewayException::class);
        $fake->listTemplates('waba');
    }
}

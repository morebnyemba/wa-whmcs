<?php

namespace Tests\Unit;

use App\Domain\Conversations\Inbox;
use Tests\TestCase;

/** WhatsApp *bold* is shown as bold in the thread, and nothing else in a message can turn into HTML. */
class WhatsappHtmlTest extends TestCase
{
    public function test_bold_markers_become_strong_and_everything_is_escaped(): void
    {
        $this->assertSame('<strong>Invoice:</strong> INV-1', Inbox::whatsappHtml('*Invoice:* INV-1'));
        $this->assertSame("Hello\n<strong>Due date:</strong> 2026-12-31", Inbox::whatsappHtml("Hello\n*Due date:* 2026-12-31"));
        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', Inbox::whatsappHtml('<script>alert(1)</script>'));
        $this->assertSame('<strong>&lt;img src=x onerror=1&gt;</strong>', Inbox::whatsappHtml('*<img src=x onerror=1>*'));
    }

    public function test_stray_asterisks_are_left_alone(): void
    {
        $this->assertSame('2*3*4 and a * b *', Inbox::whatsappHtml('2*3*4 and a * b *'));
        $this->assertSame('**', Inbox::whatsappHtml('**'));
        $this->assertSame('', Inbox::whatsappHtml(null));
    }

    public function test_previews_drop_bold_markers_and_collapse_whitespace(): void
    {
        $this->assertSame('Hello Kuda, Ticket: ACM-1 Subject: SSL', Inbox::plainPreview("Hello Kuda,\n\n*Ticket:* ACM-1\n*Subject:* SSL"));
        $this->assertSame('2*3*4', Inbox::plainPreview('2*3*4'));
    }
}

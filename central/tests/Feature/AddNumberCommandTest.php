<?php

namespace Tests\Feature;

use App\Domain\WhatsApp\FakeGateway;
use App\Domain\WhatsApp\WhatsAppGateway;
use App\Domain\WhatsApp\WhatsappNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AddNumberCommandTest extends TestCase
{
    use RefreshDatabase;

    private FakeGateway $fake;

    protected function setUp(): void
    {
        parent::setUp();
        config(['wagw.meta.waba_id' => '100000000000001']);
        $this->fake = (new FakeGateway)->setPhoneNumbers('100000000000001', [
            ['id' => '200000000000001', 'display_phone_number' => '+263 77 000 0000', 'verified_name' => 'Acme Support', 'quality_rating' => 'GREEN'],
        ]);
        $this->app->instance(WhatsAppGateway::class, $this->fake);
    }

    public function test_it_lists_the_numbers_on_the_waba(): void
    {
        $this->artisan('wagw:number:add')->expectsOutputToContain('200000000000001')->assertSuccessful();
        $this->assertSame(0, WhatsappNumber::query()->count());
    }

    public function test_it_registers_a_shared_number_and_updates_it_on_rerun(): void
    {
        $this->artisan('wagw:number:add', ['phone_number_id' => '200000000000001'])->assertSuccessful();
        $n = WhatsappNumber::query()->sole();
        $this->assertSame('+263 77 000 0000', $n->display_phone_number);
        $this->assertSame('Acme Support', $n->label);
        $this->assertNull($n->installation_id);
        $this->assertSame('GREEN', $n->quality_rating);

        $this->artisan('wagw:number:add', ['phone_number_id' => '200000000000001', '--label' => 'Shared support number'])->assertSuccessful();
        $this->assertSame('Shared support number', WhatsappNumber::query()->sole()->label);
    }

    public function test_it_refuses_a_number_that_is_not_on_the_waba_or_an_unknown_installation(): void
    {
        $this->artisan('wagw:number:add', ['phone_number_id' => '999'])->assertFailed();
        $this->artisan('wagw:number:add', ['phone_number_id' => '200000000000001', '--installation' => 42])->assertFailed();
        $this->assertSame(0, WhatsappNumber::query()->count());
    }
}

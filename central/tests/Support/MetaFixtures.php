<?php

namespace Tests\Support;

use App\Domain\WhatsApp\CloudApiGateway;
use App\Domain\WhatsApp\ErrorClassifier;

/** Recorded Meta payloads (tests/Fixtures/meta) and a CloudApiGateway wired for Http::fake. */
trait MetaFixtures
{
    /** @return array<string, mixed> */
    protected function metaFixture(string $name): array
    {
        $json = file_get_contents(dirname(__DIR__).'/Fixtures/meta/'.$name.'.json');

        return json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
    }

    protected function cloudGateway(?string $token = 'test-token', string $version = 'v27.0'): CloudApiGateway
    {
        return new CloudApiGateway(new ErrorClassifier, $token, $version);
    }
}

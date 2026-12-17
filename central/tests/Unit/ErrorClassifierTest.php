<?php

namespace Tests\Unit;

use App\Domain\WhatsApp\ErrorClassifier;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ErrorClassifierTest extends TestCase
{
    /** @return array<string, array{0: ?int, 1: ?int, 2: string}> */
    public static function codes(): array
    {
        return [
            'throughput 130429' => [130429, 400, ErrorClassifier::CLASS_RETRYABLE],
            'throughput upgrade 131057' => [131057, 400, ErrorClassifier::CLASS_RETRYABLE],
            'token 190' => [190, 401, ErrorClassifier::CLASS_AUTH],
            'permission 200' => [200, 403, ErrorClassifier::CLASS_AUTH],
            'permission 299' => [299, 400, ErrorClassifier::CLASS_AUTH],
            'messaging limit' => [131048, 400, ErrorClassifier::CLASS_MESSAGING_LIMIT],
            'invalid recipient' => [131026, 400, ErrorClassifier::CLASS_TERMINAL],
            're-engagement' => [131047, 400, ErrorClassifier::CLASS_TERMINAL],
            'template paused' => [132015, 400, ErrorClassifier::CLASS_TERMINAL],
            'template disabled' => [132016, 400, ErrorClassifier::CLASS_TERMINAL],
            'param mismatch' => [132000, 400, ErrorClassifier::CLASS_TERMINAL],
            'unknown code on 5xx' => [999999, 503, ErrorClassifier::CLASS_RETRYABLE],
            'unknown code on 400' => [999999, 400, ErrorClassifier::CLASS_TERMINAL],
            'no code, 429' => [null, 429, ErrorClassifier::CLASS_RETRYABLE],
            'no code, 502' => [null, 502, ErrorClassifier::CLASS_RETRYABLE],
            'no code, 401' => [null, 401, ErrorClassifier::CLASS_AUTH],
            'status webhook code without http' => [131026, null, ErrorClassifier::CLASS_TERMINAL],
        ];
    }

    #[DataProvider('codes')]
    public function test_codes_map_to_classes(?int $code, ?int $http, string $class): void
    {
        $this->assertSame($class, (new ErrorClassifier)->classifyCode($code, $http));
    }

    public function test_response_classification_reads_meta_error_fields(): void
    {
        $e = (new ErrorClassifier)->classifyResponse(400, ['error' => [
            'message' => '(#132001) Template name does not exist in the translation',
            'code' => 132001, 'error_subcode' => 2494073,
            'error_data' => ['details' => 'template name (x) does not exist in en_US'],
            'fbtrace_id' => 'trace',
        ]], 'Wed, 21 Oct 2099 07:28:00 GMT');

        $this->assertSame(ErrorClassifier::CLASS_TERMINAL, $e->class);
        $this->assertSame(132001, $e->code);
        $this->assertSame(2494073, $e->subcode);
        $this->assertSame('template name (x) does not exist in en_US', $e->details);
        $this->assertSame('trace', $e->fbtraceId);
        $this->assertGreaterThan(0, $e->retryAfterSeconds);
        $this->assertSame('terminal', $e->toArray()['class']);
    }

    public function test_non_json_error_body_still_classifies_by_status(): void
    {
        $e = (new ErrorClassifier)->classifyResponse(502, null);

        $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $e->class);
        $this->assertSame('HTTP 502', $e->title);
    }

    public function test_connect_timeout_versus_operation_timeout(): void
    {
        $c = new ErrorClassifier;
        $req = new Request('POST', 'https://graph.facebook.com/v27.0/1/messages');

        $connect = new ConnectionException('cURL error 28: Connection timed out after 5000 ms', 0,
            new ConnectTimeoutException('cURL error 28: Connection timed out after 5000 ms', $req));
        $operation = new ConnectionException('cURL error 28: Operation timed out after 20000 ms', 0,
            new NetworkTimeoutException('cURL error 28: Operation timed out after 20000 ms with 0 bytes received', $req));
        $midResponse = new ResponseTimeoutException('cURL error 28: Operation timed out', $req, new Response(200));

        $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $c->classifyTransport($connect, true)->class);
        $this->assertSame(ErrorClassifier::TRANSPORT_BEFORE_WRITE, $c->classifyTransport($connect, true)->transport);
        $this->assertSame(ErrorClassifier::CLASS_UNKNOWN_OUTCOME, $c->classifyTransport($operation, true)->class);
        $this->assertSame(ErrorClassifier::TRANSPORT_AFTER_WRITE, $c->classifyTransport($operation, true)->transport);
        $this->assertSame(ErrorClassifier::CLASS_UNKNOWN_OUTCOME, $c->classifyTransport($midResponse, true)->class);
        // Reads are idempotent: any transport failure is retryable.
        $this->assertSame(ErrorClassifier::CLASS_RETRYABLE, $c->classifyTransport($operation, false)->class);
    }

    public function test_curl_message_fallback_when_the_exception_type_is_generic(): void
    {
        $c = new ErrorClassifier;

        $this->assertTrue($c->failedBeforeWrite(new RuntimeException('cURL error 7: Failed to connect to graph.facebook.com')));
        $this->assertTrue($c->failedBeforeWrite(new RuntimeException('cURL error 28: Connection timed out after 5001 milliseconds')));
        $this->assertTrue($c->failedBeforeWrite(new RuntimeException('cURL error 28: Resolving timed out after 5000 milliseconds')));
        $this->assertFalse($c->failedBeforeWrite(new RuntimeException('cURL error 28: Operation timed out after 20001 milliseconds')));
        $this->assertFalse($c->failedBeforeWrite(new RuntimeException('cURL error 52: Empty reply from server')));
        $this->assertFalse($c->failedBeforeWrite(new RuntimeException('cURL error 56: Recv failure: Connection reset by peer')));
    }
}

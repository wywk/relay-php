<?php

declare(strict_types=1);

namespace Relay\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Http\CurlTransport;
use Relay\Http\HttpRequest;
use Relay\Http\TransportResolver;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\RelayFactory;

/**
 * CurlTransport network options (proxy / CA / TLS / redirects) and passing
 * them as an array in place of a client through TransportResolver.
 */
final class TransportOptionsTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var string */
    private static string $base = '';

    /** @var string empty when the fixture server is available */
    private static string $unavailable = '';

    public static function setUpBeforeClass(): void
    {
        if (! function_exists('curl_init')) {
            self::$unavailable = 'the curl extension is not loaded';

            return;
        }

        $port = self::freePort();
        if ($port === 0) {
            self::$unavailable = 'could not reserve a local port';

            return;
        }

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', sys_get_temp_dir().'/relay-http-options-server.log', 'a'],
        ];

        $process = @proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/fixtures/http-router.php'],
            $descriptors,
            $pipes
        );
        if (! is_resource($process)) {
            self::$unavailable = 'the PHP built-in server could not be started';

            return;
        }
        self::$server = $process;

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($probe)) {
                fclose($probe);
                self::$base = 'http://127.0.0.1:'.$port;

                return;
            }
            usleep(50000);
        }

        self::$unavailable = 'the PHP built-in server did not accept connections';
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
    }

    protected function setUp(): void
    {
        if (self::$unavailable !== '') {
            $this->markTestSkipped(self::$unavailable);
        }
    }

    public function testFollowRedirectsDefaultsOffAndCanBeEnabled(): void
    {
        $plain = new CurlTransport(5.0);
        $response = $plain->send(new HttpRequest('GET', self::$base.'/redirect'));
        self::assertSame(302, $response->status());
        self::assertSame('/echo', $response->header('location'));

        $following = new CurlTransport(5.0, 10.0, ['follow_redirects' => true, 'max_redirects' => 3]);
        $response = $following->send(new HttpRequest('GET', self::$base.'/redirect'));
        self::assertSame(200, $response->status());
        $payload = json_decode($response->body(), true);
        self::assertIsArray($payload);
        self::assertSame('GET', $payload['method']);
    }

    public function testResolverAcceptsAnOptionsArrayAndExposesNormalizedOptions(): void
    {
        $transport = TransportResolver::resolve([
            'timeout' => 45.0,
            'connect_timeout' => 3.5,
            'verify' => false,
            'follow_redirects' => true,
            'max_redirects' => 2,
            'proxy' => 'http://127.0.0.1:8888',
            'proxy_auth' => 'user:secret',
            'user_agent' => 'relay-test/1.0',
            'curl_options' => [CURLOPT_TCP_KEEPALIVE => 1],
        ], 30.0);

        self::assertInstanceOf(CurlTransport::class, $transport);
        self::assertSame([
            'timeout' => 45.0,
            'connect_timeout' => 3.5,
            'verify' => false,
            'follow_redirects' => true,
            'max_redirects' => 2,
            'proxy' => 'http://127.0.0.1:8888',
            'proxy_auth' => 'user:secret',
            'user_agent' => 'relay-test/1.0',
            'curl_options' => [CURLOPT_TCP_KEEPALIVE => 1],
        ], $transport->options());

        // Defaults and provider timeout fallback.
        $defaults = TransportResolver::resolve([], 12.0);
        self::assertInstanceOf(CurlTransport::class, $defaults);
        self::assertSame([
            'timeout' => 12.0,
            'connect_timeout' => 10.0,
            'verify' => true,
            'follow_redirects' => false,
            'max_redirects' => 5,
        ], $defaults->options());

        // CA bundle path is validated and exposed.
        $pem = tempnam(sys_get_temp_dir(), 'relay_ca_');
        self::assertIsString($pem);
        file_put_contents($pem, "-----BEGIN CERTIFICATE-----\n");
        try {
            $withCa = new CurlTransport(5.0, 10.0, ['ca_bundle' => $pem]);
            self::assertSame($pem, $withCa->options()['ca_bundle']);
        } finally {
            @unlink($pem);
        }
    }

    public function testProviderAndFactoryAcceptAnOptionsArrayAsClient(): void
    {
        $provider = new OpenAICompatibleProvider(
            'local',
            'sk-test',
            self::$base.'/v1',
            ['timeout' => 5.0, 'follow_redirects' => true]
        );
        $response = $provider->chat(new ChatRequest('mock-model', [Message::user('hi')]));
        self::assertSame('Hello from curl', $response->content);

        $relay = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'local',
                'api_key' => 'sk-test',
                'base_uri' => self::$base.'/v1',
                'client' => ['timeout' => 5.0, 'verify' => true, 'follow_redirects' => true],
            ]],
            'chain' => ['local'],
            'max_retries' => 0,
        ]);
        $response = $relay->chat(['local'], new ChatRequest('mock-model', [Message::user('hi')]));
        self::assertSame('Hello from curl', $response->content);
    }

    public function testInvalidOptionsThrowClearErrors(): void
    {
        $cases = [
            [['bogus' => 1], 'unknown option'],
            [['verify' => 'no'], 'verify'],
            [['follow_redirects' => 'yes'], 'follow_redirects'],
            [['max_redirects' => -1], 'max_redirects'],
            [['max_redirects' => '3'], 'max_redirects'],
            [['proxy' => ''], 'proxy'],
            [['proxy_auth' => ''], 'proxy_auth'],
            [['user_agent' => ''], 'user_agent'],
            [['connect_timeout' => 0], 'connect_timeout'],
            [['ca_bundle' => '/no/such/ca.pem'], 'ca_bundle'],
            [['curl_options' => ['CURLOPT_TIMEOUT' => 1]], 'curl_options'],
            [['timeout' => 0], 'timeout'],
            [['timeout' => 'soon'], 'timeout'],
        ];

        foreach ($cases as $case) {
            list($options, $needle) = $case;
            try {
                TransportResolver::resolve($options);
                self::fail('Expected InvalidArgumentException for '.json_encode($options));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($needle, $e->getMessage());
            }
        }
    }

    private static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            return 0;
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}

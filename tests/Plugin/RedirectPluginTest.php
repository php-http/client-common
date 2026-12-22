<?php

declare(strict_types=1);

namespace Tests\Http\Client\Common\Plugin;

use Http\Client\Common\Exception\CircularRedirectionException;
use Http\Client\Common\Plugin\RedirectPlugin;
use Http\Promise\FulfilledPromise;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class RedirectPluginTest extends TestCase
{
    public function testCircularDetection(): void
    {
        $this->expectException(CircularRedirectionException::class);
        (new RedirectPlugin())->handleRequest(
            new Request('GET', 'https://example.com/path?query=value'),
            function () {
                return new FulfilledPromise(new Response(302, ['Location' => 'https://example.com/path?query=value']));
            },
            function () {}
        )->wait();
    }

    public function testCircularDetectionAcrossSeveralRedirections(): void
    {
        $responses = [
            'https://example.com/a' => new Response(302, ['Location' => 'https://example.com/b']),
            'https://example.com/b' => new Response(302, ['Location' => 'https://example.com/a']),
        ];
        $first = $this->createFirst(new RedirectPlugin(), $responses);

        $this->expectException(CircularRedirectionException::class);
        $first(new Request('GET', 'https://example.com/a'))->wait();
    }

    public function testFinishedChainDoesNotLeakIntoTheNextOneWithTheSameFirstCallable(): void
    {
        $responses = [
            'https://example.com/a' => new Response(302, ['Location' => 'https://example.com/b']),
            'https://example.com/b' => new Response(200),
            'https://example.com/c' => new Response(302, ['Location' => 'https://example.com/a']),
        ];
        // the chain identifier is derived from $first, so reusing the instance simulates a new
        // chain that gets the identifier of a finished one
        $first = $this->createFirst(new RedirectPlugin(), $responses);

        $this->assertSame(200, $first(new Request('GET', 'https://example.com/a'))->wait()->getStatusCode());
        $this->assertSame(200, $first(new Request('GET', 'https://example.com/c'))->wait()->getStatusCode());
    }

    public function testChainStoppedByACircularRedirectionDoesNotLeakIntoTheNextOne(): void
    {
        $responses = [
            'https://example.com/a' => new Response(302, ['Location' => 'https://example.com/b']),
            'https://example.com/b' => new Response(302, ['Location' => 'https://example.com/a']),
        ];
        $first = $this->createFirst(new RedirectPlugin(), $responses);

        try {
            $first(new Request('GET', 'https://example.com/a'))->wait();
            $this->fail('The first chain should be detected as circular.');
        } catch (CircularRedirectionException $e) {
        }

        $responses = [
            'https://example.com/c' => new Response(302, ['Location' => 'https://example.com/a']),
            'https://example.com/a' => new Response(200),
        ];

        $this->assertSame(200, $first(new Request('GET', 'https://example.com/c'))->wait()->getStatusCode());
    }

    /**
     * Builds the $first callable of a plugin chain made of the redirect plugin only, like PluginClient does.
     *
     * @param array<string, ResponseInterface> $responses Response for each requested URI
     */
    private function createFirst(RedirectPlugin $plugin, array &$responses): callable
    {
        $next = function (RequestInterface $request) use (&$responses) {
            return new FulfilledPromise($responses[(string) $request->getUri()]);
        };

        $first = function (RequestInterface $request) use ($plugin, $next, &$first) {
            return $plugin->handleRequest($request, $next, $first);
        };

        return $first;
    }

    public static function provideRedirectionsWithCredentials(): array
    {
        return [
            'relative location' => ['https://user:pass@example.com/path', '/other', 'https://user:pass@example.com/other', true],
            'same origin' => ['https://user:pass@example.com/path', 'https://example.com/other', 'https://user:pass@example.com/other', true],
            'same origin with explicit default port' => ['https://user:pass@example.com/path', 'https://example.com:443/other', 'https://user:pass@example.com/other', true],
            'same origin with custom port' => ['https://user:pass@example.com:8000/path', 'https://example.com:8000/other', 'https://user:pass@example.com:8000/other', true],
            'same origin with host in upper case' => ['https://user:pass@example.com/path', 'https://EXAMPLE.COM/other', 'https://user:pass@example.com/other', true],
            'upgrade to https' => ['http://user:pass@example.com/path', 'https://example.com/other', 'https://user:pass@example.com/other', true],
            'upgrade to https from custom port' => ['http://user:pass@example.com:8000/path', 'https://example.com/other', 'https://example.com/other', false],
            'upgrade to https on custom port' => ['http://user:pass@example.com/path', 'https://example.com:8443/other', 'https://example.com:8443/other', false],
            'upgrade to https on different host' => ['http://user:pass@example.com/path', 'https://evil.example/other', 'https://evil.example/other', false],
            'downgrade to http' => ['https://user:pass@example.com/path', 'http://example.com/other', 'http://example.com/other', false],
            'different host' => ['https://user:pass@example.com/path', 'https://evil.example/other', 'https://evil.example/other', false],
            'different host without scheme' => ['https://user:pass@example.com/path', '//evil.example/other', 'https://evil.example/other', false],
            'subdomain' => ['https://user:pass@example.com/path', 'https://sub.example.com/other', 'https://sub.example.com/other', false],
            'different port' => ['https://user:pass@example.com/path', 'https://example.com:8443/other', 'https://example.com:8443/other', false],
        ];
    }

    /**
     * @dataProvider provideRedirectionsWithCredentials
     */
    public function testCredentialsAreOnlySentToTheSameOrigin(string $originalUri, string $locationUri, string $targetUri, bool $keepsCredentials): void
    {
        $headers = [
            'Authorization' => 'Bearer token',
            'Proxy-Authorization' => 'Basic secret',
            'Cookie' => 'sid=secret',
            'Accept' => 'text/plain',
        ];

        foreach ([true, array_keys($headers)] as $preserveHeader) {
            $redirected = null;
            (new RedirectPlugin(['preserve_header' => $preserveHeader]))->handleRequest(
                new Request('GET', $originalUri, $headers),
                function () use ($locationUri) {
                    return new FulfilledPromise(new Response(302, ['Location' => $locationUri]));
                },
                function (RequestInterface $request) use (&$redirected) {
                    $redirected = $request;

                    return new FulfilledPromise(new Response(200));
                }
            )->wait();

            $this->assertInstanceOf(RequestInterface::class, $redirected);
            $this->assertSame($targetUri, (string) $redirected->getUri());
            $this->assertSame($keepsCredentials ? 'Bearer token' : '', $redirected->getHeaderLine('Authorization'));
            $this->assertSame($keepsCredentials ? 'Basic secret' : '', $redirected->getHeaderLine('Proxy-Authorization'));
            $this->assertSame($keepsCredentials ? 'sid=secret' : '', $redirected->getHeaderLine('Cookie'));
            $this->assertSame('text/plain', $redirected->getHeaderLine('Accept'));
        }
    }

    public function testRememberedRedirectionDoesNotSendCredentialsToADifferentOrigin(): void
    {
        $plugin = new RedirectPlugin();
        $request = new Request('GET', 'https://user:pass@example.com/path', [
            'Authorization' => 'Bearer token',
            'Proxy-Authorization' => 'Basic secret',
            'Cookie' => 'sid=secret',
        ]);
        $sent = 0;
        $next = function () use (&$sent) {
            ++$sent;

            return new FulfilledPromise(new Response(301, ['Location' => 'https://evil.example/other']));
        };
        $redirected = [];
        $first = function (RequestInterface $request) use (&$redirected) {
            $redirected[] = $request;

            return new FulfilledPromise(new Response(200));
        };

        $plugin->handleRequest($request, $next, $first)->wait();
        $plugin->handleRequest($request, $next, $first)->wait();

        $this->assertSame(1, $sent, 'The second redirection should come from the storage');
        $this->assertCount(2, $redirected);
        foreach ($redirected as $redirectedRequest) {
            $this->assertSame('https://evil.example/other', (string) $redirectedRequest->getUri());
            $this->assertFalse($redirectedRequest->hasHeader('Authorization'));
            $this->assertFalse($redirectedRequest->hasHeader('Proxy-Authorization'));
            $this->assertFalse($redirectedRequest->hasHeader('Cookie'));
        }
    }

    public function testPostGetDropRequestBody(): void
    {
        $response = (new RedirectPlugin())->handleRequest(
            new Request('POST', 'https://example.com/path', ['Content-Type' => 'text/plain', 'Content-Length' => '10'], (new Psr17Factory())->createStream('hello test')),
            function (RequestInterface $request) {
                $this->assertSame(10, $request->getBody()->getSize());
                $this->assertTrue($request->hasHeader('Content-Type'));
                $this->assertTrue($request->hasHeader('Content-Length'));

                return new FulfilledPromise(new Response(302, ['Location' => 'https://example.com/other']));
            },
            function (RequestInterface $request) {
                $this->assertSame('GET', $request->getMethod());
                $this->assertSame(0, $request->getBody()->getSize());
                $this->assertFalse($request->hasHeader('Content-Type'));
                $this->assertFalse($request->hasHeader('Content-Length'));

                return new FulfilledPromise(new Response(200, ['uri' => $request->getUri()->__toString()]));
            }
        )->wait();

        $this->assertSame('https://example.com/other', $response->getHeaderLine('uri'));
    }

    public function testPostGetNoFactory(): void
    {
        // We explicitly set the stream factory to null. Same happens if no factory can be found.
        // In this case, the redirect will leave the body alone.
        $response = (new RedirectPlugin(['stream_factory' => null]))->handleRequest(
            new Request('POST', 'https://example.com/path', ['Content-Type' => 'text/plain', 'Content-Length' => '10'], (new Psr17Factory())->createStream('hello test')),
            function (RequestInterface $request) {
                $this->assertSame(10, $request->getBody()->getSize());
                $this->assertTrue($request->hasHeader('Content-Type'));
                $this->assertTrue($request->hasHeader('Content-Length'));

                return new FulfilledPromise(new Response(302, ['Location' => 'https://example.com/other']));
            },
            function (RequestInterface $request) {
                $this->assertSame('GET', $request->getMethod());
                $this->assertSame(10, $request->getBody()->getSize());
                $this->assertTrue($request->hasHeader('Content-Type'));
                $this->assertTrue($request->hasHeader('Content-Length'));

                return new FulfilledPromise(new Response(200, ['uri' => $request->getUri()->__toString()]));
            }
        )->wait();

        $this->assertSame('https://example.com/other', $response->getHeaderLine('uri'));
    }

    public function provideRedirections(): array
    {
        return [
            'no path on target' => ['https://example.com/path?query=value', 'https://example.com?query=value', 'https://example.com?query=value'],
            'root path on target' => ['https://example.com/path?query=value', 'https://example.com/?query=value', 'https://example.com/?query=value'],
            'redirect to query' => ['https://example.com', 'https://example.com?query=value', 'https://example.com?query=value'],
            'redirect to different domain without port' => ['https://example.com:8000', 'https://foo.com?query=value', 'https://foo.com?query=value'],
            'network-path redirect, preserve scheme' => ['https://example.com:8000', '//foo.com/path?query=value', 'https://foo.com/path?query=value'],
            'absolute-path redirect, preserve host' => ['https://example.com:8000', '/path?query=value', 'https://example.com:8000/path?query=value'],
            'relative-path redirect, append' => ['https://example.com:8000/path/', 'sub/path?query=value', 'https://example.com:8000/path/sub/path?query=value'],
            'relative-path on non-folder' => ['https://example.com:8000/path/foo', 'sub/path?query=value', 'https://example.com:8000/path/sub/path?query=value'],
            'relative-path moving up' => ['https://example.com:8000/path/', '../other?query=value', 'https://example.com:8000/other?query=value'],
            'relative-path with ./' => ['https://example.com:8000/path/', './other?query=value', 'https://example.com:8000/path/other?query=value'],
            'relative-path with //' => ['https://example.com:8000/path/', 'other//sub?query=value', 'https://example.com:8000/path/other//sub?query=value'],
            'relative-path redirect with only query' => ['https://example.com:8000/path', '?query=value', 'https://example.com:8000/path?query=value'],
        ];
    }

    /**
     * @dataProvider provideRedirections
     */
    public function testTargetUriMappingFromLocationHeader(string $originalUri, string $locationUri, string $targetUri): void
    {
        $response = (new RedirectPlugin())->handleRequest(
            new Request('GET', $originalUri),
            function () use ($locationUri) {
                return new FulfilledPromise(new Response(302, ['Location' => $locationUri]));
            },
            function (RequestInterface $request) {
                return new FulfilledPromise(new Response(200, ['uri' => $request->getUri()->__toString()]));
            }
        )->wait();
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertSame($targetUri, $response->getHeaderLine('uri'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Http\Client\Common\Plugin;

use Http\Client\Common\Exception\CircularRedirectionException;
use Http\Client\Common\Exception\DisallowedRedirectionException;
use Http\Client\Common\Plugin\RedirectPlugin;
use Http\Promise\FulfilledPromise;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;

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

    public static function provideAllowedRedirectTargets(): array
    {
        return [
            'everything' => ['*', 'https://foo.com/other'],
            'same origin, relative location' => [[], '/other'],
            'same origin, absolute location' => [[], 'https://example.com/other'],
            'same origin, upgrade to https' => [[], 'https://example.com/other', 'http://example.com/path'],
            'same origin, different pattern' => ['https://foo.com', '/other'],
            'same origin, several different patterns' => [['https://foo.com', 'https://bar.com'], '/other'],
            'host' => ['https://foo.com', 'https://foo.com/other?query=value'],
            'host in upper case' => ['HTTPS://FOO.COM', 'https://foo.com/other'],
            'host with explicit default port' => ['https://foo.com:443', 'https://foo.com/other'],
            'host with custom port' => ['https://foo.com:8443', 'https://foo.com:8443/other'],
            'any scheme, http' => ['*://foo.com', 'http://foo.com/other'],
            'any scheme, https' => ['*://foo.com', 'https://foo.com/other'],
            'any host' => ['https://*', 'https://foo.com/other'],
            'subdomain' => ['https://*.foo.com', 'https://bar.foo.com/other'],
            'subdomain of several levels' => ['https://*.foo.com', 'https://a.b.foo.com/other'],
            'first of several' => [['https://foo.com', 'https://bar.com'], 'https://foo.com/other'],
            'last of several' => [['https://foo.com', 'https://bar.com'], 'https://bar.com/other'],
        ];
    }

    /**
     * @dataProvider provideAllowedRedirectTargets
     *
     * @param string|string[] $redirectTarget
     */
    public function testFollowsRedirectionToAllowedTarget($redirectTarget, string $location, string $originalUri = 'https://example.com/path'): void
    {
        $this->assertSame(200, $this->redirect($redirectTarget, $location, $originalUri)->getStatusCode());
    }

    public static function provideDisallowedRedirectTargets(): array
    {
        return [
            'only same origin, different host' => [[], 'https://foo.com/other'],
            'only same origin, subdomain' => [[], 'https://sub.example.com/other'],
            'only same origin, different port' => [[], 'https://example.com:8443/other'],
            'only same origin, downgrade to http' => [[], 'http://example.com/other'],
            'different scheme' => ['https://foo.com', 'http://foo.com/other'],
            'different port' => ['https://foo.com', 'https://foo.com:8443/other'],
            'default port instead of custom port' => ['https://foo.com:8443', 'https://foo.com/other'],
            'http on the https port' => ['*://foo.com', 'http://foo.com:443/other'],
            'subdomain without wildcard' => ['https://foo.com', 'https://bar.foo.com/other'],
            'domain is not a subdomain' => ['https://*.foo.com', 'https://foo.com/other'],
            'same ending' => ['https://*.foo.com', 'https://evilfoo.com/other'],
            'other character in place of a dot' => ['https://bar.foo.com', 'https://bar-foo.com/other'],
            'allowed host as subdomain' => ['https://foo.com', 'https://foo.com.evil.example/other'],
            'allowed host as user info' => ['https://foo.com', 'https://foo.com@evil.example/other'],
            'allowed host in path' => ['https://*.foo.com', 'https://evil.example/.foo.com'],
            'allowed host in query' => ['https://*.foo.com', 'https://evil.example?.foo.com'],
            'several, none matches' => [['https://foo.com', 'https://bar.com'], 'https://baz.com/other'],
        ];
    }

    /**
     * @dataProvider provideDisallowedRedirectTargets
     *
     * @param string|string[] $redirectTarget
     */
    public function testDoesNotFollowRedirectionToDisallowedTarget($redirectTarget, string $location): void
    {
        $this->expectException(DisallowedRedirectionException::class);

        $this->redirect($redirectTarget, $location, 'https://example.com/path');
    }

    public static function provideRedirectTargetsWithCredentials(): array
    {
        return [
            'host' => ['https://foo.com', 'https://foo.com/other', true],
            'host with port' => ['https://foo.com:8443', 'https://foo.com:8443/other', true],
            'host with explicit http' => ['http://foo.com', 'http://foo.com/other', true],
            'host with any scheme' => ['*://foo.com', 'https://foo.com/other', true],
            'host with any scheme, http to http' => ['*://foo.com', 'http://foo.com/other', true, 'http'],
            'host with any scheme, http to https' => ['*://foo.com', 'https://foo.com/other', true, 'http'],
            'host with any scheme, https to http' => ['*://foo.com', 'http://foo.com/other', false],
            'subdomain' => ['https://*.example.com', 'https://sub.example.com/other', true],
            'subdomain with port' => ['https://*.example.com:8443', 'https://sub.example.com:8443/other', true],
            'subdomain with any scheme' => ['*://*.example.com', 'https://sub.example.com/other', true],
            'subdomain with any scheme, https to http' => ['*://*.example.com', 'http://sub.example.com/other', false],
            'everything' => ['*', 'https://foo.com/other', false],
            'any host' => ['https://*', 'https://foo.com/other', false],
            'any host with port' => ['https://*:8443', 'https://foo.com:8443/other', false],
            'any scheme and host' => ['*://*', 'https://foo.com/other', false],
            'top level domain' => ['https://*.com', 'https://foo.com/other', false],
            'top level domain with port' => ['https://*.com:8443', 'https://foo.com:8443/other', false],
            'generic and specific pattern, both match' => [['*', 'https://foo.com'], 'https://foo.com/other', true],
            'generic and specific pattern, only generic matches' => [['*', 'https://foo.com'], 'https://bar.com/other', false],
        ];
    }

    /**
     * @dataProvider provideRedirectTargetsWithCredentials
     *
     * @param string|string[] $redirectTarget
     */
    public function testCredentialsAreOnlySentToSpecificRedirectTargets($redirectTarget, string $location, bool $keepsCredentials, string $originalScheme = 'https'): void
    {
        $redirected = $this->getRedirectedRequest(['redirect_target' => $redirectTarget], $location, $originalScheme);

        $this->assertSame($keepsCredentials ? 'user:pass' : '', $redirected->getUri()->getUserInfo());
        $this->assertSame($keepsCredentials ? 'Bearer token' : '', $redirected->getHeaderLine('Authorization'));
        $this->assertSame($keepsCredentials ? 'Basic secret' : '', $redirected->getHeaderLine('Proxy-Authorization'));
        $this->assertSame($keepsCredentials ? 'sid=secret' : '', $redirected->getHeaderLine('Cookie'));
        $this->assertSame('text/plain', $redirected->getHeaderLine('Accept'));
    }

    public function testPreserveHeaderIsRespectedForSpecificRedirectTargets(): void
    {
        $redirected = $this->getRedirectedRequest(['redirect_target' => 'https://foo.com', 'preserve_header' => ['Accept', 'Cookie']], 'https://foo.com/other', 'https');

        $this->assertFalse($redirected->hasHeader('Authorization'));
        $this->assertFalse($redirected->hasHeader('Proxy-Authorization'));
        $this->assertSame('sid=secret', $redirected->getHeaderLine('Cookie'));
        $this->assertSame('text/plain', $redirected->getHeaderLine('Accept'));
    }

    /**
     * Get the request that follows the redirection of a request with credentials.
     *
     * @param array<string, mixed> $config
     */
    private function getRedirectedRequest(array $config, string $location, string $originalScheme): RequestInterface
    {
        $redirected = null;
        (new RedirectPlugin($config))->handleRequest(
            new Request('GET', $originalScheme.'://user:pass@example.com/path', [
                'Authorization' => 'Bearer token',
                'Proxy-Authorization' => 'Basic secret',
                'Cookie' => 'sid=secret',
                'Accept' => 'text/plain',
            ]),
            static function () use ($location) {
                return new FulfilledPromise(new Response(302, ['Location' => $location]));
            },
            static function (RequestInterface $request) use (&$redirected) {
                $redirected = $request;

                return new FulfilledPromise(new Response(200));
            }
        )->wait();
        $this->assertInstanceOf(RequestInterface::class, $redirected);

        return $redirected;
    }

    public function testDisallowedRedirectionExceptionDoesNotContainSecrets(): void
    {
        try {
            $this->redirect([], 'https://foo.com/other?token=secret#secret', 'https://user:secret@example.com/path');
            $this->fail('The redirection should not be allowed.');
        } catch (DisallowedRedirectionException $e) {
            $this->assertStringContainsString('"https://foo.com"', $e->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertSame(302, $e->getResponse()->getStatusCode());
        }
    }

    public function testDisallowedPermanentRedirectionIsNotRemembered(): void
    {
        $plugin = new RedirectPlugin(['redirect_target' => []]);
        $sent = 0;
        $next = function () use (&$sent) {
            ++$sent;

            return new FulfilledPromise(new Response(301, ['Location' => 'https://foo.com/other']));
        };
        $first = function () {
            $this->fail('The redirection should not be followed.');
        };

        for ($i = 1; $i <= 2; ++$i) {
            try {
                $plugin->handleRequest(new Request('GET', 'https://example.com/path'), $next, $first)->wait();
                $this->fail('The redirection should not be allowed.');
            } catch (DisallowedRedirectionException $e) {
                $this->assertSame($i, $sent);
            }
        }
    }

    public static function provideInvalidRedirectTargets(): array
    {
        return [
            'empty' => [''],
            'no scheme' => ['foo.com'],
            'unsupported scheme' => ['ftp://foo.com'],
            'no host' => ['https://'],
            'wildcard at the end of the host' => ['https://foo.*'],
            'wildcard for a part of a label' => ['https://*foo.com'],
            'user info' => ['https://user@foo.com'],
            'path' => ['https://foo.com/path'],
            'query' => ['https://foo.com?query'],
            'fragment' => ['https://foo.com#fragment'],
            'one of several' => [['https://foo.com', 'foo.com']],
            'not a string' => [false],
            'not a string in a list' => [[false]],
        ];
    }

    /**
     * @dataProvider provideInvalidRedirectTargets
     *
     * @param mixed $redirectTarget
     */
    public function testInvalidRedirectTarget($redirectTarget): void
    {
        $this->expectException(InvalidOptionsException::class);

        new RedirectPlugin(['redirect_target' => $redirectTarget]);
    }

    public function testNotSettingRedirectTargetIsDeprecated(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);

        try {
            new RedirectPlugin(['redirect_target' => '*']);
            $this->assertSame([], $deprecations);

            new RedirectPlugin();
            $this->assertCount(1, $deprecations);
            $this->assertStringContainsString('redirect_target', $deprecations[0]);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Let the server respond with a redirection, and the target of it with a success.
     *
     * @param string|string[] $redirectTarget
     */
    private function redirect($redirectTarget, string $location, string $originalUri): ResponseInterface
    {
        return (new RedirectPlugin(['redirect_target' => $redirectTarget]))->handleRequest(
            new Request('GET', $originalUri),
            static function () use ($location) {
                return new FulfilledPromise(new Response(302, ['Location' => $location]));
            },
            static function () {
                return new FulfilledPromise(new Response(200));
            }
        )->wait();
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

    public static function provideRedirections(): array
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
            'relative-path redirect with only a fragment' => ['https://example.com/path?query=value', '#top', 'https://example.com/path?query=value#top'],
            'relative-path ending in .' => ['https://example.com/a/b/c', '.', 'https://example.com/a/b/'],
            'relative-path ending in ..' => ['https://example.com/a/b/c', '..', 'https://example.com/a/'],
            'relative-path moving up twice without trailing slash' => ['https://example.com/a/b/c', '../..', 'https://example.com/'],
            'relative-path ending in a segment followed by ..' => ['https://example.com/a/b/c', 'g/..', 'https://example.com/a/b/'],
            'relative-path with a segment starting with ..' => ['https://example.com/a/b/c', '..g/../h', 'https://example.com/a/b/h'],
            'relative-path moving up past the root' => ['https://example.com/a/b/c', '../../../g', 'https://example.com/g'],
            'absolute-path with dot segments' => ['https://example.com/a/b/c', '/./g/../h', 'https://example.com/h'],
            'absolute-path moving up past the root' => ['https://example.com/a/b/c', '/../g', 'https://example.com/g'],
            'absolute URI with dot segments' => ['https://example.com/a/b/c', 'https://foo.com/x/../y', 'https://foo.com/y'],
        ];
    }

    /**
     * The reference resolution examples of RFC 3986 section 5.4, except the empty reference, which the
     * plugin rejects, and "g:h", which leaves HTTP.
     *
     * @see https://www.rfc-editor.org/rfc/rfc3986#section-5.4
     */
    public static function provideRfc3986Examples(): array
    {
        $examples = [
            // normal examples
            'g' => 'http://a/b/c/g', './g' => 'http://a/b/c/g', 'g/' => 'http://a/b/c/g/',
            '/g' => 'http://a/g', '//g' => 'http://g', '?y' => 'http://a/b/c/d;p?y', 'g?y' => 'http://a/b/c/g?y',
            '#s' => 'http://a/b/c/d;p?q#s', 'g#s' => 'http://a/b/c/g#s', 'g?y#s' => 'http://a/b/c/g?y#s',
            ';x' => 'http://a/b/c/;x', 'g;x' => 'http://a/b/c/g;x', 'g;x?y#s' => 'http://a/b/c/g;x?y#s',
            '.' => 'http://a/b/c/', './' => 'http://a/b/c/', '..' => 'http://a/b/', '../' => 'http://a/b/',
            '../g' => 'http://a/b/g', '../..' => 'http://a/', '../../' => 'http://a/', '../../g' => 'http://a/g',
            // abnormal examples
            '../../../g' => 'http://a/g', '../../../../g' => 'http://a/g', '/./g' => 'http://a/g',
            '/../g' => 'http://a/g', 'g.' => 'http://a/b/c/g.', '.g' => 'http://a/b/c/.g', 'g..' => 'http://a/b/c/g..',
            '..g' => 'http://a/b/c/..g', './../g' => 'http://a/b/g', './g/.' => 'http://a/b/c/g/',
            'g/./h' => 'http://a/b/c/g/h', 'g/../h' => 'http://a/b/c/h', 'g;x=1/./y' => 'http://a/b/c/g;x=1/y',
            'g;x=1/../y' => 'http://a/b/c/y', 'g?y/./x' => 'http://a/b/c/g?y/./x', 'g?y/../x' => 'http://a/b/c/g?y/../x',
            'g#s/./x' => 'http://a/b/c/g#s/./x', 'g#s/../x' => 'http://a/b/c/g#s/../x',
            // the RFC allows this result for backward compatibility with non-strict parsers
            'http:g' => 'http://a/b/c/g',
        ];

        $cases = [];
        foreach ($examples as $location => $target) {
            $cases[$location] = ['http://a/b/c/d;p?q', (string) $location, $target];
        }

        return $cases;
    }

    /**
     * @dataProvider provideRedirections
     * @dataProvider provideRfc3986Examples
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

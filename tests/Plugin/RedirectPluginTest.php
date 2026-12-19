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

<?php

declare(strict_types=1);

namespace Tests\Http\Client\Common\Plugin;

use Http\Client\Common\Plugin\QueryDefaultsPlugin;
use Http\Client\Promise\HttpFulfilledPromise;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

class QueryDefaultsPluginTest extends TestCase
{
    public function testAddsMissingQueryParameters(): void
    {
        $plugin = new QueryDefaultsPlugin(['foo' => 'bar']);
        $request = new Request('GET', 'https://example.com/?test=true');

        $this->handle($plugin, $request, function (RequestInterface $request) {
            $this->assertSame('test=true&foo=bar', $request->getUri()->getQuery());
        });
    }

    public function testDoesNotOverrideExistingParameters(): void
    {
        $plugin = new QueryDefaultsPlugin(['foo' => 'fooDefault', 'bar' => 'barDefault']);
        $request = new Request('GET', 'https://example.com/?foo=new');

        $this->handle($plugin, $request, function (RequestInterface $request) {
            $this->assertSame('foo=new&bar=barDefault', $request->getUri()->getQuery());
        });
    }

    public function testKeepsExistingQueryUnchanged(): void
    {
        $plugin = new QueryDefaultsPlugin(['foo' => 'bar']);
        $request = new Request('GET', 'https://example.com/?a.b=1&q=x%20y&id=1&id=2&flag');

        $this->handle($plugin, $request, function (RequestInterface $request) {
            $this->assertSame('a.b=1&q=x%20y&id=1&id=2&flag&foo=bar', $request->getUri()->getQuery());
        });
    }

    public function testDoesNotOverrideExistingParameterWithDotInName(): void
    {
        $plugin = new QueryDefaultsPlugin(['a.b' => 'default']);
        $request = new Request('GET', 'https://example.com/?a.b=1');

        $this->handle($plugin, $request, function (RequestInterface $request) {
            $this->assertSame('a.b=1', $request->getUri()->getQuery());
        });
    }

    public function testDoesNotOverrideExistingArrayParameter(): void
    {
        $plugin = new QueryDefaultsPlugin(['filter' => ['x' => 'y'], 'foo' => 'bar']);
        $request = new Request('GET', 'https://example.com/?filter%5Ba%5D=1');

        $this->handle($plugin, $request, function (RequestInterface $request) {
            $this->assertSame('filter%5Ba%5D=1&foo=bar', $request->getUri()->getQuery());
        });
    }

    public function testDoesNotOverrideExistingParameterWithBracketsInDefaultName(): void
    {
        $plugin = new QueryDefaultsPlugin(['filter[x]' => 'default', 'filter[y]' => 'default']);
        $request = new Request('GET', 'https://example.com/?filter%5Bx%5D=1');

        $this->handle($plugin, $request, function (RequestInterface $request) {
            $this->assertSame('filter%5Bx%5D=1&filter%5By%5D=default', $request->getUri()->getQuery());
        });
    }

    /**
     * @dataProvider provideQueriesWithSpaceInName
     */
    public function testDoesNotOverrideExistingParameterWithSpaceInName(string $query): void
    {
        $plugin = new QueryDefaultsPlugin(['my param' => 'default']);
        $request = new Request('GET', 'https://example.com/?'.$query);

        $this->handle($plugin, $request, function (RequestInterface $request) use ($query) {
            $this->assertSame($query, $request->getUri()->getQuery());
        });
    }

    public static function provideQueriesWithSpaceInName(): array
    {
        return [
            'encoded as +' => ['my+param=1'],
            'encoded as %20' => ['my%20param=1'],
        ];
    }

    public function testSeparatesDefaultsWithAmpersandRegardlessOfPhpConfiguration(): void
    {
        $plugin = new QueryDefaultsPlugin(['foo' => '1', 'bar' => '2']);
        $request = new Request('GET', 'https://example.com/?test=true');

        $previous = ini_set('arg_separator.output', ';');
        try {
            $this->handle($plugin, $request, function (RequestInterface $request) {
                $this->assertSame('test=true&foo=1&bar=2', $request->getUri()->getQuery());
            });
        } finally {
            ini_set('arg_separator.output', $previous);
        }
    }

    private function handle(QueryDefaultsPlugin $plugin, RequestInterface $request, callable $assert): void
    {
        $plugin->handleRequest(
            $request,
            function (RequestInterface $request) use ($assert) {
                $assert($request);

                return new HttpFulfilledPromise(new Response());
            },
            static function () {
                return new HttpFulfilledPromise(new Response());
            }
        )->wait();
    }
}

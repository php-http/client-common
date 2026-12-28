<?php

declare(strict_types=1);

namespace Tests\Http\Client\Common\Plugin;

use Http\Client\Common\Plugin\CookiePlugin;
use Http\Client\Exception\TransferException;
use Http\Client\Promise\HttpFulfilledPromise;
use Http\Client\Promise\HttpRejectedPromise;
use Http\Message\Cookie;
use Http\Message\CookieJar;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class CookiePluginTest extends TestCase
{
    public function testLoadsCookie(): void
    {
        $jar = new CookieJar();
        $jar->addCookie(new Cookie('name', 'value', 86400, 'test.com'));

        $plugin = new CookiePlugin($jar);

        $this->assertCookieHeader('name=value', $plugin, new Request('GET', 'http://test.com/'));
    }

    public function testCombinesMultipleCookies(): void
    {
        $jar = new CookieJar();
        $jar->addCookie(new Cookie('name', 'value', 86400, 'test.com'));
        $jar->addCookie(new Cookie('name2', 'value2', 86400, 'test.com'));

        $plugin = new CookiePlugin($jar);

        $this->assertCookieHeader('name=value; name2=value2', $plugin, new Request('GET', 'http://test.com/'));
    }

    public function testSkipsExpiredCookies(): void
    {
        $jar = new CookieJar();
        $jar->addCookie(new Cookie('name', 'value', null, 'test.com', '/', false, false, new \DateTime('-1 day')));

        $plugin = new CookiePlugin($jar);

        $this->assertNoCookieHeader($plugin, new Request('GET', 'http://test.com/'));
    }

    public function testSkipsMismatchedDomain(): void
    {
        $jar = new CookieJar();
        $jar->addCookie(new Cookie('name', 'value', 86400, 'test2.com'));

        $plugin = new CookiePlugin($jar);

        $this->assertNoCookieHeader($plugin, new Request('GET', 'http://test.com/'));
    }

    public function testSkipsHackishDomains(): void
    {
        $jar = new CookieJar();
        $jar->addCookie(new Cookie('name', 'value', 86400, 'test.com'));

        $plugin = new CookiePlugin($jar);

        foreach (['hacktest.com', 'test.com.hacked.org'] as $domain) {
            $this->assertNoCookieHeader($plugin, new Request('GET', 'http://'.$domain.'/'));
        }
    }

    public function testLoadsCookieOnSubdomain(): void
    {
        $jar = new CookieJar();
        $jar->addCookie(new Cookie('name', 'value', 86400, 'test.com'));

        $plugin = new CookiePlugin($jar);

        $this->assertCookieHeader('name=value', $plugin, new Request('GET', 'http://www.test.com/'));
    }

    public function testSkipsPathMismatch(): void
    {
        $jar = new CookieJar();
        $jar->addCookie(new Cookie('name', 'value', 86400, 'test.com', '/sub'));
        $plugin = new CookiePlugin($jar);

        $this->assertNoCookieHeader($plugin, new Request('GET', 'http://test.com/'));
    }

    public function testSkipsSecureCookieOnHttp(): void
    {
        $jar = new CookieJar();
        $jar->addCookie(new Cookie('name', 'value', 86400, 'test.com', null, true));

        $plugin = new CookiePlugin($jar);

        $this->assertNoCookieHeader($plugin, new Request('GET', 'http://test.com/'));
    }

    public function testLoadsSecureCookieOnHttps(): void
    {
        $jar = new CookieJar();
        $jar->addCookie(new Cookie('name', 'value', 86400, 'test.com', null, true));

        $plugin = new CookiePlugin($jar);

        $this->assertCookieHeader('name=value', $plugin, new Request('GET', 'https://test.com/'));
    }

    public function testStoresCookieFromResponse(): void
    {
        $jar = new CookieJar();
        $plugin = new CookiePlugin($jar);

        $response = new Response(200, [
            'Set-Cookie' => ['cookie=value; expires=Tue, 31-Mar-99 07:42:12 GMT; Max-Age=60; path=/; domain=test.com; secure; HttpOnly'],
        ]);

        $promise = $plugin->handleRequest(
            new Request('GET', 'http://test.com/'),
            function () use ($response) {
                return new HttpFulfilledPromise($response);
            },
            static function () {
            }
        );

        $this->assertInstanceOf(ResponseInterface::class, $promise->wait());
        $this->assertNotEmpty($jar->getCookies());
    }

    public static function provideAllowedDomains(): array
    {
        return [
            'no domain' => ['www.example.com', '', 'www.example.com'],
            'same host' => ['www.example.com', '; Domain=www.example.com', 'www.example.com'],
            'same host in upper case' => ['www.example.com', '; Domain=WWW.EXAMPLE.COM', 'www.example.com'],
            'parent domain' => ['www.example.com', '; Domain=example.com', 'example.com'],
            'parent domain with leading dot' => ['www.example.com', '; Domain=.example.com', 'example.com'],
            'parent domain of several levels' => ['a.b.example.com', '; Domain=example.com', 'example.com'],
            'host without a dot' => ['localhost', '; Domain=localhost', 'localhost'],
            'IP address' => ['127.0.0.1', '; Domain=127.0.0.1', '127.0.0.1'],
            'domain without value' => ['www.example.com', '; Domain', 'www.example.com'],
            'domain with empty value' => ['www.example.com', '; Domain=', 'www.example.com'],
            'domain with only a dot' => ['www.example.com', '; Domain=.', 'www.example.com'],
            'domain without value, host with trailing dot' => ['attacker.com.', '; Domain', 'attacker.com.'],
            'domain with empty value, host with trailing dot' => ['attacker.com.', '; Domain=', 'attacker.com.'],
        ];
    }

    /**
     * @dataProvider provideAllowedDomains
     */
    public function testStoresCookieForAllowedDomain(string $host, string $domainAttribute, string $expectedDomain): void
    {
        $cookies = $this->receiveCookie($host, $domainAttribute)->getCookies();

        $this->assertCount(1, $cookies);
        $this->assertSame($expectedDomain, $cookies[0]->getDomain());
    }

    public static function provideForeignDomains(): array
    {
        return [
            'other domain' => ['attacker.com', '; Domain=example.com'],
            'other character in place of a dot' => ['www-example.com', '; Domain=www.example.com'],
            'other character in place of a dot, on subdomain' => ['foo.www-example.com', '; Domain=www.example.com'],
            'same ending' => ['myexample.com', '; Domain=example.com'],
            'subdomain' => ['example.com', '; Domain=www.example.com'],
            'regular expression' => ['attacker.com', '; Domain=example.com|attacker.com'],
            'invalid regular expression' => ['attacker.com', '; Domain=(attacker.com'],
            'top level domain' => ['attacker.com', '; Domain=com'],
            'top level domain with trailing dot' => ['attacker.com.', '; Domain=com.'],
            'part of an IP address' => ['127.0.0.1', '; Domain=0.0.1'],
        ];
    }

    /**
     * @dataProvider provideForeignDomains
     */
    public function testIgnoresCookieForForeignDomain(string $host, string $domainAttribute): void
    {
        $this->assertCount(0, $this->receiveCookie($host, $domainAttribute)->getCookies());
    }

    public function testDoesNotSendCookieWithEmptyDomainToOtherHosts(): void
    {
        foreach (['; Domain', '; Domain=', '; Domain=.'] as $domainAttribute) {
            $plugin = new CookiePlugin($this->receiveCookie('attacker.com.', $domainAttribute));

            $this->assertNoCookieHeader($plugin, new Request('GET', 'https://www.example.com/'));
        }
    }

    public function testThrowsOnInvalidExpiresDate(): void
    {
        $jar = new CookieJar();
        $plugin = new CookiePlugin($jar);

        $response = new Response(200, [
            'Set-Cookie' => ['cookie=value; expires=i-am-an-invalid-date;'],
        ]);

        $promise = $plugin->handleRequest(
            new Request('GET', 'http://test.com/'),
            function () use ($response) {
                return new HttpFulfilledPromise($response);
            },
            static function () {
            }
        );

        $this->assertInstanceOf(HttpRejectedPromise::class, $promise);
        $this->expectException(TransferException::class);
        $promise->wait();
    }

    /**
     * Get the cookie jar after the host responded with a cookie.
     */
    private function receiveCookie(string $host, string $domainAttribute): CookieJar
    {
        $jar = new CookieJar();
        (new CookiePlugin($jar))->handleRequest(
            new Request('GET', 'https://'.$host.'/'),
            static function () use ($domainAttribute) {
                return new HttpFulfilledPromise(new Response(200, ['Set-Cookie' => 'name=value'.$domainAttribute]));
            },
            static function () {
            }
        )->wait();

        return $jar;
    }

    private function assertCookieHeader(string $expected, CookiePlugin $plugin, RequestInterface $request): void
    {
        $plugin->handleRequest(
            $request,
            function (RequestInterface $request) use ($expected) {
                $this->assertSame($expected, $request->getHeaderLine('Cookie'));

                return new HttpFulfilledPromise(new Response());
            },
            static function () {
                return new HttpFulfilledPromise(new Response());
            }
        )->wait();
    }

    private function assertNoCookieHeader(CookiePlugin $plugin, RequestInterface $request): void
    {
        $plugin->handleRequest(
            $request,
            function (RequestInterface $request) {
                $this->assertFalse($request->hasHeader('Cookie'));

                return new HttpFulfilledPromise(new Response());
            },
            static function () {
                return new HttpFulfilledPromise(new Response());
            }
        )->wait();
    }
}

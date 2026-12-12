<?php

declare(strict_types=1);

namespace Tests\Http\Client\Common\Plugin;

use Http\Client\Common\Plugin\DecoderPlugin;
use Http\Client\Promise\HttpFulfilledPromise;
use Http\Message\Encoding\DechunkStream;
use Http\Message\Encoding\DecompressStream;
use Http\Message\Encoding\GzipDecodeStream;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class DecoderPluginTest extends TestCase
{
    public function testDecodesChunkedResponses(): void
    {
        $plugin = new DecoderPlugin();
        $request = $this->createMock(RequestInterface::class);
        $response = $this->createMock(ResponseInterface::class);
        $stream = $this->createMock(StreamInterface::class);

        $expectedHeaders = ['Accept-Encoding', 'TE'];
        $request->expects($this->exactly(2))
            ->method('withHeader')
            ->willReturnCallback(function (string $name, $value) use (&$expectedHeaders, $request) {
                $this->assertSame(array_shift($expectedHeaders), $name);
                $this->assertIsArray($value);
                if ('TE' === $name) {
                    $this->assertContains('chunked', $value);
                }

                return $request;
            });

        $response->expects($this->exactly(2))
            ->method('hasHeader')
            ->willReturnCallback($this->expectHeaderChecks(['Transfer-Encoding' => true, 'Content-Encoding' => false]));
        $response->expects($this->once())->method('getHeader')->with('Transfer-Encoding')->willReturn(['chunked']);
        $response->expects($this->once())->method('getBody')->willReturn($stream);
        $response->expects($this->once())->method('withBody')->with($this->isInstanceOf(DechunkStream::class))->willReturnSelf();
        $response->expects($this->once())->method('withoutHeader')->with('Transfer-Encoding')->willReturnSelf();

        $plugin->handleRequest(
            $request,
            function () use ($response) {
                return new HttpFulfilledPromise($response);
            },
            static function () {
            }
        )->wait();
    }

    public function testDecodesGzipResponses(): void
    {
        $plugin = new DecoderPlugin();
        $request = $this->mockRequestWithHeaders();
        $response = $this->createMock(ResponseInterface::class);
        $stream = $this->createMock(StreamInterface::class);

        $response->expects($this->exactly(2))
            ->method('hasHeader')
            ->willReturnCallback($this->expectHeaderChecks(['Transfer-Encoding' => false, 'Content-Encoding' => true]));
        $response->expects($this->once())->method('getHeader')->with('Content-Encoding')->willReturn(['gzip']);
        $response->expects($this->once())->method('getBody')->willReturn($stream);
        $response->expects($this->once())->method('withBody')->with($this->isInstanceOf(GzipDecodeStream::class))->willReturnSelf();
        $response->expects($this->once())->method('withoutHeader')->with('Content-Encoding')->willReturnSelf();

        $plugin->handleRequest(
            $request,
            function () use ($response) {
                return new HttpFulfilledPromise($response);
            },
            static function () {
            }
        )->wait();
    }

    public function testDecodesDeflateResponses(): void
    {
        $plugin = new DecoderPlugin();
        $request = $this->mockRequestWithHeaders();
        $response = $this->createMock(ResponseInterface::class);
        $stream = $this->createMock(StreamInterface::class);

        $response->expects($this->exactly(2))
            ->method('hasHeader')
            ->willReturnCallback($this->expectHeaderChecks(['Transfer-Encoding' => false, 'Content-Encoding' => true]));
        $response->expects($this->once())->method('getHeader')->with('Content-Encoding')->willReturn(['deflate']);
        $response->expects($this->once())->method('getBody')->willReturn($stream);
        $response->expects($this->once())->method('withBody')->with($this->isInstanceOf(DecompressStream::class))->willReturnSelf();
        $response->expects($this->once())->method('withoutHeader')->with('Content-Encoding')->willReturnSelf();

        $plugin->handleRequest(
            $request,
            function () use ($response) {
                return new HttpFulfilledPromise($response);
            },
            static function () {
            }
        )->wait();
    }

    public function testSkipsContentEncodingWhenDisabled(): void
    {
        $plugin = new DecoderPlugin(['use_content_encoding' => false]);
        $request = $this->createMock(RequestInterface::class);
        $response = new Response();

        $request->expects($this->once())
            ->method('withHeader')
            ->with($this->equalTo('TE'), $this->callback(function (array $encodings) {
                $this->assertContains('chunked', $encodings);

                return true;
            }))
            ->willReturnSelf();

        $plugin->handleRequest(
            $request,
            function () use ($response) {
                return new HttpFulfilledPromise($response);
            },
            static function () {
            }
        )->wait();
    }

    private function mockRequestWithHeaders(): RequestInterface
    {
        $request = $this->createMock(RequestInterface::class);
        $expectedHeaders = ['Accept-Encoding', 'TE'];
        $request->expects($this->exactly(2))
            ->method('withHeader')
            ->willReturnCallback(function (string $name, $value) use (&$expectedHeaders, $request) {
                $this->assertSame(array_shift($expectedHeaders), $name);
                $this->assertIsArray($value);

                return $request;
            });

        return $request;
    }

    /**
     * Returns a hasHeader() callback that expects the given header names in order and answers with the mapped value.
     *
     * @param array<string, bool> $checks
     */
    private function expectHeaderChecks(array $checks): \Closure
    {
        return function (string $name) use (&$checks): bool {
            $this->assertSame(array_key_first($checks), $name);

            return array_shift($checks);
        };
    }
}

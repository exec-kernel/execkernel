<?php

declare(strict_types=1);

use ExecKernel\Client\GuzzleTransport;
use ExecKernel\Config\Config;
use ExecKernel\Exceptions\ExecKernelConnectionException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

final class GuzzleTransportTest extends TestCase
{
    public function testPsr18TransportBuildsRequest(): void
    {
        $response = new SimpleResponse(200, new SimpleStream('{"ok":true}'));
        $client = new RecordingClient($response);
        $transport = new GuzzleTransport(
            new Config('https://example.com'),
            $client,
            new SimpleRequestFactory(),
            new SimpleStreamFactory()
        );

        $result = $transport->request(
            'POST',
            '/execkernel/session/start',
            ['flow' => 'demo'],
            ['Content-Type' => 'application/json', 'X-Test' => 'yes']
        );

        $this->assertSame(200, $result['status']);
        $this->assertSame(['ok' => true], $result['body']);
        $this->assertNotNull($client->lastRequest);
        $this->assertSame('POST', $client->lastRequest->getMethod());
        $this->assertSame('https://example.com/execkernel/session/start', (string) $client->lastRequest->getUri());
        $this->assertSame('application/json', $client->lastRequest->getHeaderLine('Content-Type'));
        $this->assertSame('yes', $client->lastRequest->getHeaderLine('X-Test'));
        $this->assertSame('{"flow":"demo"}', (string) $client->lastRequest->getBody());
    }

    public function testTransportWrapsClientExceptions(): void
    {
        $transport = new GuzzleTransport(
            new Config('https://example.com'),
            new RecordingClient(new SimpleResponse(500, new SimpleStream('')), new RuntimeException('boom')),
            new SimpleRequestFactory(),
            new SimpleStreamFactory()
        );

        $this->expectException(ExecKernelConnectionException::class);
        $this->expectExceptionMessage('Unable to contact ExecKernel service');
        $transport->request('POST', '/execkernel/session/start', ['flow' => 'demo']);
    }
}

final class RecordingClient implements ClientInterface
{
    public ?RequestInterface $lastRequest = null;

    public function __construct(
        private readonly ResponseInterface $response,
        private readonly ?Throwable $throwable = null
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->lastRequest = $request;

        if ($this->throwable !== null) {
            throw $this->throwable;
        }

        return $this->response;
    }
}

final class SimpleRequestFactory implements RequestFactoryInterface
{
    public function createRequest(string $method, $uri): RequestInterface
    {
        return new SimpleRequest($method, new SimpleUri((string) $uri));
    }
}

final class SimpleStreamFactory implements StreamFactoryInterface
{
    public function createStream(string $content = ''): StreamInterface
    {
        return new SimpleStream($content);
    }

    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        $resource = @fopen($filename, $mode);
        if ($resource === false) {
            return new SimpleStream('');
        }

        $contents = stream_get_contents($resource);
        fclose($resource);

        return new SimpleStream($contents === false ? '' : $contents);
    }

    public function createStreamFromResource($resource): StreamInterface
    {
        if (!is_resource($resource)) {
            return new SimpleStream('');
        }

        $contents = stream_get_contents($resource);
        return new SimpleStream($contents === false ? '' : $contents);
    }
}

final class SimpleRequest implements RequestInterface
{
    private array $headers;

    public function __construct(
        private string $method,
        private UriInterface $uri,
        array $headers = [],
        private ?StreamInterface $body = null
    ) {
        $this->headers = $headers;
        $this->body = $body ?? new SimpleStream('');
    }

    public function getRequestTarget(): string
    {
        return (string) $this->uri;
    }

    public function withRequestTarget(string $requestTarget): RequestInterface
    {
        $clone = clone $this;
        $clone->uri = new SimpleUri($requestTarget);
        return $clone;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function withMethod(string $method): RequestInterface
    {
        $clone = clone $this;
        $clone->method = $method;
        return $clone;
    }

    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    public function withUri(UriInterface $uri, bool $preserveHost = false): RequestInterface
    {
        $clone = clone $this;
        $clone->uri = $uri;
        return $clone;
    }

    public function getProtocolVersion(): string
    {
        return '1.1';
    }

    public function withProtocolVersion(string $version): MessageInterface
    {
        return $this;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function hasHeader(string $name): bool
    {
        return array_key_exists($name, $this->headers);
    }

    public function getHeader(string $name): array
    {
        if (!$this->hasHeader($name)) {
            return [];
        }

        $value = $this->headers[$name];
        return is_array($value) ? $value : [$value];
    }

    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    public function withHeader(string $name, $value): MessageInterface
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    public function withAddedHeader(string $name, $value): MessageInterface
    {
        $clone = clone $this;
        $existing = $clone->headers[$name] ?? [];
        $existing = is_array($existing) ? $existing : [$existing];
        $additional = is_array($value) ? $value : [$value];
        $clone->headers[$name] = array_merge($existing, $additional);
        return $clone;
    }

    public function withoutHeader(string $name): MessageInterface
    {
        $clone = clone $this;
        unset($clone->headers[$name]);
        return $clone;
    }

    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    public function withBody(StreamInterface $body): MessageInterface
    {
        $clone = clone $this;
        $clone->body = $body;
        return $clone;
    }
}

final class SimpleResponse implements ResponseInterface
{
    public function __construct(private int $statusCode, private StreamInterface $body)
    {
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function withStatus(int $code, string $reasonPhrase = ''): ResponseInterface
    {
        $clone = clone $this;
        $clone->statusCode = $code;
        return $clone;
    }

    public function getReasonPhrase(): string
    {
        return '';
    }

    public function getProtocolVersion(): string
    {
        return '1.1';
    }

    public function withProtocolVersion(string $version): MessageInterface
    {
        return $this;
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function hasHeader(string $name): bool
    {
        return false;
    }

    public function getHeader(string $name): array
    {
        return [];
    }

    public function getHeaderLine(string $name): string
    {
        return '';
    }

    public function withHeader(string $name, $value): MessageInterface
    {
        return $this;
    }

    public function withAddedHeader(string $name, $value): MessageInterface
    {
        return $this;
    }

    public function withoutHeader(string $name): MessageInterface
    {
        return $this;
    }

    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    public function withBody(StreamInterface $body): MessageInterface
    {
        $clone = clone $this;
        $clone->body = $body;
        return $clone;
    }
}

final class SimpleUri implements UriInterface
{
    public function __construct(private string $uri)
    {
    }

    public function getScheme(): string
    {
        return parse_url($this->uri, PHP_URL_SCHEME) ?? '';
    }

    public function getAuthority(): string
    {
        return '';
    }

    public function getUserInfo(): string
    {
        return '';
    }

    public function getHost(): string
    {
        return parse_url($this->uri, PHP_URL_HOST) ?? '';
    }

    public function getPort(): ?int
    {
        return parse_url($this->uri, PHP_URL_PORT);
    }

    public function getPath(): string
    {
        return parse_url($this->uri, PHP_URL_PATH) ?? '';
    }

    public function getQuery(): string
    {
        return parse_url($this->uri, PHP_URL_QUERY) ?? '';
    }

    public function getFragment(): string
    {
        return parse_url($this->uri, PHP_URL_FRAGMENT) ?? '';
    }

    public function withScheme(string $scheme): UriInterface
    {
        return new self($scheme . '://' . $this->getHost());
    }

    public function withUserInfo(string $user, ?string $password = null): UriInterface
    {
        return $this;
    }

    public function withHost(string $host): UriInterface
    {
        return $this;
    }

    public function withPort(?int $port): UriInterface
    {
        return $this;
    }

    public function withPath(string $path): UriInterface
    {
        return $this;
    }

    public function withQuery(string $query): UriInterface
    {
        return $this;
    }

    public function withFragment(string $fragment): UriInterface
    {
        return $this;
    }

    public function __toString(): string
    {
        return $this->uri;
    }
}

final class SimpleStream implements StreamInterface
{
    private int $position = 0;

    public function __construct(private string $contents)
    {
    }

    public function __toString(): string
    {
        return $this->contents;
    }

    public function close(): void
    {
        $this->detach();
    }

    public function detach()
    {
        $this->contents = '';
        $this->position = 0;
        return null;
    }

    public function getSize(): ?int
    {
        return strlen($this->contents);
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= strlen($this->contents);
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if ($whence === SEEK_CUR) {
            $this->position += $offset;
        } elseif ($whence === SEEK_END) {
            $this->position = strlen($this->contents) + $offset;
        } else {
            $this->position = $offset;
        }
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function isWritable(): bool
    {
        return true;
    }

    public function write(string $string): int
    {
        $this->contents .= $string;
        $this->position = strlen($this->contents);
        return strlen($string);
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $data = substr($this->contents, $this->position, $length);
        $this->position += strlen($data);
        return $data;
    }

    public function getContents(): string
    {
        if ($this->position >= strlen($this->contents)) {
            return '';
        }

        $data = substr($this->contents, $this->position);
        $this->position = strlen($this->contents);
        return $data;
    }

    public function getMetadata(?string $key = null)
    {
        $metadata = ['mode' => 'rw'];
        if ($key === null) {
            return $metadata;
        }

        return $metadata[$key] ?? null;
    }
}

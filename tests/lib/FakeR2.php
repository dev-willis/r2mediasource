<?php

namespace R2MediaSource\Tests;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * In-process stand-in for R2's S3 API, used as the S3 client's http_handler.
 *
 * Understands ListObjectsV2 (with small pages, to exercise pagination),
 * HeadObject, GetObject, PutObject, CopyObject, DeleteObject and
 * DeleteObjects on one path-style bucket, and records every request.
 * Anything else gets 501, so unexpected calls (ACLs, bucket checks) show up.
 */
final class FakeR2
{
    /** @var list<RequestInterface> */
    public array $requests = [];
    /** @var array<string, array{body: string, type: string, size: int, modified: int, disposition: ?string}> */
    private array $objects = [];
    /** @var array<string, int> key prefix => HTTP status to fail with */
    private array $failures = [];
    /** @var list<callable(RequestInterface, string): ?int> return a status to fail a request */
    private array $failWhen = [];

    public function __construct(
        public readonly string $host,
        public readonly string $bucket,
        private readonly int $pageSize = 2,
    ) {
    }

    public function put(string $key, string $body = 'x', string $type = 'application/octet-stream', ?int $size = null, int $modified = 1767225600): self
    {
        $this->objects[$key] = ['body' => $body, 'type' => $type, 'size' => $size ?? strlen($body), 'modified' => $modified, 'disposition' => null];
        ksort($this->objects, SORT_STRING);

        return $this;
    }

    /** @return list<string> every stored key, sorted */
    public function keys(string $prefix = ''): array
    {
        return array_values(array_filter(array_keys($this->objects), static fn ($k) => str_starts_with($k, $prefix)));
    }

    /** @return array{body: string, type: string, size: int, modified: int, disposition: ?string}|null */
    public function object(string $key): ?array
    {
        return $this->objects[$key] ?? null;
    }

    /**
     * Fails matching requests: the callable gets the request and its object
     * key and returns an HTTP status, or null to let it through.
     */
    public function failWhen(?callable $rule): self
    {
        $this->failWhen = $rule ? [$rule] : [];

        return $this;
    }

    public function failUnder(string $prefix, int $status): self
    {
        $this->failures[$prefix] = $status;

        return $this;
    }

    public function reset(): void
    {
        $this->requests = [];
    }

    /** @return list<string> e.g. "HEAD photos/a.jpg", "LIST photos/" */
    public function log(): array
    {
        return array_map([$this, 'describe'], $this->requests);
    }

    public function count(string $kind): int
    {
        return count(array_filter($this->log(), static fn ($l) => str_starts_with($l, $kind . ' ')));
    }

    public function __invoke(RequestInterface $request, array $options = []): PromiseInterface
    {
        $this->requests[] = $request;
        $response = $this->respond($request);
        if ($response->getStatusCode() >= 400) {
            // What the SDK's Guzzle handler does for HTTP errors (http_errors on).
            return Create::rejectionFor([
                'exception' => RequestException::create($request, $response),
                'connection_error' => false,
                'response' => $response,
            ]);
        }

        return Create::promiseFor($response);
    }

    private function describe(RequestInterface $r): string
    {
        [$key, $query] = $this->parse($r);
        if ($r->getMethod() === 'GET' && $key === '' && ($query['list-type'] ?? '') === '2') {
            return 'LIST ' . ($query['prefix'] ?? '');
        }
        if ($r->getMethod() === 'POST' && $key === '' && array_key_exists('delete', $query)) {
            return 'DELETEMANY ' . substr_count((string)$r->getBody(), '<Key>');
        }
        if ($r->getMethod() === 'PUT' && $r->hasHeader('x-amz-copy-source')) {
            return 'COPY ' . $this->copySource($r) . ' -> ' . $key;
        }

        return $r->getMethod() . ' ' . $key . ($r->getUri()->getQuery() !== '' && $key !== '' ? '?' . $r->getUri()->getQuery() : '');
    }

    /** @return array{0: string, 1: array<string, string>} */
    private function parse(RequestInterface $r): array
    {
        $path = $r->getUri()->getPath();
        $prefix = '/' . $this->bucket;
        $key = str_starts_with($path, $prefix . '/') ? rawurldecode(substr($path, strlen($prefix) + 1)) : ($path === $prefix ? '' : "\0wrong-bucket");
        parse_str($r->getUri()->getQuery(), $query);

        return [$key, $query];
    }

    private function respond(RequestInterface $r): Response
    {
        if ($r->getUri()->getHost() !== $this->host || $r->getUri()->getScheme() !== 'https') {
            return $this->error(400, 'WrongEndpoint');
        }
        [$key, $query] = $this->parse($r);
        if ($key === "\0wrong-bucket") {
            return $this->error(404, 'NoSuchBucket');
        }
        foreach ($this->failures as $prefix => $status) {
            if (str_starts_with($key !== '' ? $key : ($query['prefix'] ?? ''), $prefix)) {
                return $this->error($status, $status === 403 ? 'AccessDenied' : 'InternalError');
            }
        }

        foreach ($this->failWhen as $rule) {
            if (($status = $rule($r, $key)) !== null) {
                return $this->error($status, $status === 403 ? 'AccessDenied' : 'InternalError');
            }
        }

        if ($r->getMethod() === 'GET' && $key === '' && ($query['list-type'] ?? '') === '2') {
            return $this->list($query);
        }
        if ($r->getMethod() === 'POST' && $key === '' && array_key_exists('delete', $query)) {
            $xml = simplexml_load_string((string)$r->getBody());
            foreach ($xml->Object as $object) {
                unset($this->objects[(string)$object->Key]);
            }

            return new Response(200, ['Content-Type' => 'application/xml'], '<?xml version="1.0" encoding="UTF-8"?><DeleteResult/>');
        }
        if ($key !== '' && $r->getMethod() === 'PUT' && !isset($query['acl'])) {
            if ($r->hasHeader('x-amz-copy-source')) {
                $from = $this->objects[$this->copySource($r)] ?? null;
                if ($from === null) {
                    return $this->error(404, 'NoSuchKey');
                }
                if ($r->getHeaderLine('x-amz-metadata-directive') === 'REPLACE') {
                    $from['type'] = $r->getHeaderLine('Content-Type') ?: 'application/octet-stream';
                    $from['disposition'] = $r->getHeaderLine('Content-Disposition') ?: null;
                }
                $from['modified'] = time();
                $this->objects[$key] = $from;
                ksort($this->objects, SORT_STRING);

                return new Response(200, ['Content-Type' => 'application/xml'], '<?xml version="1.0" encoding="UTF-8"?><CopyObjectResult><ETag>"x"</ETag><LastModified>'
                    . gmdate('Y-m-d\TH:i:s.000\Z') . '</LastModified></CopyObjectResult>');
            }
            $body = (string)$r->getBody();
            $this->objects[$key] = [
                'body' => $body,
                'type' => $r->getHeaderLine('Content-Type') ?: 'application/octet-stream',
                'size' => strlen($body),
                'modified' => time(),
                'disposition' => $r->getHeaderLine('Content-Disposition') ?: null,
            ];
            ksort($this->objects, SORT_STRING);

            return new Response(200, ['ETag' => '"' . md5($body) . '"']);
        }
        if ($key !== '' && $r->getMethod() === 'DELETE' && !isset($query['acl'])) {
            unset($this->objects[$key]);

            return new Response(204);
        }
        if ($key !== '' && !isset($query['acl']) && in_array($r->getMethod(), ['GET', 'HEAD'], true)) {
            $o = $this->objects[$key] ?? null;
            if ($o === null) {
                return $r->getMethod() === 'HEAD' ? new Response(404) : $this->error(404, 'NoSuchKey');
            }
            $headers = [
                'Content-Type' => $o['type'],
                'Content-Length' => (string)$o['size'],
                'Last-Modified' => gmdate('D, d M Y H:i:s \G\M\T', $o['modified']),
                'ETag' => '"' . md5($o['body']) . '"',
            ];

            return new Response(200, $headers, $r->getMethod() === 'HEAD' ? '' : $o['body']);
        }

        return $this->error(501, 'NotImplemented');
    }

    private function list(array $q): Response
    {
        $prefix = $q['prefix'] ?? '';
        $delimiter = $q['delimiter'] ?? '';
        $entries = [];
        foreach ($this->objects as $key => $o) {
            if (!str_starts_with($key, $prefix)) {
                continue;
            }
            $rest = substr($key, strlen($prefix));
            if ($delimiter !== '' && ($pos = strpos($rest, $delimiter)) !== false) {
                $common = $prefix . substr($rest, 0, $pos + 1);
                $entries[$common] = ['prefix' => $common];
                continue;
            }
            $entries[$key] = ['key' => $key, 'o' => $o];
        }
        ksort($entries, SORT_STRING);
        $entries = array_values($entries);

        $start = isset($q['continuation-token']) ? (int)$q['continuation-token'] : 0;
        $size = min($this->pageSize, (int)($q['max-keys'] ?? 1000));
        $page = array_slice($entries, $start, $size);
        $next = $start + $size;
        $truncated = $next < count($entries);

        $e = static fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $xml = '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            . '<Name>' . $e($this->bucket) . '</Name><Prefix>' . $e($prefix) . '</Prefix>'
            . '<KeyCount>' . count($page) . '</KeyCount><MaxKeys>1000</MaxKeys>'
            . ($delimiter !== '' ? '<Delimiter>' . $e($delimiter) . '</Delimiter>' : '')
            . '<IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>'
            . ($truncated ? '<NextContinuationToken>' . $next . '</NextContinuationToken>' : '');
        foreach ($page as $entry) {
            if (isset($entry['prefix'])) {
                $xml .= '<CommonPrefixes><Prefix>' . $e($entry['prefix']) . '</Prefix></CommonPrefixes>';
            } else {
                $xml .= '<Contents><Key>' . $e($entry['key']) . '</Key><LastModified>'
                    . gmdate('Y-m-d\TH:i:s.000\Z', $entry['o']['modified']) . '</LastModified><ETag>"x"</ETag><Size>'
                    . $entry['o']['size'] . '</Size><StorageClass>STANDARD</StorageClass></Contents>';
            }
        }
        $xml .= '</ListBucketResult>';

        return new Response(200, ['Content-Type' => 'application/xml'], $xml);
    }

    private function copySource(RequestInterface $r): string
    {
        $source = rawurldecode(ltrim($r->getHeaderLine('x-amz-copy-source'), '/'));

        return str_starts_with($source, $this->bucket . '/') ? substr($source, strlen($this->bucket) + 1) : "\0wrong-bucket";
    }

    private function error(int $status, string $code): Response
    {
        return new Response($status, ['Content-Type' => 'application/xml', 'x-amz-request-id' => 'fake-' . $status],
            '<?xml version="1.0" encoding="UTF-8"?><Error><Code>' . $code . '</Code><Message>' . $code . '</Message><RequestId>fake-' . $status . '</RequestId></Error>');
    }
}

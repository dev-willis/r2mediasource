<?php

namespace R2MediaSource\Tests;

use Aws\Credentials\Credentials;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use R2MediaSource\Client\UploadSigner;

/**
 * In-process stand-in for R2's S3 API, used as the S3 client's http_handler.
 *
 * Understands ListObjectsV2 (with small pages, to exercise pagination),
 * HeadObject, GetObject, PutObject, CopyObject, DeleteObject, DeleteObjects
 * and multipart uploads (CreateMultipartUpload, UploadPart, UploadPartCopy,
 * CompleteMultipartUpload, AbortMultipartUpload) on one path-style bucket,
 * and records every request. Like R2, it refuses a multipart upload whose
 * parts (other than the last) differ in size or are under 5 MiB. Anything
 * else gets 501, so unexpected calls (ACLs, bucket checks) show up.
 *
 * Presigned requests (X-Amz-Signature in the query) are refused once
 * expired (403 ExpiredRequest), and, after checkSignatures(), unless the
 * signature matches the request's signed headers (403 SignatureDoesNotMatch).
 * Like R2 it honours If-None-Match: * on PutObject and
 * CompleteMultipartUpload (412), checks part ETags on completion, and
 * answers ranged GETs (206, or 416 for an empty object).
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
    /** @var array<string, array{key: string, type: string, disposition: ?string, parts: array<int, array{size: int, body: string}>}> open multipart uploads */
    private array $uploads = [];
    private int $nextUpload = 1;
    private const MIN_PART = 5 * 1024 * 1024;
    private ?string $keyId = null;
    private ?string $secret = null;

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

    /** Checks presigned signatures with these credentials (as R2 would). */
    public function checkSignatures(string $keyId, string $secret): self
    {
        $this->keyId = $keyId;
        $this->secret = $secret;

        return $this;
    }

    /**
     * Sends a request the way a browser holding a presigned URL would:
     * recorded like the SDK's, answered without an exception.
     */
    public function send(string $method, string $url, array $headers = [], string $body = ''): Response
    {
        $request = new Request($method, $url, $headers + ($body !== '' ? ['Content-Length' => (string)strlen($body)] : []), $body);
        $this->requests[] = $request;

        return $this->respond($request);
    }

    /** The error code of a response, or '' */
    public static function code(Response $response): string
    {
        return preg_match('#<Code>([^<]+)#', (string)$response->getBody(), $m) ? $m[1] : '';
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

    /** Multipart uploads started but neither completed nor aborted. */
    public function openUploads(): int
    {
        return count($this->uploads);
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
        if ($key !== '' && $r->getMethod() === 'POST' && array_key_exists('uploads', $query)) {
            return 'MPU-INIT ' . $key;
        }
        if ($key !== '' && isset($query['uploadId'])) {
            return match ($r->getMethod()) {
                'PUT' => ($r->hasHeader('x-amz-copy-source') ? 'PARTCOPY ' : 'PART ') . $key . ' #' . ($query['partNumber'] ?? '?'),
                'POST' => 'MPU-DONE ' . $key,
                'DELETE' => 'MPU-ABORT ' . $key,
                default => $r->getMethod() . ' ' . $key . '?uploadId',
            };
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
        if (($refused = $this->presignCheck($r, $query)) !== null) {
            return $refused;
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
        if ($key !== '' && $r->getMethod() === 'POST' && array_key_exists('uploads', $query)) {
            $id = 'upload-' . $this->nextUpload++;
            $this->uploads[$id] = [
                'key' => $key,
                'type' => $r->getHeaderLine('Content-Type') ?: 'application/octet-stream',
                'disposition' => $r->getHeaderLine('Content-Disposition') ?: null,
                'parts' => [],
            ];

            return $this->xml('<InitiateMultipartUploadResult><Bucket>' . $this->bucket . '</Bucket><Key>' . htmlspecialchars($key, ENT_XML1)
                . '</Key><UploadId>' . $id . '</UploadId></InitiateMultipartUploadResult>');
        }
        if ($key !== '' && isset($query['uploadId'])) {
            return $this->multipart($r, $key, (string)$query['uploadId'], $query);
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
            if ($r->getHeaderLine('If-None-Match') === '*' && isset($this->objects[$key])) {
                return $this->error(412, 'PreconditionFailed');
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
            if ($r->getMethod() === 'GET' && preg_match('/^bytes=(\d+)-(\d+)$/', $r->getHeaderLine('Range'), $m)) {
                if ($o['size'] === 0 || (int)$m[1] >= $o['size']) {
                    return $this->error(416, 'InvalidRange');
                }
                $last = min((int)$m[2], $o['size'] - 1);
                $part = substr($o['body'], (int)$m[1], $last - (int)$m[1] + 1);

                return new Response(206, [
                    'Content-Type' => $o['type'],
                    'Content-Length' => (string)strlen($part),
                    'Content-Range' => 'bytes ' . $m[1] . '-' . $last . '/' . $o['size'],
                ], $part);
            }
            $headers = [
                'Content-Type' => $o['type'],
                'Content-Length' => (string)$o['size'],
                'Last-Modified' => gmdate('D, d M Y H:i:s \G\M\T', $o['modified']),
                'ETag' => '"' . md5($o['body']) . '"',
            ];
            if ($o['disposition'] !== null) {
                $headers['Content-Disposition'] = $o['disposition'];
            }

            return new Response(200, $headers, $r->getMethod() === 'HEAD' ? '' : $o['body']);
        }

        return $this->error(501, 'NotImplemented');
    }

    private function multipart(RequestInterface $r, string $key, string $id, array $query): Response
    {
        $upload = $this->uploads[$id] ?? null;
        if ($upload === null || $upload['key'] !== $key) {
            return $this->error(404, 'NoSuchUpload');
        }
        if ($r->getMethod() === 'DELETE') {
            unset($this->uploads[$id]);

            return new Response(204);
        }
        if ($r->getMethod() === 'PUT') {
            $n = (int)($query['partNumber'] ?? 0);
            if ($n < 1 || $n > 10000) {
                return $this->error(400, 'InvalidArgument');
            }
            if ($r->hasHeader('x-amz-copy-source')) {
                $from = $this->objects[$this->copySource($r)] ?? null;
                if ($from === null) {
                    return $this->error(404, 'NoSuchKey');
                }
                if (!preg_match('/^bytes=(\d+)-(\d+)$/', $r->getHeaderLine('x-amz-copy-source-range'), $m) || (int)$m[2] >= $from['size'] || (int)$m[1] > (int)$m[2]) {
                    return $this->error(400, 'InvalidRange');
                }
                $length = (int)$m[2] - (int)$m[1] + 1;
                $this->uploads[$id]['parts'][$n] = ['size' => $length, 'body' => substr($from['body'], (int)$m[1], $length)];

                return $this->xml('<CopyPartResult><ETag>"p' . $n . '"</ETag><LastModified>' . gmdate('Y-m-d\TH:i:s.000\Z') . '</LastModified></CopyPartResult>');
            }
            $body = (string)$r->getBody();
            $this->uploads[$id]['parts'][$n] = ['size' => strlen($body), 'body' => $body];

            return new Response(200, ['ETag' => '"p' . $n . '"']);
        }
        if ($r->getMethod() === 'POST') {
            $xml = simplexml_load_string((string)$r->getBody());
            $numbers = [];
            foreach ($xml->Part as $part) {
                $numbers[] = (int)$part->PartNumber;
                if (trim((string)$part->ETag, '"') !== 'p' . (int)$part->PartNumber) {
                    return $this->error(400, 'InvalidPart');
                }
            }
            if ($numbers === [] || $numbers !== range(1, count($numbers))) {
                return $this->error(400, 'InvalidPartOrder');
            }
            $parts = [];
            foreach ($numbers as $n) {
                if (!isset($upload['parts'][$n])) {
                    return $this->error(400, 'InvalidPart');
                }
                $parts[] = $upload['parts'][$n];
            }
            $first = $parts[0]['size'];
            foreach (array_slice($parts, 0, -1) as $part) {
                if ($part['size'] !== $first) {
                    return $this->error(400, 'InvalidPart'); // R2: all parts but the last must be equal
                }
                if ($part['size'] < self::MIN_PART) {
                    return $this->error(400, 'EntityTooSmall');
                }
            }
            if (end($parts)['size'] > $first) {
                return $this->error(400, 'InvalidPart');
            }
            if ($r->getHeaderLine('If-None-Match') === '*' && isset($this->objects[$key])) {
                return $this->error(412, 'PreconditionFailed');
            }
            $this->objects[$key] = [
                'body' => implode('', array_column($parts, 'body')),
                'type' => $upload['type'],
                'size' => array_sum(array_column($parts, 'size')),
                'modified' => time(),
                'disposition' => $upload['disposition'],
            ];
            ksort($this->objects, SORT_STRING);
            unset($this->uploads[$id]);

            return $this->xml('<CompleteMultipartUploadResult><Bucket>' . $this->bucket . '</Bucket><Key>' . htmlspecialchars($key, ENT_XML1)
                . '</Key><ETag>"mpu"</ETag></CompleteMultipartUploadResult>');
        }

        return $this->error(501, 'NotImplemented');
    }

    /**
     * Expiry and (after checkSignatures()) the signature of a presigned
     * request, recomputed from its signed headers: a changed or missing
     * signed header fails as on R2. Content-Length is the body's real size,
     * as it would be on the wire.
     */
    private function presignCheck(RequestInterface $r, array $query): ?Response
    {
        if (!isset($query['X-Amz-Signature'])) {
            return null;
        }
        $start = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', (string)($query['X-Amz-Date'] ?? ''), new \DateTimeZone('UTC'));
        $lifetime = (int)($query['X-Amz-Expires'] ?? 0);
        if (!$start || $lifetime < 1 || $lifetime > 604800) {
            return $this->error(403, 'AuthorizationQueryParametersError');
        }
        if (time() > $start->getTimestamp() + $lifetime) {
            return $this->error(403, 'ExpiredRequest');
        }
        if ($this->secret === null) {
            return null;
        }
        $headers = [];
        foreach (explode(';', (string)($query['X-Amz-SignedHeaders'] ?? '')) as $name) {
            if ($name === 'host') {
                continue;
            }
            if ($name === 'content-length') {
                $headers[$name] = (string)$r->getBody()->getSize();
                continue;
            }
            if (!$r->hasHeader($name)) {
                return $this->error(403, 'SignatureDoesNotMatch');
            }
            $headers[$name] = $r->getHeaderLine($name);
        }
        $unsigned = array_filter($query, static fn ($k) => !str_starts_with((string)$k, 'X-Amz-'), ARRAY_FILTER_USE_KEY);
        $expected = (new UploadSigner('auto'))->presign(
            new Request($r->getMethod(), $r->getUri()->withQuery(Query::build($unsigned)), $headers),
            new Credentials((string)$this->keyId, $this->secret),
            $start->getTimestamp() + $lifetime,
            ['start_time' => $start->getTimestamp()],
        );
        parse_str($expected->getUri()->getQuery(), $e);

        return hash_equals((string)($e['X-Amz-Signature'] ?? ''), (string)$query['X-Amz-Signature']) ? null : $this->error(403, 'SignatureDoesNotMatch');
    }

    private function xml(string $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/xml'], '<?xml version="1.0" encoding="UTF-8"?>' . $body);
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

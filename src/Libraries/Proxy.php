<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Cluster;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\SiteURI;
use CURLFile;
use Throwable;

class Proxy
{
    /** On a request one node passes to another */
    public const HEADER = 'X-Cluster-Forwarded';

    private const UNREADY = 'X-Cluster-Unready';

    /** Set after a write: this visitor reads from the primary for a moment */
    private const COOKIE = 'cluster_rw';

    private $config;

    public function __construct(private readonly Cluster $cluster)
    {
        $this->config = $cluster->config;
    }

    /**
     * Null = answer here. Otherwise the response obtained from another node.
     */
    public function handle(RequestInterface $request): ?ResponseInterface
    {
        $path = trim($request->getUri()->getRoutePath(), '/');

        if (str_starts_with($path, 'cluster/') || $this->config->nodes === '') {
            return null;
        }

        if ($this->config->stopped) {
            return $this->unavailable()->setHeader(self::UNREADY, '1');
        }

        $forwarded = $request->getHeaderLine(self::HEADER);

        if ($forwarded !== '') {
            return $this->accept($forwarded, $request);
        }

        try {
            $state = $this->cluster->state();
        } catch (Throwable) {
            return null; // not installed yet
        }

        $method = strtoupper($request->getMethod());
        $read   = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);

        $local     = $read && $this->isLocal($path);
        $readiness = $this->cluster->readiness($state);

        if ($local && $readiness === 'fresh') {
            return $this->option('spread') ? $this->spread($request) : null;
        }

        if ($state['role'] === 'primary') {
            // Without a majority another node may already be the primary
            if (! $read && ! $this->cluster->holdsLease()) {
                return $this->unavailable();
            }

            $this->sticky($method);

            return null;
        }

        $url = $this->cluster->nodes()[$state['primary_name']] ?? null;

        if ($url !== null) {
            // Waiting for the primary occupies a PHP worker, and the primary needs
            // free workers here to confirm writes: only a few may wait at a time
            $slot = $this->slot();

            if ($slot === null) {
                return $local && $readiness !== 'broken' ? null : $this->unavailable();
            }

            try {
                $response = $this->forward($request, $url);
            } finally {
                fclose($slot);
            }

            if ($response !== null) {
                return $response;
            }
        }

        // No primary: an intact, possibly old, copy can still be read here
        return $read && $readiness !== 'broken' ? null : $this->unavailable();
    }

    /**
     * One of maxForwards lock files, or null when all stay busy for a while.
     *
     * @return resource|null
     */
    private function slot()
    {
        $deadline = microtime(true) + $this->config->forwardWait;

        do {
            for ($i = 0; $i < (int) $this->option('maxForwards'); $i++) {
                $file = fopen(WRITEPATH . "cache/cluster-forward-{$i}.lock", 'c');

                if ($file !== false && flock($file, LOCK_EX | LOCK_NB)) {
                    return $file;
                }

                if ($file !== false) {
                    fclose($file);
                }
            }

            usleep(20_000);
        } while (microtime(true) < $deadline);

        return null;
    }

    /** Gateway options can be changed at runtime, cluster wide, with setting() */
    private function option(string $name): mixed
    {
        return setting('Cluster.' . $name);
    }

    private function isLocal(string $path): bool
    {
        // API tokens may record their use: that is a write
        if (isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) || isset($_COOKIE[self::COOKIE])) {
            return false;
        }

        foreach ($this->config->stickyCookies as $cookie) {
            if (isset($_COOKIE[$cookie])) {
                return false;
            }
        }

        foreach ((array) $this->option('localPaths') as $pattern) {
            $pattern = trim($pattern, '/');

            if (fnmatch($pattern, $path)) {
                return true;
            }
        }

        return false;
    }

    private function spread(RequestInterface $request): ?ResponseInterface
    {
        $others = $this->cluster->publicNodes();
        unset($others[$this->config->nodeName]);
        $pick = random_int(0, count($others));

        // A read this node can answer itself: any trouble over there means "here"
        return $pick === 0 ? null : $this->forward($request, array_values($others)[$pick - 1], true);
    }

    private function sticky(string $method): void
    {
        $seconds = $this->config->stickySeconds;

        if ($seconds > 0 && ! in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true) && ! headers_sent()) {
            setcookie(self::COOKIE, '1', [
                'expires' => time() + $seconds, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                'secure' => service('request')->isSecure(),
            ]);
        }
    }

    private function sign(string $time, string $ip, string $base, string $method, string $uri): string
    {
        return hash_hmac('sha256', implode('|', [$time, $ip, $base, strtoupper($method), $uri]), $this->config->clusterKey);
    }

    /**
     * The receiving side: only nodes holding the cluster key may forward.
     * A forwarded request is never forwarded again.
     */
    private function accept(string $header, RequestInterface $request): ?ResponseInterface
    {
        [$time, $ip, $base, $hash] = explode(';', $header) + ['', '', '', ''];
        $method                    = $request->getMethod();
        $uri                       = (string) ($_SERVER['REQUEST_URI'] ?? '');

        if (
            strlen($this->config->clusterKey) < 32
            || abs(time() - (int) $time) > $this->config->clockSkew
            || ! hash_equals($this->sign($time, $ip, $base, $method, $uri), $hash)
        ) {
            return service('response')->setStatusCode(403)->setBody('Forbidden');
        }

        // A read sent to a node that is behind or diverged, or a write sent to
        // one that is no longer the primary: not done here
        $read  = in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true);
        $state = $this->cluster->state();

        if ($read ? $this->cluster->readiness($state) !== 'fresh' : $state['role'] !== 'primary') {
            return service('response')->setStatusCode(503)->setHeader(self::UNREADY, '1');
        }

        $this->sticky($method);

        // Logs, throttling and Shield must see the visitor, not the other node
        service('superglobals')->setServer('REMOTE_ADDR', $ip);
        $this->address($request, (string) base64_decode($base, true));

        return null;
    }

    /**
     * Links and redirects must lead to the node the visitor is on, not to this
     * one: here the visitor has no session.
     */
    private function address(RequestInterface $request, string $base): void
    {
        $app = config('App');
        $old = $request->getUri();

        if ($base === '' || $base === $old->getBaseURL()) {
            return;
        }

        $app->baseURL = $base;
        $query        = $old->getQuery();
        $uri          = new SiteURI($app, $old->getRoutePath() . ($query === '' ? '' : '?' . $query));

        // CodeIgniter has no public way to give an incoming request another address
        (function (SiteURI $uri): void {
            $this->uri = $uri;
        })->call($request, $uri);
    }

    /**
     * @param bool $optional the request can be answered here just as well: give up quickly and quietly
     */
    private function forward(RequestInterface $request, string $node, bool $optional = false): ?ResponseInterface
    {
        $parts  = parse_url($node);
        $uri    = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $target = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $uri;
        $method = strtoupper($request->getMethod());
        $time   = (string) time();
        $ip     = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $base   = base64_encode($request->getUri()->getBaseURL());

        $multipart = str_starts_with(strtolower($request->getHeaderLine('Content-Type')), 'multipart/');
        $skip      = ['host', 'connection', 'content-length', 'accept-encoding', 'expect', 'transfer-encoding', strtolower(self::HEADER)];

        if ($multipart) {
            $skip[] = 'content-type'; // curl writes a new boundary
        }

        $headers = [self::HEADER . ": {$time};{$ip};{$base};" . $this->sign($time, $ip, $base, $method, $uri), 'Expect:'];

        foreach (array_keys($request->headers()) as $name) {
            if (! in_array(strtolower((string) $name), $skip, true)) {
                $headers[] = $name . ': ' . $request->getHeaderLine((string) $name);
            }
        }

        $reply = [];
        $curl  = curl_init($target);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOBODY         => $method === 'HEAD',
            CURLOPT_CONNECTTIMEOUT => $this->config->connectTimeout,
            CURLOPT_TIMEOUT        => $optional ? $this->config->timeout : $this->config->forwardTimeout,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$reply): int {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $reply[]        = [trim($name), trim($value)];
                }

                return strlen($line);
            },
        ]);

        if ($multipart) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $this->multipart());
        } elseif (! in_array($method, ['GET', 'HEAD'], true)) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, (string) $request->getBody());
        }

        $body = curl_exec($curl);

        if ($body === false) {
            log_message('warning', 'cluster: cannot forward to {node}: {error}', ['node' => $node, 'error' => curl_error($curl)]);

            // Only a failed connection is safe to handle elsewhere: otherwise
            // the other node may have done the work already
            return $optional || in_array(curl_errno($curl), [CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST], true)
                ? null
                : $this->unavailable(504);
        }

        if (in_array(strtolower(self::UNREADY), array_map(static fn (array $h): string => strtolower($h[0]), $reply), true)) {
            return null;
        }

        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        // The hosting answers in place of the node: a read can be done here
        if (in_array($code, [502, 503, 504], true) && in_array($method, ['GET', 'HEAD'], true)) {
            return null;
        }

        $response = service('response', null, false)->setStatusCode($code)->setBody($body);
        $response->removeHeader('Content-Type')->removeHeader('Cache-Control');

        foreach ($reply as [$name, $value]) {
            if (! in_array(strtolower($name), ['connection', 'content-length', 'transfer-encoding', 'keep-alive', 'server', 'date', 'x-powered-by', 'host'], true)) {
                $response->addHeader($name, $value);
            }
        }

        return $response;
    }

    /** Form fields and uploaded files, rebuilt: PHP does not keep the raw body */
    private function multipart(): array
    {
        $fields = [];
        $add    = static function (string $key, mixed $value) use (&$add, &$fields): void {
            if (! is_array($value)) {
                $fields[$key] = (string) $value;

                return;
            }

            foreach ($value as $k => $v) {
                $add("{$key}[{$k}]", $v);
            }
        };
        $file = static function (string $key, mixed $tmp, mixed $name, mixed $type) use (&$file, &$fields): void {
            if (is_array($tmp)) {
                foreach ($tmp as $k => $one) {
                    $file("{$key}[{$k}]", $one, $name[$k], $type[$k]);
                }
            } elseif ($tmp !== '') {
                $fields[$key] = new CURLFile($tmp, $type, $name);
            }
        };

        foreach ($_POST as $key => $value) {
            $add((string) $key, $value);
        }

        foreach ($_FILES as $key => $f) {
            $file((string) $key, $f['tmp_name'], $f['name'], $f['type']);
        }

        return $fields;
    }

    private function unavailable(int $status = 503): ResponseInterface
    {
        return service('response')->setStatusCode($status)->setHeader('Retry-After', '60')
            ->setBody('Service temporarily unavailable, please try again in a few minutes.');
    }
}

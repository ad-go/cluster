<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

/**
 * Requests for a node that cannot be reached from outside ("name=nat" in
 * cluster.nodes). Such a node keeps a request of its own open here; what another
 * node would send to its address is left in this box, goes out as the answer to
 * that open request, and the reply comes with the next one.
 *
 * Nothing waits here for a node that is away: to the others it is a node that
 * is down, and the log knows what it misses.
 *
 * Only files, and no CodeIgniter: cluster-setup.php uses it before the
 * application starts.
 */
class Mailbox
{
    /** Seconds between two requests of the node during which it still counts as connected */
    private const GRACE = 5;

    /** Files older than this belong to nobody */
    private const EXPIRES = 300;

    /** @param string $directory writable/cluster/ */
    public function __construct(private readonly string $directory)
    {
    }

    public function connected(string $node): bool
    {
        $file = $this->path($node, 'here');
        clearstatcache(true, $file);

        return (int) @filemtime($file) >= time() - self::GRACE;
    }

    /** The node has a request open here, coming from $ip */
    public function here(string $node, string $ip = ''): void
    {
        $this->open($node);
        touch($this->path($node, 'here'));

        if ($ip !== '' && $ip !== $this->address($node)) {
            $this->write($this->path($node, 'address'), [$ip]);
        }
    }

    /** The address the node last connected from: its public one, as seen here; "" = not seen */
    public function address(string $node): string
    {
        return (string) (((array) json_decode((string) @file_get_contents($this->path($node, 'address')), true))[0] ?? '');
    }

    /**
     * Tables whose rows the node does not want; it says so with every request.
     *
     * @param list<string> $tables
     */
    public function exclude(string $node, array $tables): void
    {
        if ($tables !== $this->excluded($node)) {
            $this->open($node);
            $this->write($this->path($node, 'exclude'), $tables);
        }
    }

    /** @return list<string> */
    public function excluded(string $node): array
    {
        return array_values(array_filter((array) json_decode((string) @file_get_contents($this->path($node, 'exclude')), true), is_string(...)));
    }

    /**
     * Leaves a request for the node.
     *
     * @param list<string> $headers "Name: value"
     *
     * @return string its number, for reply()
     */
    public function put(string $node, string $path, string $body, array $headers): string
    {
        $this->open($node);
        $id = bin2hex(random_bytes(12));
        $this->write($this->path($node, $id . '.ask'), ['id' => $id, 'path' => $path, 'body' => base64_encode($body), 'headers' => $headers]);

        return $id;
    }

    /** @return array{code: int, body: string}|null null = not yet */
    public function reply(string $node, string $id): ?array
    {
        $file = $this->path($node, $id . '.reply');
        clearstatcache(true, $file);

        if (! is_file($file)) {
            return null;
        }

        $reply = json_decode((string) file_get_contents($file), true);
        @unlink($file);

        return ['code' => (int) ($reply['code'] ?? 0), 'body' => (string) base64_decode((string) ($reply['body'] ?? ''), true)];
    }

    /** Nobody waits for this reply any more */
    public function forget(string $node, string $id): void
    {
        foreach (['.ask', '.sent', '.reply'] as $type) {
            @unlink($this->path($node, $id . $type));
        }
    }

    /**
     * What is to be handed to the node now; each request only once.
     *
     * @return list<array{id: string, path: string, body: string, headers: list<string>}>
     */
    public function take(string $node): array
    {
        $items = [];

        foreach (glob($this->path($node, '*.ask')) ?: [] as $file) {
            $sent = substr($file, 0, -4) . '.sent';

            // Two open requests of the same node: only one gets it
            if (@rename($file, $sent) && is_array($item = json_decode((string) file_get_contents($sent), true))) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @param array<string, array{code: int, body: string}> $replies by number, bodies in base64 */
    public function replies(string $node, array $replies): void
    {
        foreach ($replies as $id => $reply) {
            // Only to something that was handed out and is still waited for
            if (preg_match('/^[a-f0-9]{24}$/', (string) $id) === 1 && is_array($reply) && @unlink($this->path($node, $id . '.sent'))) {
                $this->write($this->path($node, $id . '.reply'), $reply);
            }
        }
    }

    /** There is something new for the node: its open request need not run out */
    public function wake(string $node): void
    {
        if ($this->connected($node)) {
            @touch($this->path($node, 'wake'));
        }
    }

    public function woken(string $node): bool
    {
        return @unlink($this->path($node, 'wake'));
    }

    public function clean(string $node): void
    {
        foreach (glob($this->path($node, '*.*')) ?: [] as $file) {
            if ((int) @filemtime($file) < time() - self::EXPIRES) {
                @unlink($file);
            }
        }
    }

    private function path(string $node, string $file): string
    {
        return $this->directory . 'nat-' . preg_replace('/[^A-Za-z0-9_-]/', '', $node) . '/' . $file;
    }

    private function open(string $node): void
    {
        $directory = dirname($this->path($node, 'x'));

        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new \RuntimeException('Cannot create ' . $directory);
        }
    }

    /** Whole or not at all: others look for the name */
    private function write(string $file, array $data): void
    {
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (file_put_contents($temporary, json_encode($data)) === false || ! rename($temporary, $file)) {
            throw new \RuntimeException('Cannot write ' . $file);
        }
    }
}

<?php

declare(strict_types=1);

namespace CI4Cluster\Authentication;

use CodeIgniter\Shield\Authentication\AuthenticatorInterface;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\UserModel;
use CodeIgniter\Shield\Result;
use LogicException;

/**
 * Shield authenticator for everything that calls the cluster endpoints without
 * a user account: the other nodes, the tick URL and the first installation.
 *
 * Header: "X-Cluster-Signature: CLUSTER-HMAC-SHA256 <node>:<hmac of the body>".
 * The key of each node is derived from Config\Cluster::$clusterKey, so nothing
 * is stored in the database and nodes never collide with real user ids.
 * The "user" it returns is never saved.
 */
class NodeAuthenticator implements AuthenticatorInterface
{
    public const HEADER = 'X-Cluster-Signature';

    public const ENCODING = 'X-Cluster-Encoding';

    private const SCHEME = 'CLUSTER-HMAC-SHA256';

    /** Not an account: id 0, so that what asks for one (Shield's debug toolbar) finds none */
    private ?User $user = null;

    public function __construct(?UserModel $provider = null)
    {
    }

    public static function header(string $node, string $body): string
    {
        return self::SCHEME . " {$node}:" . hash_hmac('sha256', $body, self::key($node));
    }

    private static function key(string $node): string
    {
        return hash_hmac('sha256', "node:{$node}", config('Cluster')->clusterKey);
    }

    /**
     * One of: ['token' => signature header, 'body' => signed body] for a
     * node; ['tick' => secret]; ['key' => cluster key] for the control page.
     */
    public function check(array $credentials): Result
    {
        $fail   = new Result(['success' => false, 'reason' => lang('Cluster.badSignature')]);
        $config = config('Cluster');

        foreach (['tick' => $config->tickToken(), 'key' => strlen($config->clusterKey) < 32 ? '' : $config->clusterKey] as $type => $secret) {
            if (array_key_exists($type, $credentials)) {
                return $secret !== '' && hash_equals($secret, (string) $credentials[$type])
                    ? new Result(['success' => true, 'extraInfo' => new User(['id' => 0, 'username' => $type])])
                    : $fail;
            }
        }

        $cluster = service('cluster');

        if (strlen(config('Cluster')->clusterKey) < 32
            || preg_match('/^' . self::SCHEME . ' ([A-Za-z0-9_-]{1,32}):([a-f0-9]{64})$/', $credentials['token'] ?? '', $m) !== 1
            || ! isset($cluster->nodes()[$m[1]])
            || $m[1] === $cluster->nodeName()
            || ! hash_equals(hash_hmac('sha256', $credentials['body'] ?? '', self::key($m[1])), $m[2])) {
            return $fail;
        }

        return new Result(['success' => true, 'extraInfo' => new User(['id' => 0, 'username' => $m[1]])]);
    }

    public function attempt(array $credentials): Result
    {
        $result     = $this->check($credentials);
        $this->user = $result->isOK() ? $result->extraInfo() : null;

        return $result;
    }

    public function loggedIn(): bool
    {
        return $this->user !== null;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function login(User $user): void
    {
        throw new LogicException('Nodes only authenticate per request.');
    }

    public function loginById($userId): void
    {
        throw new LogicException('Nodes only authenticate per request.');
    }

    public function logout(): void
    {
        $this->user = null;
    }

    public function recordActiveDate(): void
    {
    }
}

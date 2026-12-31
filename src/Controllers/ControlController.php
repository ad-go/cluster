<?php

declare(strict_types=1);

namespace CI4Cluster\Controllers;

use CI4Cluster\Libraries\Installer;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Throwable;

/**
 * What one would do with a command line, for hosting that has only FTP.
 * Access is checked by the clusterControl filter.
 */
class ControlController extends Controller
{
    private const ACTIONS = ['install', 'status', 'check', 'seed', 'resync', 'verify', 'files', 'filesForce', 'promote', 'remove', 'admin', 'token', 'settings'];

    /**
     * The periodic job, called by URL (hosting cron or an external pinger).
     */
    public function tick(): ResponseInterface
    {
        ignore_user_abort(true);
        // The due tasks may take longer than a page is allowed to; on Windows waiting counts too
        set_time_limit(300);
        $cluster = service('cluster');
        $ran     = $cluster->tick([]); // every due task, the application's too
        $cluster->connect();

        return $this->response->setContentType('text/plain')->setBody(($ran ? 'ran' : 'skipped') . ' ' . $cluster->state()['role'] . "\n");
    }

    public function form(string $message = ''): ResponseInterface
    {
        helper('form');

        return $this->response->setHeader('Cache-Control', 'no-store')->setBody(view(
            config('Cluster')->views['control'],
            ['message' => $message, 'actions' => self::ACTIONS],
            ['debug' => false],
        ));
    }

    public function run(): ResponseInterface
    {
        try {
            $lines = $this->act((string) $this->request->getPost('action'));
            $lines = [...$lines, ...$this->report()];
        } catch (Throwable $e) {
            $lines = [$e->getMessage()];
        }

        return $this->form(implode("\n", $lines));
    }

    /** @return list<string> */
    private function act(string $action): array
    {
        $cluster = service('cluster');

        switch ($action) {
            case 'install':
                return [...(new Installer($cluster))->install(), 'Tick URL: ' . site_url('cluster/tick') . '?key=' . $cluster->config->tickToken()];

            case 'status':
                return [];

            case 'seed':
                $cluster->queue('cluster-seed');

                return [lang('Cluster.queued')];

            case 'resync':
                $cluster->queue('cluster-resync');

                return [lang('Cluster.queued')];

            case 'check':
                return $cluster->doctor->report();

            case 'verify':
                return $cluster->verifier->verify();

            case 'files':
            case 'filesForce':
                $cluster->queue('cluster-files', $action === 'filesForce' ? ['force' => true] : []);

                return [lang('Cluster.queued')];

            case 'remove':
                $missed = $cluster->removeNode(trim((string) $this->request->getPost('node')));

                return [lang('Cluster.removed'), ...array_map(static fn (string $name): string => lang('Cluster.notTold', [$name]), $missed)];

            case 'promote':
                return $cluster->election->promote() ?: [lang('Cluster.promoted')];

            case 'admin':
                return $this->createAdmin();

            case 'settings':
                $paths = array_values(array_filter(array_map(trim(...), explode(',', (string) $this->request->getPost('localPaths')))));
                // Empty: back to the value from .env or Config\Cluster
                $paths === [] ? service('settings')->forget('Cluster.localPaths') : setting('Cluster.localPaths', $paths);

                return [lang('Cluster.saved')];

            case 'token':
                return $this->createToken();

            default:
                return [lang('Cluster.unknownAction')];
        }
    }

    /** @return list<string> */
    private function report(): array
    {
        $cluster = service('cluster');
        $state   = $cluster->state();
        $db      = $cluster->connection();
        $lines   = ["node={$cluster->nodeName()} role={$state['role']} sync={$state['sync']} primary={$state['primary_name']} epoch={$state['epoch']} head={$state['head']}"];

        foreach ($cluster->peers() as $peer) {
            $lines[] = "{$peer['name']}: acked={$peer['acked_seq']} " . ($peer['last_error'] ?? 'ok');
        }

        $schema  = $cluster->capture->schema();
        $lines[] = 'database: ' . count($schema['tables']) . ' tables replicated (' . $schema['mode'] . '), ' . $db->table('cluster_changes')->countAllResults() . ' changes waiting';
        $files   = $cluster->files->state();
        $lines[] = 'files: ' . $files['status'] . (($files['pending'] ?? 0) > 0 ? ", {$files['pending']} to go" : '') . (($files['held'] ?? 0) > 0 ? ", {$files['held']} removals held back" : '');
        $lines[] = sprintf(
            'queue: %d pending, %d failed',
            $db->table(config('Queue')->database['table'] ?? 'queue_jobs')->where('queue', $cluster->config->queue)->countAllResults(),
            $db->table('queue_jobs_failed')->where('queue', $cluster->config->queue)->countAllResults(),
        );

        return $lines;
    }

    /** @return list<string> */
    private function createAdmin(): array
    {
        if (! service('cluster')->isPrimary()) {
            return [lang('Cluster.onPrimary')];
        }

        $config   = config('Cluster');
        $email    = (string) $this->request->getPost('email') ?: $config->adminEmail;
        $password = (string) $this->request->getPost('password') ?: $config->adminPassword;

        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
            return [lang('Cluster.adminRules')];
        }

        // One replicated write: all of the account or nothing
        service('cluster')->write(static function () use ($config, $email, $password): void {
            $users = auth()->getProvider();
            $users->save(new User(['username' => $config->adminUsername, 'email' => $email, 'password' => $password]));
            $user = $users->findById($users->getInsertID());
            $users->activate($user);
            $user->addGroup('superadmin');
        });

        return [lang('Cluster.adminCreated')];
    }

    /**
     * An API token for cluster/api, for the administrator given by e-mail.
     */
    private function createToken(): array
    {
        if (! service('cluster')->isPrimary()) {
            return [lang('Cluster.onPrimary')];
        }

        $email = (string) $this->request->getPost('email') ?: config('Cluster')->adminEmail;
        $user  = $email === '' ? null : auth()->getProvider()->findByCredentials(['email' => $email]);

        if ($user === null || ! $user->can('cluster.manage')) {
            return [lang('Cluster.noAdmin')];
        }

        return [lang('Cluster.tokenOnce'), $user->generateAccessToken('cluster', ['cluster.manage'])->raw_token];
    }
}

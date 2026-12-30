<?php

declare(strict_types=1);

/**
 * Cluster setup in one file.
 *
 * Put it in the public folder of an application prepared with the cluster
 * package ("php spark cluster:setup" does it) and open it in a browser:
 *
 *  1. the first node: a form with its address, database and, when the node is
 *     on another server than this script, FTP account;
 *  2. more nodes, one at a time: the script uploads the whole application to
 *     the new node by FTP (itself included), writes its .env and installs it,
 *     then tells the other nodes;
 *  3. monitoring of all nodes, and work on each: stopping and starting it, changing
 *     its address or database, making it the primary, taking it out of the cluster.
 *
 * Before the first installation it asks for a code it writes to a file in
 * the writable folder, so that only someone with access to the files can
 * install; afterwards it asks for the cluster key.
 * FTP passwords are used for the upload and never stored.
 */
if (! defined('CLUSTER_SETUP_AS_LIBRARY')) {
    (new ClusterSetup(__DIR__))->run();
}

final class ClusterSetupError extends RuntimeException
{
}

final class ClusterSetup
{
    /** On calls one node's script makes to another's: "<time>.<hmac>" */
    private const SIGNATURE = 'X-Setup-Signature';

    /** In place of the address: a node that cannot be reached from outside */
    private const NAT = 'nat';

    /** Seconds one upload request works before reporting progress */
    private const UPLOAD_SECONDS = 8;

    /** In the writable folder: the code the first installation asks for */
    private const CODE_FILE = 'cluster-setup-code.txt';

    /** Not copied to a new node: its own settings, version control, editor folders */
    private const SKIP = ['.env', '.git', '.svn', '.idea', '.vscode', 'node_modules'];

    private string $public;
    private string $root;
    private string $envFile;
    private object $paths;
    private string $lang;
    private bool $booted = false;

    public function __construct(string $public)
    {
        $this->public = rtrim(str_replace('\\', '/', $public), '/');
        $this->lang   = str_starts_with(strtolower((string) ($_GET['lang'] ?? $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'en')), 'ro') ? 'ro' : 'en';
    }

    // ------------------------------------------------------------- requests

    public function run(): void
    {
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');

        $op = (string) ($_GET['op'] ?? '');

        try {
            $this->locate();

            if (str_starts_with($op, 'node-')) {
                $this->json($this->fromNode($op));
            }

            $this->session();

            if ($op === '') {
                $this->page();

                return;
            }

            $this->json($this->fromBrowser($op));
        } catch (ClusterSetupError $e) {
            $this->json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() ?: 400);
        } catch (Throwable $e) {
            $this->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /** Where the application is, from the standard front controller layout */
    private function locate(): void
    {
        $file = $this->public . '/../app/Config/Paths.php';

        if (! is_file($file)) {
            throw new ClusterSetupError($this->t('noApp'), 500);
        }

        require_once $file;
        $this->paths   = new Config\Paths();
        $this->root    = str_replace('\\', '/', (string) realpath($this->paths->appDirectory . '/..'));
        $this->envFile = rtrim(str_replace('\\', '/', (string) realpath($this->paths->envDirectory ?? $this->root)), '/') . '/.env';
    }

    private function json(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        exit;
    }

    private function fail(string $key, string ...$args): never
    {
        throw new ClusterSetupError($this->t($key, ...$args));
    }

    // ------------------------------------------------------ browser session

    private function session(): void
    {
        session_name('cluster_setup');
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $this->secure(), 'path' => '/']);
        session_start();
        $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    }

    private function secure(): bool
    {
        return ($_SERVER['HTTPS'] ?? 'off') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    private function installed(): bool
    {
        $env = $this->env();

        return strlen($env['cluster.clusterKey'] ?? '') >= 32 && ($env['cluster.nodeName'] ?? '') !== '';
    }

    /**
     * The installation code: made on the first visit, readable only through
     * the file system (FTP), removed once this node is installed.
     */
    private function code(): string
    {
        $file = rtrim($this->paths->writableDirectory, '/\\') . '/' . self::CODE_FILE;

        if (! is_file($file)) {
            @file_put_contents($file, bin2hex(random_bytes(8)), LOCK_EX);
        }

        return trim((string) @file_get_contents($file));
    }

    private function loggedIn(): bool
    {
        return $this->installed() && hash_equals(hash('sha256', $this->env()['cluster.clusterKey']), (string) ($_SESSION['auth'] ?? ''));
    }

    private function fromBrowser(string $op): array
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ! hash_equals($_SESSION['csrf'], (string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) {
            throw new ClusterSetupError($this->t('denied'), 403);
        }

        $in = json_decode((string) file_get_contents('php://input'), true);
        $in = is_array($in) ? $in : [];

        if ($op === 'login') {
            return $this->login((string) ($in['key'] ?? ''));
        }

        // Before the first installation there is no key to ask for
        if ($this->installed() && ! $this->loggedIn()) {
            throw new ClusterSetupError($this->t('denied'), 403);
        }

        return match ($op) {
            'begin'    => $this->begin($in),
            'upload'   => $this->upload(),
            'finish'   => $this->finish(),
            'overview' => $this->overview(),
            'check'    => $this->check(),
            'tick'     => $this->tick((string) ($in['node'] ?? '')),
            'nodes'    => $this->spreadNodes($this->env()['cluster.nodes']),
            'remove'   => $this->remove((string) ($in['node'] ?? '')),
            'join'     => $this->join($in),
            'stop'     => $this->stop((string) ($in['node'] ?? '')),
            'start'    => $this->onNode((string) ($in['node'] ?? ''), 'node-start'),
            'primary'  => $this->makePrimary((string) ($in['node'] ?? '')),
            'edit'     => $this->edit($in),
            'logout'   => $this->logout(),
            default    => throw new ClusterSetupError($this->t('denied'), 404),
        };
    }

    private function login(string $key): array
    {
        $file  = sys_get_temp_dir() . '/cluster-setup-' . md5($this->root) . '.json';
        $ip    = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $tries = array_filter((array) (@json_decode((string) @file_get_contents($file), true)[$ip] ?? []), static fn ($t) => $t > time() - 300);

        if (count($tries) >= 5) {
            throw new ClusterSetupError($this->t('tooMany'), 429);
        }

        if ($this->installed() && hash_equals($this->env()['cluster.clusterKey'], $key)) {
            session_regenerate_id(true);
            $_SESSION['auth'] = hash('sha256', $key);

            return ['ok' => true];
        }

        $all      = (array) @json_decode((string) @file_get_contents($file), true);
        $all[$ip] = [...$tries, time()];
        @file_put_contents($file, json_encode($all), LOCK_EX);

        throw new ClusterSetupError($this->t('badKey'), 403);
    }

    private function logout(): array
    {
        $_SESSION = [];
        session_destroy();

        return ['ok' => true];
    }

    // ------------------------------------------------------------ the .env

    /** @return array<string, string> */
    private function env(?string $content = null): array
    {
        $content ??= is_file($this->envFile) ? (string) file_get_contents($this->envFile) : '';
        $values = [];

        foreach (preg_split('/\R/', $content) as $line) {
            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_.]*)\s*=\s*(.*?)\s*$/', $line, $m) !== 1) {
                continue;
            }

            $value = $m[2];

            if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
                $quote = $value[0];
                $end   = strlen($value);

                for ($i = 1; $i < strlen($value); $i++) {
                    if ($value[$i] === '\\') {
                        $i++;
                    } elseif ($value[$i] === $quote) {
                        $end = $i;
                        break;
                    }
                }

                $value = str_replace(['\\' . $quote, '\\\\'], [$quote, '\\'], substr($value, 1, $end - 1));
            } else {
                $value = trim(explode(' #', $value, 2)[0]);
            }

            $values[$m[1]] = $value;
        }

        return $values;
    }

    /**
     * The content with these settings in place of the old ones (null removes).
     *
     * @param array<string, string|null> $set
     */
    private function withEnv(string $content, array $set): string
    {
        $lines = $content === '' ? [] : preg_split('/\R/', rtrim($content));

        foreach ($set as $key => $value) {
            $pattern = '/^\s*#?\s*' . preg_quote($key, '/') . '\s*=/';
            $line    = $value === null ? null : $key . ' = ' . $this->quote($value);
            $placed  = false;

            foreach ($lines as $i => $old) {
                if (preg_match($pattern, $old) !== 1) {
                    continue;
                }

                if ($placed || $line === null) {
                    unset($lines[$i]);
                } else {
                    $lines[$i] = $line;
                    $placed    = true;
                }
            }

            if (! $placed && $line !== null) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines) . "\n";
    }

    private function quote(string $value): string
    {
        return preg_match('#^[A-Za-z0-9_./:@+-]+$#', $value) === 1
            ? $value
            : "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    private function writeEnv(array $set): void
    {
        $content = $this->withEnv(is_file($this->envFile) ? (string) file_get_contents($this->envFile) : '', $set);

        if (@file_put_contents($this->envFile, $content, LOCK_EX) === false) {
            $this->fail('envNotWritable', $this->envFile);
        }
    }

    // ------------------------------------------------- one node from a form

    /**
     * Checked data of the node in the form.
     *
     * @return array{name: string, url: string, db: array, ftp: array|null}
     */
    private function nodeFrom(array $in): array
    {
        $name = trim((string) ($in['name'] ?? ''));
        $url  = rtrim(trim((string) ($in['url'] ?? '')), '/') . '/';

        if (preg_match('/^[A-Za-z0-9_-]{1,32}$/', $name) !== 1) {
            $this->fail('badName');
        }

        $this->checkUrl($url);

        $db  = $this->databaseFrom($in);
        $ftp = null;

        if (! $this->isHere($url)) {
            $ftp = [
                'host'   => trim((string) ($in['ftpHost'] ?? '')),
                'port'   => (int) ($in['ftpPort'] ?? 0) ?: 21,
                'user'   => (string) ($in['ftpUser'] ?? ''),
                'pass'   => (string) ($in['ftpPass'] ?? ''),
                'path'   => trim(str_replace('\\', '/', (string) ($in['ftpPath'] ?? '')), '/ '),
                'tls'    => in_array($in['ftpTls'] ?? '', ['try', 'always', 'never'], true) ? $in['ftpTls'] : 'try',
                'verify' => ! empty($in['ftpVerify']),
            ];

            if (preg_match('/^[A-Za-z0-9.-]+$/', $ftp['host']) !== 1 || $ftp['user'] === '' || str_contains($ftp['path'], '..')
                || preg_match('/[\x00-\x1f]/', $ftp['path'] . $ftp['user'] . $ftp['pass']) === 1) {
                $this->fail('badFtp');
            }
        }

        return ['name' => $name, 'url' => $url, 'db' => $db, 'ftp' => $ftp];
    }

    private function checkUrl(string $url): void
    {
        if (preg_match('#^https?://[^/\s,="\']+(/[^\s,="\']*)?/$#', $url) !== 1) {
            $this->fail('badUrl');
        }
    }

    /** @return array<string, string> as in database.default.* */
    private function databaseFrom(array $in): array
    {
        $driver = ($in['dbDriver'] ?? 'MySQLi') === 'SQLite3' ? 'SQLite3' : 'MySQLi';
        $db     = ['DBDriver' => $driver, 'database' => trim((string) ($in['dbName'] ?? ''))];

        if ($db['database'] === '') {
            $this->fail('badDb');
        }

        return $driver === 'SQLite3' ? $db : $db + [
            'hostname' => trim((string) ($in['dbHost'] ?? '')) ?: 'localhost',
            'port'     => (string) ((int) ($in['dbPort'] ?? 0) ?: 3306),
            'username' => (string) ($in['dbUser'] ?? ''),
            'password' => (string) ($in['dbPass'] ?? ''),
        ];
    }

    /** Is this address served by the very server this script runs on? */
    private function isHere(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST) . ':' . (parse_url($url, PHP_URL_PORT) ?: (str_starts_with($url, 'https') ? 443 : 80));
        $mine = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $mine = str_contains($mine, ':') ? $mine : $mine . ':' . ($this->secure() ? 443 : 80);

        return strcasecmp($host, $mine) === 0;
    }

    /** @return array<string, string> name => URL */
    private function nodes(?string $list = null): array
    {
        $nodes = [];

        foreach (array_filter(array_map(trim(...), explode(',', $list ?? $this->env()['cluster.nodes'] ?? ''))) as $pair) {
            [$name, $url] = array_map(trim(...), explode('=', $pair, 2) + [1 => '']);
            $nodes[$name] = $url === self::NAT ? $url : rtrim($url, '/') . '/';
        }

        return $nodes;
    }

    /** @return array<string, string> */
    private function nodesBut(string $name): array
    {
        return array_diff_key($this->nodes(), [$name => 1]);
    }

    /** How callNode() finds a node: its address, or its name if it is behind a NAT */
    private function address(string $name, string $url): string
    {
        return $url === self::NAT ? self::NAT . ':' . $name : $url;
    }

    private function nodeList(array $nodes): string
    {
        return implode(',', array_map(static fn ($name, $url) => "{$name}={$url}", array_keys($nodes), $nodes));
    }

    /** What the node's .env needs besides what it shares with the others */
    private function envFor(array $node, string $nodes, string $key): array
    {
        // Every node is visited at its own address
        $set = ['app.baseURL' => $node['url'], 'cluster.nodeName' => $node['name'], 'cluster.nodes' => $nodes, 'cluster.clusterKey' => $key];

        foreach (['hostname', 'port', 'username', 'password', 'database', 'DBDriver'] as $field) {
            $set['database.default.' . $field] = $node['db'][$field] ?? null;
        }

        $env = $this->env();

        return $set + (isset($env['CI_ENVIRONMENT']) ? [] : ['CI_ENVIRONMENT' => 'production']);
    }

    // ------------------------------------------------------------ the steps

    /**
     * Step 1: checks the form and prepares the work. For a node on another
     * server it also proves that the FTP folder is what the address serves.
     */
    private function begin(array $in): array
    {
        $first = ! $this->installed();
        $node  = $this->nodeFrom($in);

        if ($first) {
            $key   = (string) ($in['key'] ?? '');
            $nodes = [$node['name'] => $node['url']];

            if ($this->code() === '' || ! hash_equals($this->code(), trim((string) ($in['code'] ?? '')))) {
                $this->fail('badCode', self::CODE_FILE);
            }

            if (strlen($key) < 32 || preg_match('/^[A-Za-z0-9_-]+$/', $key) !== 1) {
                $this->fail('badClusterKey');
            }

            // The last two are about writing here: of no concern when the node is elsewhere
            foreach (array_slice($this->requirements(), 0, $node['ftp'] === null ? null : 4) as [$label, $ok]) {
                if (! $ok) {
                    $this->fail('missing', $label);
                }
            }
        } else {
            $key   = $this->env()['cluster.clusterKey'];
            $nodes = $this->nodes();

            if (isset($nodes[$node['name']]) || in_array($node['url'], $nodes, true)) {
                $this->fail('nodeExists');
            }

            if ($node['ftp'] === null) {
                $this->fail('needFtp');
            }

            // One at a time, and only on a healthy cluster: every node must learn the new list
            $known = $this->overview()['nodes'];
            session_start();

            foreach ($known as $one) {
                // One behind a NAT may be away: it is given the list when it comes back
                if ($one['url'] !== self::NAT && (! $one['ok'] || $one['nodes'] !== $this->nodeList($nodes))) {
                    $this->fail('notAllReachable', $one['name']);
                }
            }

            $nodes[$node['name']] = $node['url'];
        }

        $job = ['first' => $first, 'node' => $node, 'key' => $key, 'nodes' => $this->nodeList($nodes), 'files' => [], 'next' => 0];

        if ($node['ftp'] === null) {
            $this->checkDatabase($node['db']);
        } else {
            $this->checkFtp($node);
            $job['files'] = $this->manifest();

            // Pressed again after a problem: what is already there is not copied twice
            $old = $_SESSION['job'] ?? null;

            if ($old !== null && $old['files'] === $job['files']
                && array_diff_key((array) $old['node']['ftp'], ['pass' => 1]) === array_diff_key($node['ftp'], ['pass' => 1])) {
                $job['next'] = $old['next'];
            }
        }

        $_SESSION['job'] = $job;

        return ['ok' => true, 'total' => count($job['files'])];
    }

    /** Step 2, repeated: uploads files for a few seconds */
    private function upload(): array
    {
        $job = $_SESSION['job'] ?? $this->fail('noJob');
        $ftp = $job['node']['ftp'];
        session_write_close(); // let the progress of other requests through

        $curl  = curl_init();
        $until = microtime(true) + self::UPLOAD_SECONDS;
        $next  = $job['next'];
        $error = null;

        while ($next < count($job['files']) && microtime(true) < $until) {
            $file = $job['files'][$next];
            $put  = fn (): ?string => $this->ftpPut($curl, $ftp, $file, fopen($this->root . '/' . $file, 'r'), filesize($this->root . '/' . $file));
            // once more: shared hosting drops connections now and then
            $error = $put() === null ? null : $put();

            if ($error !== null) {
                break;
            }

            $next++;
        }

        curl_close($curl);
        session_start();
        $_SESSION['job']['next'] = $next;

        if ($error !== null) {
            throw new ClusterSetupError($this->t('ftpFailed', $job['files'][$next], $error));
        }

        return ['ok' => true, 'done' => $next, 'total' => count($job['files'])];
    }

    /** Step 3: the node's .env, its installation, and the news for the others */
    private function finish(): array
    {
        $job = $_SESSION['job'] ?? $this->fail('noJob');

        if ($job['next'] < count($job['files'])) {
            $this->fail('noJob');
        }

        $node  = $job['node'];
        $steps = [];
        $set   = $this->envFor($node, $job['nodes'], $job['key']);

        if ($node['ftp'] === null) {
            // This very server is the first node
            $this->writeEnv($set);
            $this->boot();
            $steps[] = [$this->t('stepInstall', $node['name']), true, implode(' ', $this->installHere(null))];
        } else {
            $primary = null;

            if (! $job['first']) {
                $this->boot();
                $primary = service('cluster')->state()['primary_name'];
            }

            $content = $this->withEnv(is_file($this->envFile) ? (string) file_get_contents($this->envFile) : '', $set);
            $stream  = fopen('php://temp', 'r+');
            fwrite($stream, $content);
            rewind($stream);
            $curl  = curl_init();
            $error = $this->ftpPut($curl, $node['ftp'], ltrim(substr($this->envFile, strlen($this->root)), '/'), $stream, strlen($content));
            curl_close($curl);

            if ($error !== null) {
                $this->fail('ftpFailed', '.env', $error);
            }

            $steps[] = [$this->t('stepEnv', $node['name']), true, ''];
            $reply   = $this->callNode($node['url'], 'node-install', ['primary' => $primary], $job['key'], 120, 3);

            if (! ($reply['ok'] ?? false)) {
                $steps[] = [$this->t('stepInstall', $node['name']), false, (string) ($reply['error'] ?? '')];

                return ['ok' => false, 'steps' => $steps];
            }

            $steps[] = [$this->t('stepInstall', $node['name']), true, implode(' ', $reply['lines'] ?? [])];
        }

        $ok = true;

        if (! $job['first']) {
            foreach ($this->spreadNodes($job['nodes'], $node['name'])['steps'] as $step) {
                $steps[] = $step;
                $ok      = $ok && $step[1];
            }
        }

        unset($_SESSION['job']);

        if ($job['first'] && $node['ftp'] === null) {
            @unlink(rtrim($this->paths->writableDirectory, '/\\') . '/' . self::CODE_FILE);
            session_regenerate_id(true);
            $_SESSION['auth'] = hash('sha256', $job['key']);
        }

        return ['ok' => $ok, 'steps' => $steps, 'open' => $node['ftp'] !== null && $job['first'] ? $node['url'] . basename(__FILE__) : null];
    }

    /**
     * Gives every node the list of nodes (this one first, in its .env).
     */
    private function spreadNodes(string $list, ?string $except = null): array
    {
        $steps = [];
        $this->boot();
        $me = service('cluster')->nodeName();
        $this->setNodesHere($list);
        $steps[] = [$this->t('stepNodes', $me), true, ''];

        foreach ($this->nodes($list) as $name => $url) {
            if ($name === $me || $name === $except) {
                continue;
            }

            $nat     = $url === self::NAT;
            $reply   = $this->callNode($this->address($name, $url), 'node-nodes', ['nodes' => $list], $this->env()['cluster.clusterKey'], 60, $nat ? 1 : 2);
            $ok      = (bool) ($reply['ok'] ?? false);
            $steps[] = [$this->t('stepNodes', $name), $ok || $nat, $ok ? '' : ($nat ? $this->t('natLater') : (string) ($reply['error'] ?? ''))];
        }

        return ['ok' => ! in_array(false, array_column($steps, 1), true), 'steps' => $steps];
    }

    // ---------------------------------------------------- work on this node

    /** Starts CodeIgniter as public/index.php does, without running a request */
    private function boot(): void
    {
        if ($this->booted) {
            return;
        }

        define('FCPATH', $this->public . DIRECTORY_SEPARATOR);
        chdir(FCPATH);
        require_once $this->paths->systemDirectory . '/Boot.php';

        foreach (['definePathConstants', 'loadConstants', 'checkMissingExtensions', 'loadDotEnv', 'defineEnvironment', 'loadEnvironmentBootstrap',
            'loadCommonFunctions', 'loadAutoloader', 'setExceptionHandler', 'initializeKint', 'autoloadHelpers'] as $step) {
            $method = new ReflectionMethod(CodeIgniter\Boot::class, $step);
            $method->invoke(null, ...($method->getNumberOfParameters() > 0 ? [$this->paths] : []));
        }

        // As for any other request of the application
        date_default_timezone_set(config('App')->appTimezone);

        $this->booted = true;
    }

    /**
     * Migrations, peers and role. A node that joins a running cluster starts
     * with a full copy of the data from the primary.
     *
     * @return list<string>
     */
    private function installHere(?string $joinPrimary): array
    {
        return (new CI4Cluster\Libraries\Installer(service('cluster')))->install($joinPrimary);
    }

    private function setNodesHere(string $list): void
    {
        $me  = $this->env()['cluster.nodeName'] ?? '';
        $url = $this->nodes($list)[$me] ?? '';

        // Every node is visited at its own address: when that one changes
        $this->writeEnv(['cluster.nodes' => $list] + (! in_array($url, ['', self::NAT], true) && $url !== ($this->nodes()[$me] ?? '') ? ['app.baseURL' => $url] : []));
        $this->boot();
        config('Cluster')->nodes = $list;
        (new CI4Cluster\Libraries\Installer(service('cluster')))->install();
    }

    /** The status, also of a node whose database does not answer: it can be edited then */
    private function statusHere(): array
    {
        $env   = $this->env();
        $basic = ['name' => $env['cluster.nodeName'] ?? '', 'stopped' => ($env['cluster.stopped'] ?? '') === 'true'];
        $db    = ['db' => array_diff_key($this->databaseHere(), ['password' => 1])];

        try {
            return $basic + $this->stateHere() + $db;
        } catch (Throwable $e) {
            return $basic + ['ok' => false, 'error' => $e->getMessage()] + $db;
        }
    }

    private function stateHere(): array
    {
        $this->boot();
        $cluster = service('cluster');
        $state   = $cluster->state();
        $queue   = [null, null];

        try {
            $db    = $cluster->connection();
            $queue = [
                $db->table('queue_jobs')->where('queue', $cluster->config->queue)->countAllResults(),
                $db->table('queue_jobs_failed')->where('queue', $cluster->config->queue)->countAllResults(),
            ];
        } catch (Throwable) {
        }

        return [
            'ok'      => true,
            'role'    => $state['role'],
            'sync'    => $state['sync'],
            'epoch'   => $state['epoch'],
            'head'    => $state['head'],
            'primary' => $state['primary_name'],
            'healthy' => $cluster->healthy(),
            'tickAge' => $state['tick_at'] > 0 ? time() - $state['tick_at'] : null,
            'queue'   => $queue,
            'peers'   => array_map(static fn (array $p): array => ['name' => $p['name'], 'acked' => (int) $p['acked_seq'], 'error' => $p['last_error']]
                // Behind a NAT: where it connects from, as this node sees it
                + ($p['url'] === self::NAT ? ['ip' => $cluster->connector->mailbox()->address($p['name'])] : []), $cluster->peers()),
            'files'   => $cluster->files->state(),
            'nodes'   => $this->nodeList($cluster->nodes()),
            'base'    => config('App')->baseURL,
            'time'    => time(),
            'php'     => PHP_VERSION,
        ];
    }

    /** @return array<string, string> the database in this node's .env */
    private function databaseHere(): array
    {
        $env = $this->env();
        $db  = [];

        foreach (['DBDriver', 'hostname', 'port', 'database', 'username', 'password'] as $field) {
            $db[$field] = $env['database.default.' . $field] ?? '';
        }

        return $db['DBDriver'] === 'SQLite3' ? array_intersect_key($db, ['DBDriver' => 1, 'database' => 1]) : $db;
    }

    /**
     * A connection of its own, before the application starts.
     *
     * @return callable(string): list<array<string, mixed>> runs a query
     */
    private function connect(array $db): callable
    {
        if ($db['DBDriver'] === 'SQLite3') {
            $file = str_contains($db['database'], '/') ? $db['database'] : rtrim($this->paths->writableDirectory, '/\\') . '/' . $db['database'];
            $link = new SQLite3($file);
            $link->enableExceptions(true);
            $link->busyTimeout(5000);

            return static function (string $sql) use ($link): array {
                $result = $link->query($sql);
                $rows   = [];

                // Asking for rows would run a statement without any once more
                while ($result->numColumns() > 0 && $row = $result->fetchArray(SQLITE3_ASSOC)) {
                    $rows[] = $row;
                }

                return $rows;
            };
        }

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $link = mysqli_init();
        $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, 8);
        $link->real_connect($db['hostname'], $db['username'], $db['password'], $db['database'], (int) $db['port']);

        return static function (string $sql) use ($link): array {
            $result = $link->query($sql);

            return $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
        };
    }

    /**
     * Another database for this node, or another way to the same one. Accepted:
     * the same data; data of this node (the log says what it misses); an empty
     * database, which a replica fills with a full copy. The primary keeps its
     * data: it is the cluster's.
     */
    private function changeDatabase(array $new, string $primary): array
    {
        $old = $this->databaseHere();

        if (($new['password'] ?? null) === '') {
            $new['password'] = $old['password'] ?? ''; // the page never shows it: empty = as it was
        }

        if (array_replace($old, $new) === $old) {
            return ['ok' => true, 'changed' => false, 'copy' => false];
        }

        $env    = $this->env();
        $me     = $env['cluster.nodeName'];
        $prefix = $env['database.default.DBPrefix'] ?? '';
        $mark   = 'setup-' . bin2hex(random_bytes(12));
        $rows   = $prefix . 'cluster_rows';
        $role   = '';
        $from   = null;

        try {
            $from = $this->connect($old);
            $role = (string) ($from("SELECT role FROM {$prefix}cluster_state WHERE id = 1")[0]['role'] ?? '');
        } catch (Throwable) {
            $from = null; // the old one does not answer: that may be why it is being changed
        }

        try {
            $to     = $this->connect($new);
            $tables = array_column($to($new['DBDriver'] === 'SQLite3'
                ? "SELECT name AS t FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite%'"
                : 'SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), 't');
            $same = false;

            // The same database under other names? What is written on one side shows on the other
            if ($from !== null && in_array($rows, $tables, true)) {
                try {
                    $from("INSERT INTO {$rows} (tbl, pk_value, hash) VALUES ('', '{$mark}', '')");
                    $same = $to("SELECT pk_value FROM {$rows} WHERE tbl = '' AND pk_value = '{$mark}'") !== [];
                } finally {
                    $from("DELETE FROM {$rows} WHERE tbl = '' AND pk_value = '{$mark}'");
                }
            }

            $known = in_array($prefix . 'cluster_peers', $tables, true) ? array_column($to("SELECT name FROM {$prefix}cluster_peers"), 'name') : null;
        } catch (Throwable $e) {
            $this->fail('dbFailed', $e->getMessage());
        }

        if (! $same) {
            $others = array_keys(array_diff_key($this->nodes(), [$me => 1]));

            if ($tables !== [] && ($known === null || array_diff($known, $others) !== [] || array_diff($others, $known) !== [])) {
                $this->fail('dbNotOurs');
            }

            // With its database gone the role is not known: then somebody else must be the primary
            if ($role === 'primary' || ($tables === [] && $role === '' && in_array($primary, ['', $me], true))) {
                $this->fail('dbPrimary');
            }

            if ($role !== '' && $primary === '') {
                $this->fail('noPrimary');
            }
        }

        $before = (string) file_get_contents($this->envFile);
        $set    = [];

        foreach (['hostname', 'port', 'username', 'password', 'database', 'DBDriver'] as $field) {
            $set['database.default.' . $field] = $new[$field] ?? null;
        }

        try {
            $this->writeEnv($set);
            $this->boot();
            $this->installHere($same || $primary === '' ? null : $primary);
        } catch (Throwable $e) {
            file_put_contents($this->envFile, $before, LOCK_EX);

            throw $e;
        }

        return ['ok' => true, 'changed' => true, 'copy' => $tables === []];
    }

    private function checkDatabase(array $db): void
    {
        try {
            if ($db['DBDriver'] === 'SQLite3' && ! class_exists(SQLite3::class)) {
                throw new RuntimeException('SQLite3');
            }

            // An SQLite file is made by the application itself
            $db['DBDriver'] === 'SQLite3' || $this->connect($db);
        } catch (Throwable $e) {
            $this->fail('dbFailed', $e->getMessage());
        }
    }

    /** @return list<array{0: string, 1: bool}> */
    private function requirements(): array
    {
        $filters = (string) @file_get_contents($this->paths->appDirectory . '/Config/Filters.php');
        $tasks   = (string) @file_get_contents($this->paths->appDirectory . '/Config/Tasks.php');
        $vendor  = dirname($this->paths->systemDirectory, 3);

        return [
            ['PHP 8.2+', PHP_VERSION_ID >= 80200],
            ['curl', extension_loaded('curl')],
            [$this->t('reqPackage'), is_file($vendor . '/ci4-cluster/cluster/src/Cluster.php')],
            [$this->t('reqSetup'), str_contains($filters, 'clusterGateway') && str_contains($tasks, 'Cluster::schedule')],
            [$this->t('reqWritable'), is_writable($this->paths->writableDirectory)],
            [$this->t('reqEnv'), is_file($this->envFile) ? is_writable($this->envFile) : is_writable(dirname($this->envFile))],
        ];
    }

    // ------------------------------------------------ calls between scripts

    private function sign(string $key, string $op, string $body, int $time): string
    {
        return $time . '.' . hash_hmac('sha256', "setup|{$time}|{$op}|" . hash('sha256', $body), $key);
    }

    /** What is left for the nodes behind a NAT; works before the application is started */
    private function mailbox(): CI4Cluster\Libraries\Mailbox
    {
        if (! class_exists(CI4Cluster\Libraries\Mailbox::class, false)) {
            require_once $this->root . '/vendor/ci4-cluster/cluster/src/Libraries/Mailbox.php';
        }

        return new CI4Cluster\Libraries\Mailbox(rtrim($this->paths->writableDirectory, '/\\') . '/cluster/');
    }

    /** A signed call to the same script on another node */
    private function callNode(string $url, string $op, array $data, string $key, int $timeout = 6, int $tries = 1): array
    {
        $reply = ['ok' => false, 'error' => ''];

        for ($try = 0; $try < $tries; $try++) {
            if ($try > 0) {
                sleep(2);
            }

            $reply = $this->callNodes([$url => $data], $op, $key, $timeout)[$url];

            if ($reply['ok'] ?? false) {
                break;
            }
        }

        return $reply;
    }

    /**
     * The same call to several nodes at once.
     *
     * @param array<string, array> $calls address() => data
     *
     * @return array<string, array>
     */
    private function callNodes(array $calls, string $op, string $key, int $timeout): array
    {
        $multi   = curl_multi_init();
        $handles = $replies = $posted = [];

        foreach ($calls as $url => $data) {
            $body = json_encode($data ?: new stdClass());

            if (str_starts_with($url, self::NAT . ':')) {
                $name = substr($url, strlen(self::NAT) + 1);

                if ($this->mailbox()->connected($name)) {
                    $posted[$url] = [$name, $this->mailbox()->put($name, basename(__FILE__) . '?op=' . $op, $body,
                        ['Content-Type: application/json', 'Expect:', 'Accept-Language: ' . $this->lang, self::SIGNATURE . ': ' . $this->sign($key, $op, $body, time())])];
                } else {
                    $replies[$url] = ['ok' => false, 'error' => $this->t('natAway')];
                }

                continue;
            }

            $curl = curl_init($url . basename(__FILE__) . '?op=' . $op);
            curl_setopt_array($curl, [
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Expect:', 'Accept-Language: ' . $this->lang, self::SIGNATURE . ': ' . $this->sign($key, $op, $body, time())],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT        => $timeout,
            ]);
            curl_multi_add_handle($multi, $curl);
            $handles[$url] = $curl;
        }

        $until = microtime(true) + $timeout;

        do {
            curl_multi_exec($multi, $running);

            foreach ($posted as $url => [$name, $id]) {
                $reply = $this->mailbox()->reply($name, $id);

                if ($reply !== null || microtime(true) >= $until) {
                    $body          = json_decode($reply['body'] ?? '', true);
                    $replies[$url] = is_array($body) ? $body : ['ok' => false, 'error' => $reply === null ? $this->t('natAway') : 'HTTP ' . $reply['code']];
                    $this->mailbox()->forget($name, $id);
                    unset($posted[$url]);
                }
            }

            if ($running > 0 && curl_multi_select($multi, $posted === [] ? 1.0 : 0.02) === -1) {
                usleep(1000);
            } elseif ($running === 0 && $posted !== []) {
                usleep(20_000);
            }
        } while ($running > 0 || $posted !== []);

        foreach ($handles as $url => $curl) {
            $reply         = json_decode((string) curl_multi_getcontent($curl), true);
            $replies[$url] = is_array($reply) ? $reply : ['ok' => false, 'error' => curl_error($curl) ?: 'HTTP ' . curl_getinfo($curl, CURLINFO_RESPONSE_CODE)];
            curl_multi_remove_handle($multi, $curl);
        }

        curl_multi_close($multi);

        return $replies;
    }

    /** A call from another node's script: only with the signature of the cluster key */
    private function fromNode(string $op): array
    {
        $key  = $this->env()['cluster.clusterKey'] ?? '';
        $body = (string) file_get_contents('php://input');
        [$time, $hash] = explode('.', (string) ($_SERVER['HTTP_X_SETUP_SIGNATURE'] ?? ''), 2) + ['', ''];

        if (strlen($key) < 32 || abs(time() - (int) $time) > 300 || ! hash_equals($this->sign($key, $op, $body, (int) $time), $time . '.' . $hash)) {
            throw new ClusterSetupError('denied', 403);
        }

        return $this->nodeOp($op, (array) json_decode($body, true));
    }

    /** What a node does itself, asked by the page on it or on another node */
    private function nodeOp(string $op, array $in): array
    {
        switch ($op) {
            case 'node-install':
                $this->boot();

                return ['ok' => true, 'lines' => $this->installHere(isset($in['primary']) ? (string) $in['primary'] : null)];

            case 'node-nodes':
                $list = (string) ($in['nodes'] ?? '');

                if (! isset($this->nodes($list)[$this->env()['cluster.nodeName'] ?? ''])) {
                    throw new ClusterSetupError('this node is not in the list', 400);
                }

                $this->setNodesHere($list);

                return ['ok' => true];

            case 'node-status':
                return $this->statusHere();

            case 'node-stop':
                try {
                    $this->boot();
                    $primary = service('cluster')->isPrimary();
                } catch (Throwable) {
                    $primary = false; // without its database it leads nothing
                }

                if ($primary) {
                    $this->fail('stopPrimary');
                }

                $this->writeEnv(['cluster.stopped' => 'true']);

                return ['ok' => true];

            case 'node-start':
                $this->writeEnv(['cluster.stopped' => null]);

                return ['ok' => true];

            case 'node-handover':
                $this->boot();

                return ['ok' => true, 'primary' => service('cluster')->handOver((string) ($in['to'] ?? ''))];

            case 'node-database':
                return $this->changeDatabase((array) ($in['db'] ?? []), (string) ($in['primary'] ?? ''));

            case 'node-remove':
                $this->boot();

                return $this->removeHere((string) ($in['node'] ?? ''));

            case 'node-tick':
                $this->boot();

                $ran = service('cluster')->tick([]);
                // Behind a NAT, with this page open and no cron yet: the connections are kept by the page
                service('cluster')->connector->run(10);

                return ['ok' => true, 'ran' => $ran];

            case 'node-join':
                return $this->admit((string) ($in['name'] ?? ''));
        }

        throw new ClusterSetupError('denied', 404);
    }

    // ----------------------------------------------------------- monitoring

    /** Every node checked, and a test write followed from the primary to the replicas */
    private function check(): array
    {
        session_write_close();
        $this->boot();
        $checks = service('cluster')->doctor->run();

        foreach ($checks as $i => $check) {
            $key                 = preg_replace('/^(http|nat)\..*$/', '$1', $check['check']);
            $checks[$i]['label'] = lang('Cluster.check.' . $key, [], $this->lang) . (preg_match('/^(?:http|nat)\.(.+)$/', $check['check'], $m) === 1 ? ' ' . $m[1] : '');
        }

        return ['ok' => true, 'checks' => $checks];
    }

    /**
     * This server, which cannot be reached from outside, becomes a node of a
     * running cluster: it asks one of the nodes to be let in. The application
     * is already here.
     */
    private function join(array $in): array
    {
        if ($this->installed()) {
            $this->fail('denied');
        }

        if ($this->code() === '' || ! hash_equals($this->code(), trim((string) ($in['code'] ?? '')))) {
            $this->fail('badCode', self::CODE_FILE);
        }

        $joined = $this->enter($in);
        $steps  = $joined['steps'];
        $this->boot();
        $steps[] = [$this->t('stepInstall', $joined['name']), true, implode(' ', $this->installHere($joined['primary']))];

        @unlink(rtrim($this->paths->writableDirectory, '/\\') . '/' . self::CODE_FILE);
        session_regenerate_id(true);
        $_SESSION['auth'] = hash('sha256', $joined['key']);

        return ['ok' => true, 'steps' => $steps];
    }

    /**
     * Asks a node of the cluster to let this one in and writes the settings;
     * the installation itself is left to the caller. Also used by
     * "php spark cluster:join".
     *
     * @return array{name: string, key: string, nodes: string, primary: string, steps: list<array>}
     */
    public function enter(array $in): array
    {
        if (! isset($this->paths)) {
            $this->locate();
        }

        $name = trim((string) ($in['name'] ?? ''));
        $url  = rtrim(trim((string) ($in['url'] ?? '')), '/') . '/';
        $peer = rtrim(trim((string) ($in['peer'] ?? '')), '/') . '/';
        $key  = trim((string) ($in['key'] ?? ''));

        if (preg_match('/^[A-Za-z0-9_-]{1,32}$/', $name) !== 1) {
            $this->fail('badName');
        }

        $this->checkUrl($url);
        $this->checkUrl($peer);

        if (strlen($key) < 32 || preg_match('/^[A-Za-z0-9_-]+$/', $key) !== 1) {
            $this->fail('badClusterKey');
        }

        foreach ($this->requirements() as [$label, $ok]) {
            if (! $ok) {
                $this->fail('missing', $label);
            }
        }

        $db = $this->databaseFrom($in);

        try {
            $query  = $this->connect($db);
            $tables = $query($db['DBDriver'] === 'SQLite3'
                ? "SELECT name AS t FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite%'"
                : 'SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        } catch (Throwable $e) {
            $this->fail('dbFailed', $e->getMessage());
        }

        // The copy from the primary replaces everything in it; only a node with
        // two-way tables keeps its database, and gets the tables in $in['receives']
        if (isset($in['receives'])) {
            $taken = array_intersect(array_column($tables, 't'), (array) $in['receives']);

            if ($taken !== []) {
                $this->fail('dbNotEmpty', $db['database'] . ' (' . implode(', ', $taken) . ')');
            }
        } elseif ($tables !== []) {
            $this->fail('dbNotEmpty', $db['database']);
        }

        $reply = $this->callNode($peer, 'node-join', ['name' => $name], $key, 120);

        if (! ($reply['ok'] ?? false)) {
            $this->fail('joinRefused', $peer, (string) ($reply['error'] ?? ''));
        }

        $steps = [[$this->t('stepJoin', $peer), true, ''], ...($reply['steps'] ?? [])];
        $this->writeEnv($this->envFor(['name' => $name, 'url' => $url, 'db' => $db], (string) $reply['nodes'], $key));

        return ['name' => $name, 'key' => $key, 'nodes' => (string) $reply['nodes'], 'primary' => (string) $reply['primary'], 'steps' => $steps];
    }

    /** The other side of join(): the new node goes into the list of all nodes */
    private function admit(string $name): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,32}$/', $name) !== 1) {
            $this->fail('badName');
        }

        $nodes = $this->nodes();

        // Asked again after a problem on its side: it is in already
        if (($nodes[$name] ?? self::NAT) !== self::NAT) {
            $this->fail('nodeExists');
        }

        $primary = '';

        foreach ($this->overview()['nodes'] as $one) {
            if ($one['url'] !== self::NAT && (! $one['ok'] || $one['nodes'] !== $this->nodeList($nodes))) {
                $this->fail('notAllReachable', $one['name']);
            }

            $primary = ($one['role'] ?? '') === 'primary' ? $one['name'] : $primary;
        }

        if ($primary === '') {
            $this->fail('noPrimary');
        }

        if (isset($nodes[$name])) {
            return ['ok' => true, 'nodes' => $this->nodeList($nodes), 'primary' => $primary, 'steps' => []];
        }

        $nodes[$name] = self::NAT;
        $spread       = $this->spreadNodes($this->nodeList($nodes), $name);

        return ['ok' => $spread['ok'], 'nodes' => $this->nodeList($nodes), 'primary' => $primary, 'steps' => $spread['steps'],
            'error' => implode(' ', array_column(array_filter($spread['steps'], static fn (array $s): bool => ! $s[1]), 2))];
    }

    private function overview(): array
    {
        session_write_close(); // the page asks for several things at once
        $mine    = $this->statusHere();
        $this->boot();
        $key   = $this->env()['cluster.clusterKey'];
        $nodes = $this->nodes();
        $others  = array_diff_key($nodes, [$mine['name'] => 1]);
        $replies = $this->callNodes(array_fill_keys(array_map($this->address(...), array_keys($others), $others), []), 'node-status', $key, 6);
        $list    = [];

        foreach ($nodes as $name => $url) {
            $status = $name === $mine['name'] ? $mine : $replies[$this->address($name, $url)];
            $list[] = ['name' => $name, 'url' => $url, 'here' => $name === $mine['name']] + $status + ['ok' => false, 'nodes' => '', 'stopped' => false];
        }

        // The public address of those behind a NAT: the others have seen it
        $seen = [];

        foreach ($list as $one) {
            foreach ($one['peers'] ?? [] as $peer) {
                if (($peer['ip'] ?? '') !== '') {
                    $seen[$peer['name']] = $peer['ip'];
                }
            }
        }

        foreach ($list as $i => $one) {
            if ($one['url'] === self::NAT) {
                $list[$i]['ip'] = $seen[$one['name']] ?? '';
            }
        }

        $heads = array_column(array_filter($list, static fn ($n) => $n['ok']), 'head');

        return [
            'ok'        => true,
            'nodes'     => $list,
            'head'      => $heads === [] ? 0 : max($heads),
            'primaries' => count(array_filter($list, static fn ($n) => $n['ok'] && $n['role'] === 'primary')),
            'sameNodes' => count(array_unique(array_column(array_filter($list, static fn ($n) => $n['ok']), 'nodes'))) <= 1,
            'tick'      => 'cluster/tick?key=' . config('Cluster')->tickToken(),
            'time'      => time(),
        ];
    }

    /** Work on one node, wherever this page is open */
    private function onNode(string $node, string $op, array $data = [], int $timeout = 60, ?string $url = null): array
    {
        $url ??= $this->address($node, $this->nodes()[$node] ?? $this->fail('denied'));
        session_write_close();

        return $node === ($this->env()['cluster.nodeName'] ?? '')
            ? $this->nodeOp($op, $data)
            : $this->callNode($url, $op, $data, $this->env()['cluster.clusterKey'], $timeout);
    }

    /** Stops a node. The primary gives its role away first */
    private function stop(string $node): array
    {
        $nodes = array_column($this->overview()['nodes'], null, 'name');
        $one   = $nodes[$node] ?? $this->fail('denied');
        $vote  = array_filter($nodes, static fn (array $n): bool => $n['url'] !== self::NAT);
        $rest  = array_filter($vote, static fn (array $n): bool => $n['name'] !== $node && $n['ok'] && ! $n['stopped'] && $n['sync'] === 'ok');

        // What is left must be able to go on: a majority of all nodes that vote, stopped ones included
        if ($one['url'] !== self::NAT && count($rest) < (count($vote) > 2 ? intdiv(count($vote), 2) + 1 : 1)) {
            $this->fail('stopQuorum');
        }

        $primary = null;

        if (($one['role'] ?? '') === 'primary') {
            $reply = $this->onNode($node, 'node-handover');

            if (! ($reply['ok'] ?? false)) {
                return $reply;
            }

            $primary = $reply['primary'];
        }

        return $this->onNode($node, 'node-stop') + ['primary' => $primary];
    }

    private function makePrimary(string $node): array
    {
        $this->boot();
        $primary = service('cluster')->state()['primary_name'];

        return isset($this->nodes()[$primary]) ? $this->onNode($primary, 'node-handover', ['to' => $node]) : $this->fail('noPrimary');
    }

    /**
     * Changes the address and the database of a node. The name stays: the other
     * nodes know it by it.
     */
    private function edit(array $in): array
    {
        $name  = (string) ($in['node'] ?? '');
        $nodes = $this->nodes();
        $old   = $nodes[$name] ?? $this->fail('denied');
        $url   = rtrim(trim((string) ($in['url'] ?? '')), '/') . '/';
        $key   = $this->env()['cluster.clusterKey'];
        $steps = [];

        // Behind a NAT: no address the others could use
        if ($old === self::NAT) {
            $url = $old;
        } else {
            $this->checkUrl($url);
        }

        session_write_close();

        if ($url !== $old) {
            if (in_array($url, $nodes, true)) {
                $this->fail('nodeExists');
            }

            // The new address must lead to the same node already
            $there = $this->callNode($url, 'node-status', [], $key, 10, 2);

            if (($there['name'] ?? '') !== $name) {
                $this->fail('notThisNode', $url, $name);
            }
        }

        // Before anything else here: the application must not start with the old database
        if (trim((string) ($in['dbName'] ?? '')) !== '') {
            $db      = $this->databaseFrom($in);
            $primary = '';

            foreach ($this->callNodes(array_fill_keys(array_values(array_diff($this->nodesBut($name), [self::NAT])), []), 'node-status', $key, 8) as $reply) {
                $primary = ($reply['role'] ?? '') === 'primary' && ($reply['ok'] ?? false) ? $reply['name'] : $primary;
            }

            $reply = $this->onNode($name, 'node-database', ['db' => $db, 'primary' => $primary], 120, $this->address($name, $url));

            if (! ($reply['ok'] ?? false)) {
                return $reply;
            }

            if ($reply['changed']) {
                $steps[] = [$this->t($reply['copy'] ? 'stepDatabaseCopy' : 'stepDatabase', $name), true, ''];
            }
        }

        if ($url === $old) {
            return ['ok' => true, 'steps' => $steps];
        }

        $spread = $this->spreadNodes($this->nodeList(array_replace($nodes, [$name => $url])));

        return ['ok' => $spread['ok'], 'steps' => [...$steps, ...$spread['steps']]];
    }

    /** Takes a node out of the cluster; the primary does it, wherever this page is open */
    private function remove(string $node): array
    {
        $this->boot();
        $cluster = service('cluster');

        if ($cluster->isPrimary()) {
            return $this->removeHere($node);
        }

        $url = $cluster->publicNodes()[$cluster->state()['primary_name']] ?? $this->fail('noPrimary');

        return $this->callNode($url, 'node-remove', ['node' => $node], $this->env()['cluster.clusterKey'], 60);
    }

    /** On the primary. The nodes that did not answer still have the old list */
    private function removeHere(string $node): array
    {
        return ['ok' => true, 'missed' => service('cluster')->removeNode($node)];
    }

    /** Runs the periodic work of one node now (the page does it while it is open) */
    private function tick(string $node): array
    {
        $nodes = $this->nodes();
        $this->boot();

        if ($node === service('cluster')->nodeName()) {
            session_write_close();

            return ['ok' => true, 'ran' => service('cluster')->tick([])];
        }

        if (! isset($nodes[$node])) {
            $this->fail('denied');
        }

        session_write_close();

        return $this->callNode($this->address($node, $nodes[$node]), 'node-tick', [], $this->env()['cluster.clusterKey'], 40);
    }

    // ------------------------------------------------------------------ FTP

    private function ftpOptions(array $ftp, string $path): array
    {
        $path = implode('/', array_map(rawurlencode(...), array_filter(explode('/', $ftp['path'] . '/' . $path), static fn ($p) => $p !== '')));

        return [
            CURLOPT_URL                     => "ftp://{$ftp['host']}:{$ftp['port']}/{$path}",
            CURLOPT_USERNAME                => $ftp['user'],
            CURLOPT_PASSWORD                => $ftp['pass'],
            CURLOPT_USE_SSL                 => ['try' => CURLUSESSL_TRY, 'always' => CURLUSESSL_ALL, 'never' => CURLUSESSL_NONE][$ftp['tls']],
            CURLOPT_SSL_VERIFYPEER          => $ftp['verify'],
            CURLOPT_SSL_VERIFYHOST          => $ftp['verify'] ? 2 : 0,
            // With TLS 1.3, Pure-FTPd often answers 451 to a complete upload by libcurl
            CURLOPT_SSLVERSION              => CURL_SSLVERSION_TLSv1_2 | CURL_SSLVERSION_MAX_TLSv1_2,
            CURLOPT_FTP_CREATE_MISSING_DIRS => 1,
            CURLOPT_CONNECTTIMEOUT          => 10,
            CURLOPT_TIMEOUT                 => 120,
            CURLOPT_RETURNTRANSFER          => true,
        ];
    }

    /**
     * Uploads one file; the handle keeps the connection for the next.
     *
     * @param resource $stream
     *
     * @return string|null what went wrong
     */
    private function ftpPut($curl, array $ftp, string $path, $stream, int $size): ?string
    {
        curl_setopt_array($curl, $this->ftpOptions($ftp, $path) + [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => $size]);
        $done = curl_exec($curl);

        // A server that accepts nothing older than TLS 1.3
        if ($done === false && curl_errno($curl) === CURLE_SSL_CONNECT_ERROR) {
            rewind($stream);
            curl_setopt($curl, CURLOPT_SSLVERSION, CURL_SSLVERSION_DEFAULT);
            $done = curl_exec($curl);
        }

        $error = $done === false ? curl_error($curl) : null;
        fclose($stream);

        return $error;
    }

    /**
     * The account works, can write, and its folder is what the node's address
     * serves: a file put in the public folder must come back over HTTP.
     */
    private function checkFtp(array $node): void
    {
        $public = ltrim(substr($this->public, strlen($this->root)), '/');
        $name   = 'cluster-setup-check-' . bin2hex(random_bytes(6)) . '.txt';
        $token  = bin2hex(random_bytes(16));
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $token);
        rewind($stream);

        $curl  = curl_init();
        $error = $this->ftpPut($curl, $node['ftp'], $public . '/' . $name, $stream, strlen($token));

        if ($error !== null) {
            curl_close($curl);
            $this->fail('ftpFailed', $node['ftp']['host'], $error);
        }

        $http = curl_init($node['url'] . $name);
        curl_setopt_array($http, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false]);
        $seen = (string) curl_exec($http);
        curl_close($http);

        // Remove the check file whatever the answer was. On a new connection:
        // the command is relative to the folder the account lands in
        curl_close($curl);
        $curl = curl_init();
        $options = $this->ftpOptions($node['ftp'], '');
        curl_setopt_array($curl, [CURLOPT_URL => rtrim($options[CURLOPT_URL], '/') . '/', CURLOPT_NOBODY => true, CURLOPT_FTP_CREATE_MISSING_DIRS => 0,
            CURLOPT_QUOTE => ['DELE ' . trim($node['ftp']['path'] . '/' . $public . '/' . $name, '/')]] + $options);
        curl_exec($curl);
        curl_close($curl);

        if (trim($seen) !== $token) {
            $this->fail('ftpNotSite', $node['url'], ($node['ftp']['path'] === '' ? '' : $node['ftp']['path'] . '/') . $public);
        }
    }

    /**
     * The application as it must arrive on a new node, relative to its root.
     * Of the writable folder only the skeleton goes: data stays on its node.
     *
     * @return list<string>
     */
    private function manifest(): array
    {
        if (dirname($this->public) !== $this->root) {
            $this->fail('badLayout');
        }

        $writable = trim(substr(str_replace('\\', '/', (string) realpath($this->paths->writableDirectory)), strlen($this->root)), '/');
        $files    = $seen = [];
        $walk     = function (string $dir) use (&$walk, &$files, &$seen, $writable): void {
            // Links are followed (Composer may link packages), each real folder once
            $real = (string) realpath($this->root . '/' . $dir);

            if (isset($seen[$real])) {
                return;
            }

            $seen[$real] = true;

            foreach (scandir($real) ?: [] as $entry) {
                $path = ltrim($dir . '/' . $entry, '/');
                $full = $this->root . '/' . $path;

                if ($entry === '.' || $entry === '..' || in_array($entry, self::SKIP, true) || ! file_exists($full)) {
                    continue;
                }

                $inWritable = $writable !== '' && str_starts_with($path . '/', $writable . '/');

                if (is_dir($full)) {
                    // writable itself and the folders right under it
                    if (! $inWritable || substr_count($path, '/') <= substr_count($writable, '/') + 1) {
                        $walk($path);
                    }
                } elseif (! $inWritable || in_array($entry, ['index.html', '.htaccess'], true)) {
                    $files[] = $path;
                }
            }
        };
        $walk('');
        sort($files);

        return $files;
    }

    // ----------------------------------------------------------------- page

    private function t(string $key, string ...$args): string
    {
        static $texts = [
            'en' => [
                'title' => 'Cluster setup', 'noApp' => 'Put this file in the public folder of the application.', 'denied' => 'Access denied.',
                'tooMany' => 'Too many wrong keys. Try again in a few minutes.', 'badKey' => 'Wrong key.',
                'envNotWritable' => 'Cannot write %s. Make it writable, or create it by hand.', 'badName' => 'Node name: letters, digits, - and _ only.',
                'badUrl' => 'The address must look like https://n1.example.com/', 'badDb' => 'Give the database.', 'badFtp' => 'Give the FTP server, user and folder.',
                'badClusterKey' => 'The cluster key needs at least 32 letters, digits, - or _.', 'badCode' => 'Wrong installation code. It is the content of the file %s in the writable folder.',
                'code' => 'Installation code', 'codeHelp' => 'the content of the file %s in the writable folder; read it by FTP', 'missing' => 'Not ready: %s',
                'nodeExists' => 'A node with this name or address already exists.', 'needFtp' => 'A new node must be on another address than this one.',
                'notAllReachable' => 'Node %s does not answer or has another list of nodes. Nodes are added only while all are reachable.',
                'noJob' => 'Nothing to continue. Start again from the form.', 'ftpFailed' => 'FTP: %s: %s',
                'ftpNotSite' => 'The file uploaded by FTP did not appear at %s. The FTP folder must be the one whose "%s" folder that address serves.',
                'badLayout' => 'The public folder must be directly inside the application folder to copy it to another node.',
                'dbFailed' => 'Cannot connect to the database: %s', 'stepInstall' => 'Install %s', 'stepEnv' => 'Write the settings of %s', 'stepNodes' => 'Tell %s about the nodes',
                'reqPackage' => 'the cluster package in vendor/', 'reqSetup' => '"php spark shield:setup" and "php spark cluster:setup" were run', 'reqWritable' => 'the writable folder can be written', 'reqEnv' => 'the .env file can be written',
                'first' => 'First node', 'firstHelp' => 'This becomes the primary. The other nodes are added from here afterwards, one at a time.',
                'add' => 'Add a node', 'addHelp' => 'The application on this node is copied to the new one by FTP, with this script. Its database must exist and be empty.',
                'node' => 'Node', 'name' => 'Name', 'url' => 'Address of the node', 'key' => 'Cluster key',
                'keyHelp' => 'Keep it: it is the password of this page and of cluster/control on every node.', 'database' => 'Database', 'driver' => 'Type', 'host' => 'Server', 'port' => 'Port',
                'dbName' => 'Name', 'user' => 'User', 'password' => 'Password', 'ftp' => 'FTP account of the node',
                'ftpHelp' => 'Used now to copy the files; never stored.', 'ftpFirstHelp' => 'Needed only when the node is on another server than this page.',
                'folder' => 'Folder of the application', 'folderHelp' => 'relative to where the FTP account lands; empty = that folder', 'security' => 'Encryption',
                'tlsTry' => 'TLS if the server offers it', 'tlsAlways' => 'TLS only', 'tlsNever' => 'none', 'verify' => 'verify the certificate', 'install' => 'Install', 'addButton' => 'Copy and install',
                'checking' => 'Checking…', 'uploading' => 'Copying files: %s of %s', 'finishing' => 'Installing…', 'done' => 'Done.', 'failed' => 'Stopped. Fix the problem and press the button again: copying goes on where it stopped.',
                'openThere' => 'The node is installed. Continue on it:', 'login' => 'Enter', 'logout' => 'Leave', 'monitor' => 'Monitoring', 'checkTitle' => 'Verification', 'checkRun' => 'Check now', 'checkHelp' => 'Checks every node, compares them, and follows a test write (a table made and dropped for it) from the primary to the replicas.', 'checkWorking' => 'Checking…', 'checkName' => 'Check', 'checkDetail' => 'Details', 'requirements' => 'Before installing',
                'role' => 'Role', 'state' => 'State', 'position' => 'Position', 'health' => 'Health', 'files' => 'Files', 'filesOff' => 'off', 'filesToGo' => '%s to go', 'filesHeld' => '%s removals held back', 'queue' => 'Queue', 'lastTick' => 'Last tick', 'noAnswer' => 'no answer', 'here' => 'this node',
                'behind' => 'behind by %s', 'never' => 'never', 'secondsAgo' => '%s s ago', 'pending' => '%s waiting, %s failed', 'healthy' => 'ok', 'unhealthy' => 'not ok',
                'warnPrimaries' => 'There must be exactly one primary; now there are %s.', 'warnNodes' => 'The nodes do not have the same list of nodes.', 'fixNodes' => 'Send this node\'s list to all',
                'warnTwo' => 'With two nodes there is no automatic failover and no majority confirmation. Add a third.', 'warnOne' => 'A single node: nothing is replicated yet.',
                'warnHttp' => 'This page is not on HTTPS: keys and passwords travel unprotected.', 'keepTicking' => 'run the periodic work of the nodes while this page is open',
                'cron' => 'Without this page the nodes need the tick every minute, from the hosting cron or an external service:', 'updated' => 'updated',
                'join' => 'join an existing cluster: this server cannot be reached from the internet', 'joinPeer' => 'Address of a node of the cluster',
                'joinHelp' => 'Put the key of that cluster above, and an empty database below. This server opens all the connections; it does not vote and is never the primary.',
                'joinRefused' => '%s did not let this node in: %s', 'dbNotEmpty' => 'The database %s is not empty: the copy from the cluster would replace what is in it. Give an empty one.',
                'stepJoin' => 'Let in by %s', 'natAway' => 'behind a NAT, not connected now', 'natLater' => 'behind a NAT: gets the list when it connects', 'nat' => 'behind a NAT',
                'edit' => 'Edit', 'stop' => 'Stop', 'start' => 'Start', 'makePrimary' => 'Make primary', 'save' => 'Save', 'cancel' => 'Cancel', 'stopped' => 'stopped', 'saved' => 'Saved.',
                'editTitle' => 'Edit node %s', 'editHelp' => 'The name cannot be changed. The new address must already lead to this node. The new database must be the same one, or empty: an empty one is filled with a full copy from the primary.',
                'passwordHelp' => 'empty = as it is now', 'stopAsk' => 'Stop %s? It receives no data and answers visitors with 503 until it is started again.',
                'stopAskPrimary' => 'Stop %s? It is the primary: another node takes over first. Then it receives no data and answers visitors with 503 until it is started again.',
                'primaryAsk' => 'Make %s the primary?', 'nowPrimary' => '%s is now the primary.', 'nowStopped' => '%s is stopped.', 'nowStarted' => '%s is started and is catching up.',
                'warnStopped' => 'Stopped: %s. While a node is stopped, another one failing may stop all writes.',
                'stopPrimary' => 'The primary cannot be stopped before another node takes over.', 'stopQuorum' => 'The other nodes could not go on: too few of them are running and up to date.',
                'notThisNode' => '%s does not lead to node %s. Point the address to it first, with this script reachable there.',
                'dbNotOurs' => 'That database is not empty and is not of this node.', 'dbPrimary' => 'The primary must keep its data. Make another node the primary first, then change the database of this one.',
                'stepDatabase' => 'The database of %s', 'stepDatabaseCopy' => 'The database of %s: empty, the full copy has started',
                'remove' => 'Remove', 'noPrimary' => 'No primary is known now. Try again after one is elected.', 'removed' => '%s was taken out of the cluster.',
                'removeAsk' => 'Take %s out of the cluster? It stops receiving data and keeps its files and database. To come back it must be added again, and its data is then replaced.',
                'removeMissed' => 'Did not answer and still have the old list: %s. When they answer, send them the list.',
            ],
            'ro' => [
                'title' => 'Configurare cluster', 'noApp' => 'Puneți acest fișier în folderul public al aplicației.', 'denied' => 'Acces refuzat.',
                'tooMany' => 'Prea multe chei greșite. Încercați din nou peste câteva minute.', 'badKey' => 'Cheie greșită.',
                'envNotWritable' => 'Nu pot scrie %s. Dați drept de scriere sau creați fișierul manual.', 'badName' => 'Numele nodului: doar litere, cifre, - și _.',
                'badUrl' => 'Adresa trebuie să arate ca https://n1.example.com/', 'badDb' => 'Completați baza de date.', 'badFtp' => 'Completați serverul FTP, utilizatorul și folderul.',
                'badClusterKey' => 'Cheia clusterului are nevoie de cel puțin 32 de litere, cifre, - sau _.', 'badCode' => 'Cod de instalare greșit. Este conținutul fișierului %s din folderul writable.',
                'code' => 'Cod de instalare', 'codeHelp' => 'conținutul fișierului %s din folderul writable; îl citiți prin FTP', 'missing' => 'Nepregătit: %s',
                'nodeExists' => 'Există deja un nod cu acest nume sau această adresă.', 'needFtp' => 'Un nod nou trebuie să fie la altă adresă decât acesta.',
                'notAllReachable' => 'Nodul %s nu răspunde sau are altă listă de noduri. Nodurile se adaugă doar când toate răspund.',
                'noJob' => 'Nimic de continuat. Porniți din nou din formular.', 'ftpFailed' => 'FTP: %s: %s',
                'ftpNotSite' => 'Fișierul urcat prin FTP nu a apărut la %s. Folderul FTP trebuie să fie cel al cărui folder „%s” este servit de acea adresă.',
                'badLayout' => 'Folderul public trebuie să fie direct în folderul aplicației ca să poată fi copiată pe alt nod.',
                'dbFailed' => 'Nu mă pot conecta la baza de date: %s', 'stepInstall' => 'Instalare %s', 'stepEnv' => 'Scrierea setărilor pentru %s', 'stepNodes' => 'Anunțarea lui %s despre noduri',
                'reqPackage' => 'pachetul cluster în vendor/', 'reqSetup' => 's-au rulat „php spark shield:setup” și „php spark cluster:setup”', 'reqWritable' => 'folderul writable poate fi scris', 'reqEnv' => 'fișierul .env poate fi scris',
                'first' => 'Primul nod', 'firstHelp' => 'Acesta devine primar. Celelalte noduri se adaugă apoi de aici, câte unul.',
                'add' => 'Adaugă un nod', 'addHelp' => 'Aplicația de pe acest nod este copiată pe cel nou prin FTP, împreună cu acest script. Baza lui de date trebuie să existe și să fie goală.',
                'node' => 'Nod', 'name' => 'Nume', 'url' => 'Adresa nodului', 'key' => 'Cheia clusterului',
                'keyHelp' => 'Păstrați-o: este parola acestei pagini și a paginii cluster/control de pe fiecare nod.', 'database' => 'Baza de date', 'driver' => 'Tip', 'host' => 'Server', 'port' => 'Port',
                'dbName' => 'Nume', 'user' => 'Utilizator', 'password' => 'Parolă', 'ftp' => 'Contul FTP al nodului',
                'ftpHelp' => 'Folosit acum pentru copierea fișierelor; nu se păstrează.', 'ftpFirstHelp' => 'Necesar doar când nodul este pe alt server decât această pagină.',
                'folder' => 'Folderul aplicației', 'folderHelp' => 'relativ la locul în care intră contul FTP; gol = chiar acel folder', 'security' => 'Criptare',
                'tlsTry' => 'TLS dacă serverul îl oferă', 'tlsAlways' => 'doar TLS', 'tlsNever' => 'fără', 'verify' => 'verifică certificatul', 'install' => 'Instalează', 'addButton' => 'Copiază și instalează',
                'checking' => 'Verific…', 'uploading' => 'Copiez fișierele: %s din %s', 'finishing' => 'Instalez…', 'done' => 'Gata.', 'failed' => 'Oprit. Rezolvați problema și apăsați din nou butonul: copierea continuă de unde a rămas.',
                'openThere' => 'Nodul este instalat. Continuați pe el:', 'login' => 'Intră', 'logout' => 'Ieșire', 'monitor' => 'Monitorizare', 'checkTitle' => 'Verificare', 'checkRun' => 'Verifică acum', 'checkHelp' => 'Verifică fiecare nod, le compară între ele și urmărește o scriere de probă (o tabelă creată și ștearsă pentru asta) de la primar la replici.', 'checkWorking' => 'Se verifică…', 'checkName' => 'Verificare', 'checkDetail' => 'Detalii', 'requirements' => 'Înainte de instalare',
                'role' => 'Rol', 'state' => 'Stare', 'position' => 'Poziție', 'health' => 'Sănătate', 'files' => 'Fișiere', 'filesOff' => 'oprit', 'filesToGo' => 'mai sunt %s', 'filesHeld' => '%s ștergeri reținute', 'queue' => 'Coadă', 'lastTick' => 'Ultimul tick', 'noAnswer' => 'nu răspunde', 'here' => 'acest nod',
                'behind' => 'în urmă cu %s', 'never' => 'niciodată', 'secondsAgo' => 'acum %s s', 'pending' => '%s în așteptare, %s eșuate', 'healthy' => 'ok', 'unhealthy' => 'probleme',
                'warnPrimaries' => 'Trebuie să existe exact un primar; acum sunt %s.', 'warnNodes' => 'Nodurile nu au aceeași listă de noduri.', 'fixNodes' => 'Trimite tuturor lista acestui nod',
                'warnTwo' => 'Cu două noduri nu există failover automat și nici confirmare majoritară. Adăugați al treilea.', 'warnOne' => 'Un singur nod: încă nu se replică nimic.',
                'warnHttp' => 'Pagina nu este pe HTTPS: cheile și parolele circulă neprotejate.', 'keepTicking' => 'rulează lucrul periodic al nodurilor cât timp pagina e deschisă',
                'cron' => 'Fără această pagină, nodurile au nevoie de tick în fiecare minut, din cronul hostingului sau dintr-un serviciu extern:', 'updated' => 'actualizat',
                'join' => 'intră într-un cluster existent: acest server nu este accesibil din internet', 'joinPeer' => 'Adresa unui nod din cluster',
                'joinHelp' => 'Sus puneți cheia acelui cluster, iar jos o bază de date goală. Acest server deschide el toate conexiunile; nu votează și nu devine primar.',
                'joinRefused' => '%s nu a primit acest nod: %s', 'dbNotEmpty' => 'Baza de date %s nu este goală: copia din cluster ar înlocui ce e în ea. Dați una goală.',
                'stepJoin' => 'Primit de %s', 'natAway' => 'în spatele unui NAT, neconectat acum', 'natLater' => 'în spatele unui NAT: primește lista când se conectează', 'nat' => 'în spatele unui NAT',
                'edit' => 'Editează', 'stop' => 'Oprește', 'start' => 'Pornește', 'makePrimary' => 'Fă primar', 'save' => 'Salvează', 'cancel' => 'Renunță', 'stopped' => 'oprit', 'saved' => 'Salvat.',
                'editTitle' => 'Editarea nodului %s', 'editHelp' => 'Numele nu se poate schimba. Adresa nouă trebuie să ducă deja la acest nod. Baza de date nouă trebuie să fie aceeași sau goală: una goală primește o copie completă de la primar.',
                'passwordHelp' => 'gol = rămâne cea de acum', 'stopAsk' => 'Opriți %s? Nu mai primește date și răspunde vizitatorilor cu 503 până când îl porniți.',
                'stopAskPrimary' => 'Opriți %s? Este primar: întâi îi ia locul alt nod. Apoi nu mai primește date și răspunde vizitatorilor cu 503 până când îl porniți.',
                'primaryAsk' => 'Faceți %s primar?', 'nowPrimary' => '%s este acum primar.', 'nowStopped' => '%s este oprit.', 'nowStarted' => '%s este pornit și ajunge la zi.',
                'warnStopped' => 'Oprite: %s. Cât un nod este oprit, căderea altuia poate bloca toate scrierile.',
                'stopPrimary' => 'Primarul nu poate fi oprit înainte ca alt nod să îi ia locul.', 'stopQuorum' => 'Celelalte noduri nu ar putea continua: prea puține sunt pornite și la zi.',
                'notThisNode' => '%s nu duce la nodul %s. Îndreptați întâi adresa spre el, cu acest script accesibil acolo.',
                'dbNotOurs' => 'Baza aceea de date nu este goală și nu este a acestui nod.', 'dbPrimary' => 'Primarul trebuie să își păstreze datele. Faceți întâi alt nod primar, apoi schimbați baza acestuia.',
                'stepDatabase' => 'Baza de date a lui %s', 'stepDatabaseCopy' => 'Baza de date a lui %s: goală, a început copia completă',
                'remove' => 'Scoate', 'noPrimary' => 'Acum nu se cunoaște un primar. Încercați din nou după ce este ales unul.', 'removed' => '%s a fost scos din cluster.',
                'removeAsk' => 'Scoateți %s din cluster? Nu mai primește date, dar își păstrează fișierele și baza de date. Ca să revină trebuie adăugat din nou, iar datele lui sunt atunci înlocuite.',
                'removeMissed' => 'Nu au răspuns și au încă lista veche: %s. Când răspund, trimiteți-le lista.',
            ],
        ];

        $text = $texts[$this->lang][$key] ?? $key;

        return $args === [] ? $text : sprintf($text, ...$args);
    }

    private function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function field(string $name, string $label, string $value = '', string $type = 'text', string $help = '', bool $required = true): string
    {
        return '<label><span>' . $this->e($label) . '</span><input name="' . $name . '" type="' . $type . '" value="' . $this->e($value) . '"'
            . ($required ? ' required' : '') . ' autocomplete="off" spellcheck="false">' . ($help === '' ? '' : '<small>' . $this->e($help) . '</small>') . '</label>';
    }

    private function nodeForm(bool $first): string
    {
        $t    = fn (string $key): string => $this->e($this->t($key));
        $here = ($this->secure() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/')), '/\\') . '/';
        $next = 'n' . (count($this->nodes()) + 1);

        return '<form id="node" data-first="' . ($first ? 1 : 0) . '"><h2>' . $t($first ? 'first' : 'add') . '</h2><p class="help"' . ($first ? ' data-new' : '') . '>' . $t($first ? 'firstHelp' : 'addHelp') . '</p>'
            . '<fieldset><legend>' . $t('node') . '</legend>'
            . $this->field('name', $this->t('name'), $first ? 'n1' : $next)
            . $this->field('url', $this->t('url'), $first ? $here : '', 'url')
            . ($first ? $this->field('key', $this->t('key'), bin2hex(random_bytes(24)), 'text', $this->t('keyHelp'))
                . $this->field('code', $this->t('code'), '', 'text', $this->t('codeHelp', self::CODE_FILE))
                . '<label class="check"><input name="join" type="checkbox"> ' . $t('join') . '</label>'
                . '<div data-join hidden>' . $this->field('peer', $this->t('joinPeer'), '', 'url', $this->t('joinHelp'), false) . '</div>' : '')
            . '</fieldset><fieldset><legend>' . $t('database') . '</legend>'
            // The other type is offered only to an application that already runs on it (development)
            . (($this->env()['database.default.DBDriver'] ?? '') === 'SQLite3'
                ? '<label><span>' . $t('driver') . '</span><select name="dbDriver"><option value="MySQLi">MySQL / MariaDB</option><option value="SQLite3">SQLite</option></select></label>'
                : '<input name="dbDriver" type="hidden" value="MySQLi">')
            . $this->field('dbName', $this->t('dbName'))
            . '<div data-mysql>' . $this->field('dbHost', $this->t('host'), 'localhost', 'text', '', false) . $this->field('dbPort', $this->t('port'), '3306', 'number', '', false)
            . $this->field('dbUser', $this->t('user'), '', 'text', '', false) . $this->field('dbPass', $this->t('password'), '', 'password', '', false) . '</div>'
            . '</fieldset><fieldset data-ftp><legend>' . $t('ftp') . '</legend><p class="help">' . $t($first ? 'ftpFirstHelp' : 'ftpHelp') . '</p>'
            . $this->field('ftpHost', $this->t('host'), '', 'text', '', false) . $this->field('ftpPort', $this->t('port'), '21', 'number', '', false)
            . $this->field('ftpUser', $this->t('user'), '', 'text', '', false) . $this->field('ftpPass', $this->t('password'), '', 'password', '', false)
            . $this->field('ftpPath', $this->t('folder'), '', 'text', $this->t('folderHelp'), false)
            . '<label><span>' . $t('security') . '</span><select name="ftpTls"><option value="try">' . $t('tlsTry') . '</option><option value="always">' . $t('tlsAlways') . '</option><option value="never">' . $t('tlsNever') . '</option></select></label>'
            . '<label class="check"><input name="ftpVerify" type="checkbox" checked> ' . $t('verify') . '</label>'
            . '</fieldset><button>' . $t($first ? 'install' : 'addButton') . '</button><div id="progress" hidden><progress max="1" value="0"></progress><p id="status"></p><ul id="steps"></ul></div></form>';
    }

    private function editForm(): string
    {
        $t = fn (string $key): string => $this->e($this->t($key));

        return '<form id="edit" hidden><h2 id="editTitle"></h2><p class="help">' . $t('editHelp') . '</p><fieldset><legend>' . $t('node') . '</legend>'
            . $this->field('url', $this->t('url'), '', 'url')
            . '</fieldset><fieldset><legend>' . $t('database') . '</legend><input name="dbDriver" type="hidden">'
            . $this->field('dbName', $this->t('dbName'), '', 'text', '', false)
            . '<div data-mysql>' . $this->field('dbHost', $this->t('host'), '', 'text', '', false) . $this->field('dbPort', $this->t('port'), '', 'number', '', false)
            . $this->field('dbUser', $this->t('user'), '', 'text', '', false) . $this->field('dbPass', $this->t('password'), '', 'password', $this->t('passwordHelp'), false) . '</div>'
            . '</fieldset><p><button>' . $t('save') . '</button> <button type="button" class="quiet" id="editCancel">' . $t('cancel') . '</button></p><ul id="editSteps"></ul></form>';
    }

    private function page(): void
    {
        $t         = fn (string $key): string => $this->e($this->t($key));
        $installed = $this->installed();
        $logged    = $this->loggedIn();
        $body      = '';

        if (! $this->secure() && ! in_array(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0], ['localhost', '127.0.0.1'], true)) {
            $body .= '<p class="warn">' . $t('warnHttp') . '</p>';
        }

        if (! $installed) {
            $this->code();
            $body .= '<section><h2>' . $t('requirements') . '</h2><ul class="req">';

            foreach ($this->requirements() as [$label, $ok]) {
                $body .= '<li class="' . ($ok ? 'ok' : 'bad') . '">' . $this->e($label) . '</li>';
            }

            $body .= '</ul></section><section>' . $this->nodeForm(true) . '</section>';
        } elseif (! $logged) {
            $body .= '<section><form id="login"><h2>' . $t('key') . '</h2>' . $this->field('key', $this->t('key'), '', 'password') . '<button>' . $t('login') . '</button><p id="loginError" class="bad"></p></form></section>';
        } else {
            $body .= '<section><h2>' . $t('monitor') . ' <button id="logout" class="quiet">' . $t('logout') . '</button></h2><div id="warnings"></div>'
                . '<div class="scroll"><table id="nodes"><thead><tr><th>' . $t('node') . '</th><th>' . $t('role') . '</th><th>' . $t('state') . '</th><th>' . $t('position') . '</th><th>'
                . $t('health') . '</th><th>' . $t('files') . '</th><th>' . $t('queue') . '</th><th>' . $t('lastTick') . '</th></tr></thead><tbody></tbody></table></div><p id="actState"></p>' . $this->editForm()
                . '<p class="help"><label class="check"><input id="ticking" type="checkbox" checked> ' . $t('keepTicking') . '</label> · <span id="updated"></span></p>'
                . '<details><summary>' . $t('cron') . '</summary><ul id="cron"></ul></details></section>'
                . '<section><h2>' . $t('checkTitle') . '</h2><p class="help">' . $t('checkHelp') . '</p><p><button id="check">' . $t('checkRun') . '</button> <span id="checkState"></span></p>'
                . '<div class="scroll"><table id="checks" hidden><thead><tr><th></th><th>' . $t('node') . '</th><th>' . $t('checkName') . '</th><th>' . $t('checkDetail') . '</th></tr></thead><tbody></tbody></table></div></section>'
                . '<section>' . $this->nodeForm(false) . '</section>';
        }

        $texts = [];

        foreach (['checking', 'uploading', 'finishing', 'done', 'failed', 'openThere', 'noAnswer', 'here', 'behind', 'never', 'secondsAgo', 'pending', 'healthy', 'unhealthy',
            'warnPrimaries', 'warnNodes', 'fixNodes', 'warnTwo', 'warnOne', 'updated', 'filesOff', 'filesToGo', 'filesHeld', 'checkWorking', 'remove', 'removeAsk', 'removed', 'removeMissed',
            'edit', 'stop', 'start', 'makePrimary', 'stopped', 'saved', 'editTitle', 'stopAsk', 'stopAskPrimary', 'primaryAsk', 'nowPrimary', 'nowStopped', 'nowStarted', 'warnStopped', 'nat'] as $key) {
            $texts[$key] = $this->t($key);
        }

        $config = json_encode(['csrf' => $_SESSION['csrf'], 'logged' => $logged, 'host' => (string) ($_SERVER['HTTP_HOST'] ?? ''), 't' => $texts],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE);

        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; form-action 'none'; base-uri 'none'");
        echo '<!doctype html><html lang="' . $this->lang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . $t('title') . '</title><style>' . self::CSS . '</style></head><body><main><h1>' . $t('title') . '</h1>' . $body . '</main>'
            . '<script>const C = ' . $config . ';' . self::JS . '</script></body></html>';
    }

    private const CSS = <<<'CSS'
        :root{color-scheme:light dark;--line:#8884;--soft:#8882;--good:#1a7f37;--bad:#c62828;--accent:#dd4814}
        *{box-sizing:border-box}[hidden]{display:none!important}body{font:15px/1.5 system-ui,sans-serif;margin:0;padding:1.5rem 1rem}
        main{max-width:60rem;margin:auto}h1{font-size:1.5rem;margin:0 0 1rem}h2{font-size:1.15rem;margin:0 0 .5rem;display:flex;justify-content:space-between;align-items:center}
        section{border:1px solid var(--line);border-radius:.5rem;padding:1rem 1.25rem;margin-bottom:1rem}
        fieldset{border:0;border-top:1px solid var(--line);margin:1rem 0 0;padding:.75rem 0 0;display:grid;gap:.75rem 1rem;grid-template-columns:repeat(auto-fit,minmax(15rem,1fr))}
        fieldset>div{display:contents}legend{font-weight:600;padding:0 .5rem 0 0}fieldset .help{grid-column:1/-1;margin:0}
        label{display:block}label span{display:block;font-size:.85rem;opacity:.8}small{display:block;font-size:.8rem;opacity:.7}
        input:not([type=checkbox]),select{width:100%;padding:.45rem .5rem;font:inherit;border:1px solid var(--line);border-radius:.3rem;background:transparent;color:inherit}
        .check{display:flex;gap:.4rem;align-items:center}
        button{font:inherit;padding:.5rem 1rem;border:0;border-radius:.3rem;background:var(--accent);color:#fff;cursor:pointer;margin-top:1rem}
        button:disabled{opacity:.5;cursor:default}button.quiet{background:none;color:inherit;border:1px solid var(--line);margin:0;padding:.2rem .6rem;font-size:.85rem}
        .help{opacity:.75;font-size:.9rem}.warn{border-left:4px solid #e6a700;background:var(--soft);padding:.5rem .75rem;margin:0 0 .75rem}
        .ok{color:var(--good)}.bad{color:var(--bad)}.req{padding-left:1.2rem;margin:.25rem 0}
        progress{width:100%;margin-top:1rem}#steps{padding-left:1.2rem}
        .scroll{overflow-x:auto}table{border-collapse:collapse;width:100%;font-variant-numeric:tabular-nums}th,td{text-align:left;padding:.4rem .6rem;border-bottom:1px solid var(--line);white-space:nowrap}
        th{font-size:.8rem;opacity:.7;font-weight:600}td small{opacity:.7}tr.down td{opacity:.6}tr[data-row] td{border-bottom:0}.acts td{padding-top:0;white-space:normal}.acts button.quiet{margin:0 .3rem .2rem 0}#edit{border-top:1px solid var(--line);margin-top:1rem;padding-top:1rem}
        .pill{display:inline-block;padding:0 .5rem;border-radius:1rem;background:var(--soft);font-size:.85rem}.pill.primary{background:var(--accent);color:#fff}
        summary{cursor:pointer;font-size:.9rem;opacity:.8}#cron{font-family:ui-monospace,monospace;font-size:.8rem;word-break:break-all;padding-left:1.2rem}
        CSS;

    private const JS = <<<'JS'
        const $ = s => document.querySelector(s), T = C.t;
        const fmt = (s, ...a) => a.reduce((r, v) => r.replace('%s', v), s);
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

        async function call(op, data = {}) {
          const r = await fetch('?op=' + op, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF': C.csrf }, body: JSON.stringify(data) });
          const d = await r.json().catch(() => ({ ok: false, error: 'HTTP ' + r.status }));
          if (!r.ok && d.ok !== false) d.ok = false;
          return d;
        }

        // ---- login
        $('#login')?.addEventListener('submit', async e => {
          e.preventDefault();
          const d = await call('login', { key: e.target.key.value });
          d.ok ? location.reload() : $('#loginError').textContent = d.error;
        });
        $('#logout')?.addEventListener('click', async () => { await call('logout'); location.reload(); });
        $('#check')?.addEventListener('click', async e => {
          e.target.disabled = true; $('#checkState').textContent = T.checkWorking;
          const d = await call('check');
          e.target.disabled = false; $('#checkState').textContent = d.ok ? '' : (d.error || '');
          if (!d.ok) return;
          $('#checks').hidden = false;
          $('#checks tbody').innerHTML = d.checks.map(c => '<tr><td>' + (c.ok === true ? '✓' : c.ok === false ? '✗' : '!') + '</td><td>' + esc(c.node === '*' ? '' : c.node) + '</td><td>' + esc(c.label) + '</td><td>' + esc(c.detail) + '</td></tr>').join('');
        });

        // ---- a node: the first one, or one more
        const form = $('#node');
        if (form) {
          const mysql = form.querySelector('[data-mysql]'), ftp = form.querySelector('[data-ftp]'), first = form.dataset.first === '1';
          const elsewhere = () => { try { return new URL(form.url.value).host !== C.host; } catch { return !first; } };
          const adapt = () => {
            mysql.hidden = form.dbDriver.value !== 'MySQLi';
            const joins = first && form.join.checked;
            if (first) { form.querySelector('[data-new]').hidden = joins; form.querySelector('[data-join]').hidden = !joins; form.peer.required = joins; }
            ftp.hidden = first && (joins || !elsewhere());
            for (const n of ['ftpHost', 'ftpUser']) form[n].required = !ftp.hidden;
          };
          form.addEventListener('input', adapt); adapt();
          // The key offered is for a new cluster
          if (first) form.join.addEventListener('change', () => { form.key.value = form.join.checked ? '' : form.key.defaultValue; });

          form.addEventListener('submit', async e => {
            e.preventDefault();
            const button = form.querySelector('button'), bar = form.querySelector('progress'), status = $('#status'), steps = $('#steps');
            const stop = text => { status.innerHTML = '<span class="bad">' + esc(text) + '</span><br>' + esc(T.failed); button.disabled = false; };
            button.disabled = true; $('#progress').hidden = false; steps.innerHTML = ''; bar.removeAttribute('value');

            status.textContent = T.checking;
            const data = Object.fromEntries(new FormData(form)); data.ftpVerify = form.ftpVerify.checked;
            const joins = first && form.join.checked;
            const b = await call(joins ? 'join' : 'begin', data);
            if (!b.ok) return stop(b.error);

            while (!joins) {
              const u = await call('upload');
              if (!u.ok) return stop(u.error);
              if (u.total) { bar.max = u.total; bar.value = u.done; status.textContent = fmt(T.uploading, u.done, u.total); }
              if (u.done >= u.total) break;
            }

            status.textContent = T.finishing; bar.removeAttribute('value');
            const f = joins ? b : await call('finish');
            steps.innerHTML = (f.steps || []).map(s => '<li class="' + (s[1] ? 'ok' : 'bad') + '">' + esc(s[0]) + (s[2] ? ' <small>' + esc(s[2]) + '</small>' : '') + '</li>').join('');
            bar.max = 1; bar.value = 1;
            if (!f.ok) return stop(f.error || '');
            if (f.open) { status.innerHTML = esc(T.openThere) + ' <a href="' + esc(f.open) + '">' + esc(f.open) + '</a>'; return; }
            status.textContent = T.done;
            setTimeout(() => location.reload(), 1200);
          });
        }

        // ---- monitoring
        if (C.logged) {
          let busy = {};
          let seen = {}, acting = false;
          const act = (what, n, text) => '<button class="quiet" data-act="' + what + '" data-node="' + esc(n.name) + '"' + (acting ? ' disabled' : '') + '>' + esc(text) + '</button>';
          const actions = (n, all) => '</tr><tr class="acts"><td colspan="8">' + act('edit', n, T.edit)
            + (n.stopped ? act('start', n, T.start) : n.ok && (all.length > 1) ? act('stop', n, T.stop) : '')
            + (n.ok && !n.stopped && n.role === 'replica' && n.sync === 'ok' && n.url !== 'nat' ? act('primary', n, T.makePrimary) : '')
            // The primary cannot be taken out: another node takes its place first
            + (n.role === 'primary' ? '' : act('remove', n, T.remove)) + '</td></tr>';

          const state = $('#actState'), edit = $('#edit');
          const say = (text, good) => { state.className = good ? 'ok' : 'bad'; state.textContent = text; };
          async function work(op, data) {
            acting = true; state.className = ''; state.textContent = T.checking;
            document.querySelectorAll('[data-act], #edit button').forEach(b => { b.disabled = true; });
            const d = await call(op, data).catch(e => ({ ok: false, error: String(e) }));
            acting = false;
            document.querySelectorAll('#edit button').forEach(b => { b.disabled = false; });
            if (!d.ok) say(d.error || T.noAnswer, false);
            return d;
          }

          $('#nodes tbody').addEventListener('click', async e => {
            const what = e.target.dataset.act, name = e.target.dataset.node, n = seen[name];
            if (!what || acting) return;

            if (what === 'edit') {
              const db = n.db || {};
              edit.reset(); edit.hidden = false; edit.dataset.node = name; $('#editSteps').innerHTML = ''; state.textContent = '';
              $('#editTitle').textContent = fmt(T.editTitle, name);
              Object.entries({ url: n.url, dbDriver: db.DBDriver || 'MySQLi', dbName: db.database, dbHost: db.hostname, dbPort: db.port, dbUser: db.username }).forEach(([k, v]) => { edit[k].value = v ?? ''; });
              edit.querySelector('[data-mysql]').hidden = db.DBDriver === 'SQLite3';
              edit.url.type = n.url === 'nat' ? 'text' : 'url'; edit.url.readOnly = n.url === 'nat';
              edit.scrollIntoView({ block: 'nearest' });
              return;
            }

            const ask = { stop: n.role === 'primary' ? T.stopAskPrimary : T.stopAsk, primary: T.primaryAsk, remove: T.removeAsk }[what];
            if (ask && !confirm(fmt(ask, name))) return;
            const d = await work(what, { node: name });
            if (d.ok) {
              if (what === 'remove') say(fmt(T.removed, name) + (d.missed.length ? ' ' + fmt(T.removeMissed, d.missed.join(', ')) : ''), !d.missed.length);
              if (what === 'start') say(fmt(T.nowStarted, name), true);
              if (what === 'primary') say(fmt(T.nowPrimary, d.primary), true);
              if (what === 'stop') say(fmt(T.nowStopped, name) + (d.primary ? ' ' + fmt(T.nowPrimary, d.primary) : ''), true);
            }
            refresh();
          });

          $('#editCancel').addEventListener('click', () => { edit.hidden = true; });
          edit.addEventListener('submit', async e => {
            e.preventDefault();
            const d = await work('edit', { node: edit.dataset.node, ...Object.fromEntries(new FormData(edit)) });
            $('#editSteps').innerHTML = (d.steps || []).map(s => '<li class="' + (s[1] ? 'ok' : 'bad') + '">' + esc(s[0]) + (s[2] ? ' <small>' + esc(s[2]) + '</small>' : '') + '</li>').join('');
            if (d.ok) { say(T.saved, true); edit.hidden = true; }
            refresh();
          });
          const ago = s => s === null || s === undefined ? T.never : fmt(T.secondsAgo, s);

          async function refresh() {
            const o = await call('overview');
            if (!o.ok) { $('#updated').textContent = o.error || ''; return; }
            const warn = [], off = o.nodes.filter(n => n.stopped).map(n => n.name);
            seen = Object.fromEntries(o.nodes.map(n => [n.name, n]));
            if (off.length) warn.push(esc(fmt(T.warnStopped, off.join(', '))));
            if (o.primaries !== 1) warn.push(esc(fmt(T.warnPrimaries, o.primaries)));
            if (!o.sameNodes) warn.push(esc(T.warnNodes) + ' <button class="quiet" id="fix">' + esc(T.fixNodes) + '</button>');
            const vote = o.nodes.filter(n => n.url !== 'nat').length;
            if (o.nodes.length === 1) warn.push(esc(T.warnOne));
            if (vote === 2) warn.push(esc(T.warnTwo));
            $('#warnings').innerHTML = warn.map(w => '<p class="warn">' + w + '</p>').join('');
            $('#fix')?.addEventListener('click', async () => { await call('nodes'); refresh(); });

            $('#nodes tbody').innerHTML = o.nodes.map(n => n.ok
              ? '<tr data-row="' + esc(n.name) + '"><td><b>' + esc(n.name) + '</b>' + (n.here ? ' <small>(' + esc(T.here) + ')</small>' : '') + '<br><small>' + esc(n.url === 'nat' ? T.nat + (n.ip ? ' · IP ' + n.ip : '') : n.url) + '</small></td>'
                + '<td><span class="pill ' + esc(n.role) + '">' + esc(n.role) + '</span>' + (n.stopped ? ' <span class="pill">' + esc(T.stopped) + '</span>' : '') + '</td>'
                + '<td class="' + (n.sync === 'ok' ? '' : 'bad') + '">' + esc(n.sync) + '</td>'
                + '<td>' + esc(n.head) + (n.head < o.head ? ' <small class="bad">' + esc(fmt(T.behind, o.head - n.head)) + '</small>' : '') + '<br><small>epoch ' + esc(n.epoch) + '</small></td>'
                + '<td class="' + (n.healthy ? 'ok' : 'bad') + '">' + esc(n.stopped ? T.stopped : n.healthy ? T.healthy : T.unhealthy)
                + n.peers.filter(p => p.error).map(p => '<br><small class="bad">' + esc(p.error.startsWith(p.name + ':') ? p.error : p.name + ': ' + p.error) + '</small>').join('') + '</td>'
                + '<td class="' + (n.files.held ? 'bad' : '') + '">' + esc(!n.files.enabled ? T.filesOff : n.files.held ? fmt(T.filesHeld, n.files.held) : n.files.pending ? fmt(T.filesToGo, n.files.pending) : n.files.status) + '</td>'
                + '<td class="' + (n.queue[1] ? 'bad' : '') + '">' + (n.queue[0] === null ? '–' : esc(fmt(T.pending, n.queue[0], n.queue[1]))) + '</td>'
                + '<td>' + esc(ago(n.tickAge)) + '</td>' + actions(n, o.nodes)
              : '<tr class="down" data-row="' + esc(n.name) + '"><td><b>' + esc(n.name) + '</b><br><small>' + esc(n.url === 'nat' ? T.nat + (n.ip ? ' · IP ' + n.ip : '') : n.url) + '</small></td><td colspan="7" class="bad">' + esc(T.noAnswer) + (n.error ? ': ' + esc(n.error) : '') + '</td>' + actions(n, o.nodes)
            ).join('');
            $('#cron').innerHTML = o.nodes.map(n => '<li>' + esc((n.url === 'nat' ? n.base || T.nat + ': ' : n.url) + o.tick) + '</li>').join('');
            $('#updated').textContent = T.updated + ' ' + new Date().toLocaleTimeString();

            // The page keeps the nodes working until a cron does
            if ($('#ticking').checked) {
              for (const n of o.nodes) {
                if (busy[n.name] || n.stopped || acting) continue;
                busy[n.name] = true;
                call('tick', { node: n.name }).finally(() => { busy[n.name] = false; });
              }
            }
          }

          refresh();
          setInterval(refresh, 5000);
        }
        JS;
}

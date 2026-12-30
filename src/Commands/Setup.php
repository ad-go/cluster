<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CI4Cluster\Config\Cluster;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Publisher\ContentReplacer;
use ReflectionClass;

/**
 * Like shield:setup: publishes the config and adapts the application files.
 * Run it locally, then upload the application by FTP.
 */
class Setup extends AbstractCommand
{
    protected $name        = 'cluster:setup';
    protected $description = 'Publishes the config and prepares the application (run shield:setup first)';
    protected $usage       = 'cluster:setup <nodeName>';

    protected function handle(array $params): int
    {
        $node = (string) ($params[0] ?? '');

        if (preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $node) !== 1) {
            CLI::error($this->usage);

            return EXIT_ERROR;
        }

        $this->publish('Config/Cluster.php', <<<'PHP'
            <?php

            namespace Config;

            use CI4Cluster\Config\Cluster as BaseCluster;

            class Cluster extends BaseCluster
            {
                /** GET pages any node may answer (no forms), e.g. ['/', 'products*'] */
                public array $localPaths = [];
            }

            PHP);
        $this->publish('Config/Tasks.php', <<<'PHP'
            <?php

            namespace Config;

            use CodeIgniter\Tasks\Config\Tasks as BaseTasks;
            use CodeIgniter\Tasks\Scheduler;

            class Tasks extends BaseTasks
            {
                public function init(Scheduler $schedule)
                {
                }
            }

            PHP);

        $this->edit('Config/Tasks.php', 'Cluster::schedule', '/(function\s+init\s*\(\s*Scheduler\s+\$schedule\s*\)[^{]*\{)/', "$1\n        \\CI4Cluster\\Cluster::schedule(\$schedule);");
        $this->edit('Config/Filters.php', "'clusterGateway'", '/(\$required\s*=\s*\[\s*\'before\'\s*=>\s*\[)/', "$1\n            'clusterGateway',");
        $this->edit('Config/AuthGroups.php', "'cluster.manage'", '/(public\s+array\s+\$permissions\s*=\s*\[)/', "$1\n        'cluster.manage' => 'Can manage the cluster',");
        $this->edit('Config/AuthGroups.php', "'cluster.*'", '/(\'superadmin\'\s*=>\s*\[\s*\n\s*\'admin\.\*\',)/', "$1\n            'cluster.*',");

        // The browser installer: first node, more nodes, monitoring
        $script = dirname(__DIR__, 2) . '/setup/cluster-setup.php';

        if (is_file($script) && (! is_file(FCPATH . 'cluster-setup.php') || md5_file($script) !== md5_file(FCPATH . 'cluster-setup.php'))) {
            copy($script, FCPATH . 'cluster-setup.php');
            CLI::write('Copied: public/cluster-setup.php', 'green');
        }
        $this->helpers();
        $this->env($node);

        CLI::write('Next: upload and open /cluster/control (or cluster-setup.php) on each node. The whole database is replicated.', 'green');

        return EXIT_SUCCESS;
    }

    private function publish(string $file, string $content): void
    {
        if (! is_file(APPPATH . $file)) {
            file_put_contents(APPPATH . $file, $content);
            CLI::write("Created: app/{$file}", 'green');
        }
    }

    /**
     * Applies one change to an application file, once.
     */
    private function edit(string $file, string $marker, string $pattern, string $replacement): void
    {
        $content = is_file(APPPATH . $file) ? (string) file_get_contents(APPPATH . $file) : '';

        if (str_contains($content, $marker)) {
            return;
        }

        $updated = preg_replace($pattern, $replacement, $content, 1, $count);

        if ($count === 1) {
            file_put_contents(APPPATH . $file, $updated);
            CLI::write("Updated: app/{$file}", 'green');
        } else {
            CLI::write("Please add {$marker} to app/{$file} yourself (see docs/en/getting_started/install.md)", 'yellow');
        }
    }

    private function helpers(): void
    {
        $file    = APPPATH . 'Config/Autoload.php';
        $content = (string) file_get_contents($file);

        if (preg_match('/public\s+\$helpers\s*=\s*\[(.*?)\];/s', $content, $m) !== 1) {
            CLI::write("Add 'auth', 'setting' and 'cluster' to Config\\Autoload::\$helpers", 'yellow');

            return;
        }

        $helpers = array_values(array_filter(array_map(trim(...), explode(',', $m[1]))));
        $missing = array_filter(['auth', 'setting', 'cluster'], static fn (string $h): bool => ! in_array("'{$h}'", $helpers, true));

        if ($missing === []) {
            return;
        }

        $list = implode(', ', [...$helpers, ...array_map(static fn (string $h): string => "'{$h}'", $missing)]);
        file_put_contents($file, (new ContentReplacer())->replace($content, [$m[0] => "public \$helpers = [{$list}];"]));
        CLI::write('Updated: app/Config/Autoload.php', 'green');
    }

    public static function envTemplate(): string
    {
        $lines = ['# cluster.nodes = "n1=https://n1.example.com/,n2=https://n2.example.com/,n3=https://n3.example.com/"'];

        $class = new ReflectionClass(Cluster::class);

        foreach ($class->getDefaultProperties() as $name => $default) {
            $property = $class->getProperty($name);

            // Only the package's own settings, not those of BaseConfig
            if ($property->isStatic() || $property->class !== Cluster::class
                || in_array($name, ['nodeName', 'nodes', 'clusterKey', 'views'], true)) {
                continue;
            }

            $value = match (true) {
                is_bool($default)   => $default ? 'true' : 'false',
                is_array($default)  => '"' . implode(',', $default) . '"',
                is_string($default) => '"' . $default . '"',
                default             => (string) $default,
            };
            $lines[] = "# cluster.{$name} = {$value}";
        }

        $lines[] = "# cluster.views.control = '\\CI4Cluster\\Views\\control'";

        return implode("\n", $lines) . "\n";
    }

    private function env(string $node): void
    {
        $file    = ROOTPATH . '.env';
        $content = is_file($file) ? (string) file_get_contents($file) : '';
        $lines   = [];

        if (preg_match('/^\s*cluster\.nodeName\s*=/m', $content) !== 1) {
            $lines[] = "cluster.nodeName = {$node}";
        }

        if (preg_match('/^\s*cluster\.clusterKey\s*=/m', $content) !== 1) {
            $lines[] = 'cluster.clusterKey = ' . bin2hex(random_bytes(32));
        }

        // Every other setting, commented out, with its default
        if (! str_contains($content, '# cluster.nodes')) {
            $lines[] = rtrim(self::envTemplate());
        }

        if ($lines !== []) {
            file_put_contents($file, rtrim($content) . "\n\n" . implode("\n", $lines) . "\n");
            CLI::write('Updated: .env', 'green');
        }
    }
}

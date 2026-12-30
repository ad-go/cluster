<?php
// Run inside a test application: php spark-independent check that every
// property of Config\Cluster can be set from .env, with the right type.
// Usage: php env.php <app dir>
$app = rtrim($argv[1], '/');
$env = file_get_contents("$app/.env");
$probe = <<<'PHP'
<?php
namespace App\Commands;
use CodeIgniter\CLI\BaseCommand;
class EnvProbe extends BaseCommand
{
    protected $group = 'Demo'; protected $name = 'demo:env'; protected $description = 'x';
    public function run(array $p)
    {
        $c = config('Cluster'); $bad = [];
        $class = new \ReflectionClass(\CI4Cluster\Config\Cluster::class); $defaults = [];
        foreach ($class->getProperties() as $prop) {
            if (! $prop->isStatic() && $prop->getDeclaringClass()->getName() === $class->getName()) { $defaults[$prop->getName()] = $prop->getDefaultValue(); }
        }
        foreach ($defaults as $name => $d) {
            $want = match (true) {
                $name === 'views' => ['control' => 'x', 'balance' => 'y'], is_bool($d) => ! $d, is_int($d) => 7, is_float($d) => 1.5,
                is_array($d) => ['a', 'b'], default => 'zz',
            };
            if ($c->$name !== $want) { $bad[] = $name . '=' . var_export($c->$name, true); }
        }
        echo count($defaults), ' proprietati, gresite: ', $bad === [] ? 'niciuna' : implode('; ', $bad), "\n";
    }
}
PHP;
is_dir("$app/app/Commands") || mkdir("$app/app/Commands");
file_put_contents("$app/app/Commands/EnvProbe.php", $probe);
require "$app/vendor/autoload.php";
$lines = [];
$ref = file_get_contents("$app/vendor/ci4-cluster/cluster/src/Config/Cluster.php");
preg_match_all('/public (bool|int|float|string|array) +\$(\w+) *= *([^;]+);/', $ref, $m, PREG_SET_ORDER);
foreach ($m as [, $type, $name, $default]) {
    $lines[] = match (true) {
        $name === 'views' => "cluster.views.control = x\ncluster.views.balance = y", $type === 'bool' => "cluster.$name = " . (trim($default) === 'true' ? 'false' : 'true'),
        $type === 'int' => "cluster.$name = 7", $type === 'float' => "cluster.$name = 1.5",
        $type === 'array' => "cluster.$name = \"a, b\"", default => "cluster.$name = zz",
    };
}
file_put_contents("$app/.env", preg_replace('/^cluster\..*$/m', '', $env) . "\n" . implode("\n", $lines) . "\n");
echo shell_exec("cd " . escapeshellarg($app) . " && php spark demo:env 2>&1 | grep -v '^CodeIgniter'");
file_put_contents("$app/.env", $env);
unlink("$app/app/Commands/EnvProbe.php");

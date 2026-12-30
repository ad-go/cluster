<?php

// php tests/setup/env.php <folder of CodeIgniter's "system">
// What the setup script writes to .env must be read back unchanged, by itself and by CodeIgniter.

define('CLUSTER_SETUP_AS_LIBRARY', true);

require __DIR__ . '/../../setup/cluster-setup.php';
require rtrim($argv[1], '/') . '/Config/DotEnv.php';

$setup  = new ClusterSetup(__DIR__);
$call   = static fn (string $method, mixed ...$args) => (new ReflectionMethod($setup, $method))->invoke($setup, ...$args);
$values = [
    'plain'    => 'abc123',
    'url'      => 'https://n1.example.com/',
    'nodes'    => 'n1=https://n1.example.com/,n2=https://n2.example.com/',
    'spaces'   => 'two words',
    'hash'     => 'pa#ss #word',
    'quotes'   => "it's \"quoted\"",
    'slashes'  => 'a\\b\\\\c\\\'d',
    'dollar'   => 'pa$$w0rd${x}',
    'unicode'  => 'parolă-ță',
    'trailing' => 'ends with \\',
];
$old     = "# a comment\nkeep.me = 1\n# test.plain = template\ntest.spaces = old\ntest.spaces = duplicate\ngone = x\n";
$content = $call('withEnv', $old, array_combine(array_map(static fn ($k) => 'test.' . $k, array_keys($values)), $values) + ['gone' => null]);
$dir     = sys_get_temp_dir() . '/cluster-env-' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents($dir . '/.env', $content);
$mine   = $call('env', $content);
$theirs = (new CodeIgniter\Config\DotEnv($dir))->parse();
unlink($dir . '/.env');
rmdir($dir);

$failed = 0;
$check  = static function (string $name, bool $ok) use (&$failed): void {
    echo $ok ? 'ok   ' : 'FAIL ', $name, "\n";
    $failed += $ok ? 0 : 1;
};

foreach ($values as $name => $value) {
    $check($name, ($mine['test.' . $name] ?? null) === $value && ($theirs['test.' . $name] ?? null) === $value);
}

$check('other lines kept, removed key gone', ($mine['keep.me'] ?? '') === '1' && ! isset($mine['gone']) && str_contains($content, '# a comment'));
$check('a template line is replaced, duplicates removed', substr_count($content, 'test.plain') === 1 && substr_count($content, 'test.spaces') === 1);

exit($failed === 0 ? 0 : 1);

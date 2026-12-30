<?php

// php tests/balance/choose.php  (the decision of a busy node, without CodeIgniter)

require __DIR__ . '/../../src/Libraries/Balancer.php';

$choose = [CI4Cluster\Libraries\Balancer::class, 'choose'];
$peer   = static fn (bool $ok, int $busy): array => ['n' => ['url' => 'B', 'ok' => $ok, 'busy' => $busy]];
$failed = 0;

foreach ([
    'busy, peer much better'      => [$choose(true, 1000, $peer(true, 200), 0.6), 'B'],
    'busy, peer barely better'    => [$choose(true, 1000, $peer(true, 900), 0.6), null],
    'unhealthy, any healthy peer' => [$choose(false, 0, $peer(true, 900), 0.6), 'B'],
    'no healthy peer'             => [$choose(false, 0, $peer(false, 0), 0.6), null],
] as $name => [$got, $want]) {
    echo $got === $want ? 'ok   ' : 'FAIL ', $name, "\n";
    $failed += $got === $want ? 0 : 1;
}

exit($failed === 0 ? 0 : 1);

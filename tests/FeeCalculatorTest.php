<?php
declare(strict_types=1);
require __DIR__ . '/../src/FeeCalculator.php';

$cases = [
    // [minutes, rate, expected]
    [10, 10.0, 0.0],    // inside grace period
    [15, 10.0, 0.0],    // exactly grace period
    [16, 10.0, 10.0],   // first started hour
    [75, 10.0, 10.0],   // 60 billable minutes = 1 hour
    [76, 10.0, 20.0],   // second started hour
    [600, 10.0, 50.0],  // daily cap
];
$fail = 0;
foreach ($cases as [$minutes, $rate, $expected]) {
    $actual = FeeCalculator::fee($minutes, $rate);
    $ok = abs($actual - $expected) < 0.001;
    echo ($ok ? 'PASS' : 'FAIL') . " {$minutes} min @ AED {$rate} => AED {$actual} (expected {$expected})\n";
    if (!$ok) $fail++;
}
exit($fail > 0 ? 1 : 0);

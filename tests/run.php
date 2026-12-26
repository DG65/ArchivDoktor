<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/CounterAnalyzer.php';
require_once __DIR__ . '/../libs/RepeatedError.php';
require_once __DIR__ . '/../libs/GaugeAnalyzer.php';
require_once __DIR__ . '/../libs/RepairPlanner.php';
require_once __DIR__ . '/../libs/RepairEngine.php';
require_once __DIR__ . '/TestKit.php';

date_default_timezone_set('Europe/Berlin');

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    echo "\n" . basename($file) . "\n";
    require $file;
}

echo "\n" . TestKit::$passed . ' bestanden, ' . count(TestKit::$failed) . " fehlgeschlagen\n";
exit(count(TestKit::$failed) > 0 ? 1 : 0);

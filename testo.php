<?php

declare(strict_types=1);

use Rasuvaeff\Understudy\Testo\UnderstudyPlugin;
use Testo\Application\Config\ApplicationConfig;
use Testo\Application\Config\FinderConfig;
use Testo\Application\Config\SuiteConfig;
use Testo\Bench\BenchmarkPlugin;

return new ApplicationConfig(
    src: ['src'],
    suites: [
        new SuiteConfig(
            name: 'Unit',
            location: new FinderConfig(include: ['tests'], exclude: ['tests/Integration']),
            plugins: [new UnderstudyPlugin()],
        ),
        new SuiteConfig(
            name: 'Integration',
            location: new FinderConfig(include: ['tests/Integration']),
        ),
        new SuiteConfig(
            name: 'Benchmarks',
            location: ['benchmarks'],
            plugins: [new BenchmarkPlugin()],
        ),
    ],
);

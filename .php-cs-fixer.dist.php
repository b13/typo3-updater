<?php

declare(strict_types=1);

$config = \TYPO3\CodingStandards\CsFixerConfig::create();
$config->getFinder()
    ->in([__DIR__ . '/src', __DIR__ . '/tests'])
    ->exclude('Functional/Fixtures/Plugins')
    ->append([__FILE__]);

return $config;

<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Tests\Functional\Fixtures;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

/**
 * The packages the functional tests install from a local artifact repository.
 *
 * TYPO3 core packages are stand-ins with the requirements of the real releases
 * (PHP, class-alias-loader, composer-installers, psr/log, doctrine/dbal).
 * The two Composer plugins are the real releases, see Plugins/, because the
 * upgrades swap them while they are loaded.
 */
final class PackageCatalogue
{
    /**
     * Core version per major, and what the real release of that major requires.
     */
    public const CORE = [
        11 => [
            'version' => '11.5.0',
            'require' => [
                'php' => '^7.4 || ^8.0',
                'typo3/class-alias-loader' => '^1.1.4',
                'typo3/cms-composer-installers' => '^2.0 || ^3.0 || ^4.0',
                'psr/log' => '^1.0',
                'doctrine/dbal' => '^2.13.8',
                // Dropped by TYPO3 12, which needs what it rules out
                'typo3/symfony-psr-event-dispatcher-adapter' => '^1.0 || ^2.0',
            ],
        ],
        12 => [
            'version' => '12.4.0',
            'require' => [
                'php' => '^8.1',
                'typo3/class-alias-loader' => '^1.1.4',
                'typo3/cms-composer-installers' => '^5.0',
                'psr/log' => '^2.0 || ^3.0',
                'doctrine/dbal' => '^3.9',
            ],
        ],
        13 => [
            'version' => '13.4.0',
            'require' => [
                'php' => '^8.2',
                'typo3/class-alias-loader' => '^1.2',
                'typo3/cms-composer-installers' => '^5.0.2',
                'psr/log' => '^3.0.1',
                'doctrine/dbal' => '~4.4.4',
            ],
        ],
        14 => [
            'version' => '14.3.0',
            'require' => [
                'php' => '^8.2',
                'typo3/class-alias-loader' => '^2.0.1',
                'typo3/cms-composer-installers' => '^5.0.2',
                'psr/log' => '^3.0.1',
                'doctrine/dbal' => '~4.4.4',
            ],
        ],
    ];

    /**
     * System extensions besides typo3/cms-core, each requiring the same core version.
     */
    public const SYSTEM_EXTENSIONS = ['typo3/cms-backend', 'typo3/cms-frontend'];

    /**
     * System extensions that only exist up to a core major: package name => last major.
     */
    public const REMOVED_SYSTEM_EXTENSIONS = ['typo3/cms-t3editor' => 12, 'typo3/cms-taskcenter' => 11];

    /**
     * Removed system extensions that another one replaces from the next major on, like the real
     * typo3/cms-backend replaces typo3/cms-t3editor and typo3/cms-setup.
     */
    public const MERGED_SYSTEM_EXTENSIONS = ['typo3/cms-t3editor' => 'typo3/cms-backend'];

    /**
     * Real plugin releases: package name => version => directory in Plugins/.
     */
    public const PLUGINS = [
        'typo3/class-alias-loader' => [
            '1.2.2' => 'class-alias-loader-1.2.2',
            '2.0.1' => 'class-alias-loader-2.0.1',
        ],
        'typo3/cms-composer-installers' => [
            '3.1.4' => 'cms-composer-installers-3.1.4',
            '5.0.2' => 'cms-composer-installers-5.0.2',
        ],
    ];

    /**
     * Libraries: package name => version => requirements.
     */
    public const LIBRARIES = [
        'psr/log' => [
            '1.1.4' => ['php' => '>=5.3.0'],
            '2.0.0' => ['php' => '>=8.0.0'],
            '3.0.2' => ['php' => '>=8.0.0'],
        ],
        'doctrine/dbal' => [
            '2.13.9' => ['php' => '^7.1 || ^8'],
            '3.9.0' => ['php' => '^7.4 || ^8.0', 'psr/cache' => '^1.0 || ^2.0 || ^3.0'],
            '4.4.4' => ['php' => '^8.2', 'psr/cache' => '^3.0'],
        ],
        // The real one requires symfony/event-dispatcher-contracts ^2.0, TYPO3 12 needs ^3.1
        'typo3/symfony-psr-event-dispatcher-adapter' => [
            '2.1.0' => ['psr/log' => '^1.0'],
        ],
        'psr/cache' => [
            '1.0.1' => ['php' => '>=5.3.0'],
            '3.0.0' => ['php' => '>=8.0.0'],
        ],
        // Named like a core package, but versioned on its own
        'typo3/cms-cli' => [
            '3.1.3' => ['php' => '^7.2 || ^8.0'],
        ],
        // A library outside TYPO3 that pins psr/log 1, like old monolog releases
        'acme/logger' => [
            '1.0.0' => ['psr/log' => '^1.0'],
            '2.0.0' => ['psr/log' => '^2.0 || ^3.0'],
        ],
    ];

    /**
     * Third-party extensions: package name => version => requirements.
     */
    public const EXTENSIONS = [
        // Each release supports two core majors, like most extensions
        'acme/news' => [
            '1.0.0' => ['typo3/cms-core' => '^11.5 || ^12.4'],
            '2.0.0' => ['typo3/cms-core' => '^12.4 || ^13.4'],
            '3.0.0' => ['typo3/cms-core' => '^13.4 || ^14.3'],
        ],
        // One release per core major
        'acme/blog' => [
            '11.0.0' => ['typo3/cms-core' => '^11.5'],
            '12.0.0' => ['typo3/cms-core' => '^12.4'],
            '13.0.0' => ['typo3/cms-core' => '^13.4'],
            '14.0.0' => ['typo3/cms-core' => '^14.3'],
        ],
        // Not maintained since TYPO3 12
        'acme/abandoned' => [
            '1.0.0' => ['typo3/cms-core' => '^11.5 || ^12.4'],
        ],
        // TYPO3 14 support only in a pre-release
        'acme/beta' => [
            '1.0.0' => ['typo3/cms-core' => '^12.4 || ^13.4'],
            '2.0.0-beta1' => ['typo3/cms-core' => '^14.3'],
        ],
        // Depends on another extension that needs an update as well
        'acme/news-addon' => [
            '1.0.0' => ['typo3/cms-core' => '^11.5 || ^12.4', 'acme/news' => '^1.0'],
            '2.0.0' => ['typo3/cms-core' => '^12.4 || ^13.4', 'acme/news' => '^2.0'],
            '3.0.0' => ['typo3/cms-core' => '^13.4 || ^14.3', 'acme/news' => '^3.0'],
        ],
        // Claims TYPO3 12 support, but pins psr/log 1, which TYPO3 12 does not allow
        'acme/legacy-logger' => [
            '1.0.0' => ['typo3/cms-core' => '^11.5 || ^12.4', 'psr/log' => '^1.0'],
        ],
        // Supports TYPO3 14, but 1.0.0 pins acme/news 2, which does not
        'acme/news-related' => [
            '1.0.0' => ['typo3/cms-core' => '^13.4 || ^14.3', 'acme/news' => '^2.0'],
            '1.1.0' => ['typo3/cms-core' => '^13.4 || ^14.3', 'acme/news' => '^2.0 || ^3.0'],
        ],
        // Supports TYPO3 14, but pins acme/news 2 in every release
        'acme/news-pinned' => [
            '1.0.0' => ['typo3/cms-core' => '^13.4 || ^14.3', 'acme/news' => '^2.0'],
        ],
        // Pins psr/cache 1, which doctrine/dbal 4 (required by TYPO3 13) rules out: a conflict two levels deep
        'acme/cache-legacy' => [
            '1.0.0' => ['typo3/cms-core' => '^12.4 || ^13.4', 'psr/cache' => '^1.0'],
        ],
        // Fixed in a later release, with a typo3/cms-core range that already allowed 12
        'acme/fixed-later' => [
            '1.0.0' => ['typo3/cms-core' => '^11.5 || ^12.4', 'psr/log' => '^1.0'],
            '1.1.0' => ['typo3/cms-core' => '^11.5 || ^12.4', 'psr/log' => '^1.0 || ^2.0 || ^3.0'],
        ],
    ];
}

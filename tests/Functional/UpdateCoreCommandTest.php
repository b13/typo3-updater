<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Tests\Functional;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class UpdateCoreCommandTest extends FunctionalTestCase
{
    public static function upgradePathDataProvider(): \Generator
    {
        yield 'TYPO3 11 to 12, swaps cms-composer-installers 3 for 5' => [
            11,
            '^12.4',
            ['acme/news' => '^1.0', 'acme/news-addon' => '^1.0', 'acme/blog' => '^11.0', 'typo3/cms-composer-installers' => '^3.1'],
            [
                'typo3/cms-core' => '12.4.0',
                // Already supports TYPO3 12, the constraint stays
                'acme/news' => '1.0.0',
                'acme/news-addon' => '1.0.0',
                'acme/blog' => '12.0.0',
                'typo3/cms-composer-installers' => '5.0.2',
                // Required by TYPO3 11 only, Composer removes it
                'typo3/symfony-psr-event-dispatcher-adapter' => null,
            ],
            ['acme/news' => '^1.0', 'acme/news-addon' => '^1.0', 'acme/blog' => '^12.0.0', 'typo3/cms-composer-installers' => '^5.0.2'],
        ];
        yield 'TYPO3 12 to 13' => [
            12,
            '^13.4',
            ['acme/news' => '^1.0', 'acme/news-addon' => '^1.0', 'acme/blog' => '^12.0'],
            ['typo3/cms-core' => '13.4.0', 'acme/news' => '3.0.0', 'acme/news-addon' => '3.0.0', 'acme/blog' => '13.0.0'],
            ['acme/news' => '^3.0.0', 'acme/news-addon' => '^3.0.0', 'acme/blog' => '^13.0.0'],
        ];
        yield 'TYPO3 13 to 14, swaps class-alias-loader 1 for 2' => [
            13,
            '^14.3',
            ['acme/news' => '^2.0', 'acme/news-addon' => '^2.0', 'acme/blog' => '^13.0'],
            [
                'typo3/cms-core' => '14.3.0',
                'acme/news' => '3.0.0',
                'acme/news-addon' => '3.0.0',
                'acme/blog' => '14.0.0',
                'typo3/class-alias-loader' => '2.0.1',
            ],
            ['acme/news' => '^3.0.0', 'acme/news-addon' => '^3.0.0', 'acme/blog' => '^14.0.0'],
        ];
    }

    /**
     * @param array<string, string> $require
     * @param array<string, ?string> $expectedVersions
     * @param array<string, string> $expectedConstraints
     */
    #[Test]
    #[DataProvider('upgradePathDataProvider')]
    public function upgradesCoreAndExtensionsToTheNextMajorInOneRun(int $major, string $target, array $require, array $expectedVersions, array $expectedConstraints): void
    {
        $this->createProject($major, $require);

        $this->assertComposerSucceeds('typo3:core:update ' . $target);

        foreach ($expectedVersions as $packageName => $version) {
            self::assertSame($version, $this->installedVersion($packageName), $packageName);
        }
        $expectedConstraints += ['typo3/cms-core' => $target, 'typo3/cms-backend' => $target, 'typo3/cms-frontend' => $target];
        self::assertEquals($expectedConstraints, array_intersect_key($this->rootRequire(), $expectedConstraints));
        // composer.json and composer.lock are in sync, the autoloader was generated
        $this->assertComposerSucceeds('validate --no-check-publish --no-check-all');
        self::assertStringNotContainsString('lock file is not up to date', $this->assertComposerSucceeds('install --dry-run'));
        self::assertFileExists($this->projectDir . '/vendor/autoload.php');
    }

    #[Test]
    public function updatesAnExtensionWhoseNewerReleaseFixesADependencyConflict(): void
    {
        // acme/fixed-later 1.0.0 claims TYPO3 12 support, but pins psr/log 1 which TYPO3 12 does not allow
        $this->createProject(11, ['acme/fixed-later' => '1.0.0']);
        $this->widenConstraints(['acme/fixed-later' => '^1.0']);

        $output = $this->assertComposerSucceeds('typo3:core:update ^12.4');

        self::assertSame('12.4.0', $this->installedVersion('typo3/cms-core'));
        self::assertSame('1.1.0', $this->installedVersion('acme/fixed-later'));
        self::assertSame('^1.1.0', $this->rootRequire()['acme/fixed-later']);
        self::assertStringContainsString('requires psr/log ^1.0', $output);
    }

    #[Test]
    public function raisesARootLibraryConstraintThatBlocksTheUpgrade(): void
    {
        $this->createProject(11, ['acme/logger' => '^1.0']);

        $this->assertComposerSucceeds('typo3:core:update ^12.4');

        self::assertSame('12.4.0', $this->installedVersion('typo3/cms-core'));
        self::assertSame('2.0.0', $this->installedVersion('acme/logger'));
        self::assertSame('^2.0.0', $this->rootRequire()['acme/logger']);
    }

    #[Test]
    public function explainsADependencyConflictWithoutFix(): void
    {
        $this->createProject(11, ['acme/legacy-logger' => '^1.0']);
        $composerJson = (string)file_get_contents($this->projectDir . '/composer.json');

        [$exitCode, $output] = $this->runComposer('typo3:core:update ^12.4');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('acme/legacy-logger', $output);
        self::assertStringContainsString('requires psr/log ^1.0', $output);
        self::assertStringContainsString('TYPO3 12.4.0 requires psr/log ^2.0 || ^3.0', $output);
        self::assertStringNotContainsString('Running composer update', $output);
        self::assertSame($composerJson, file_get_contents($this->projectDir . '/composer.json'));
        self::assertSame('11.5.0', $this->installedVersion('typo3/cms-core'));
    }

    #[Test]
    public function stopsForAnExtensionWithoutCompatibleRelease(): void
    {
        $this->createProject(12, ['acme/abandoned' => '^1.0']);
        $composerJson = (string)file_get_contents($this->projectDir . '/composer.json');

        [$exitCode, $output] = $this->runComposer('typo3:core:update ^13.4');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('acme/abandoned', $output);
        self::assertStringContainsString('requires typo3/cms-core ^11.5 || ^12.4', $output);
        self::assertStringContainsString('No release of acme/abandoned supports TYPO3 13.4.0', $output);
        self::assertSame($composerJson, file_get_contents($this->projectDir . '/composer.json'));
        self::assertSame('1.0.0', $this->installedVersion('acme/abandoned'));
    }

    #[Test]
    public function removesAnExtensionWithoutCompatibleReleaseWhenConfirmed(): void
    {
        $this->createProject(12, ['acme/abandoned' => '^1.0']);

        // Remove the blocking package? Apply the changes?
        [$exitCode, $output] = $this->runComposer('typo3:core:update ^13.4', ['y', 'y']);

        self::assertSame(0, $exitCode, $output);
        self::assertSame('13.4.0', $this->installedVersion('typo3/cms-core'));
        self::assertNull($this->installedVersion('acme/abandoned'));
        self::assertArrayNotHasKey('acme/abandoned', $this->rootRequire());
    }

    #[Test]
    public function updatesAnExtensionThatPinsAnOldVersionOfAnUpgradedExtension(): void
    {
        // acme/news has to move to 3.x for TYPO3 14, acme/news-related 1.0.0 allows 2.x only, 1.1.0 allows both
        $this->createProject(13, ['acme/news' => '^2.0', 'acme/news-related' => '1.0.0']);
        $this->widenConstraints(['acme/news-related' => '^1.0']);

        $this->assertComposerSucceeds('typo3:core:update ^14.3');

        self::assertSame('3.0.0', $this->installedVersion('acme/news'));
        self::assertSame('1.1.0', $this->installedVersion('acme/news-related'));
        self::assertSame('^1.1.0', $this->rootRequire()['acme/news-related']);
    }

    #[Test]
    public function explainsAnExtensionThatPinsAnOldVersionOfAnUpgradedExtension(): void
    {
        $this->createProject(13, ['acme/news' => '^2.0', 'acme/news-pinned' => '^1.0']);

        [$exitCode, $output] = $this->runComposer('typo3:core:update ^14.3');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('acme/news-pinned', $output);
        self::assertStringContainsString('requires acme/news ^2.0, but acme/news has to be upgraded to 3.0.0 or newer', $output);
        self::assertStringNotContainsString('Running composer update', $output);
    }

    #[Test]
    public function explainsAConflictTheAnalysisDoesNotSeeAndRevertsComposerJson(): void
    {
        // TYPO3 13 requires doctrine/dbal 4, which requires psr/cache 3, while the extension pins psr/cache 1
        $this->createProject(12, ['acme/cache-legacy' => '^1.0']);
        $composerJson = (string)file_get_contents($this->projectDir . '/composer.json');

        [$exitCode, $output] = $this->runComposer('typo3:core:update ^13.4');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('Composer could not find package versions that work together with TYPO3 13.4.0', $output);
        self::assertStringContainsString('composer why-not typo3/cms-core 13.4.0', $output);
        self::assertSame($composerJson, file_get_contents($this->projectDir . '/composer.json'));
        self::assertSame('12.4.0', $this->installedVersion('typo3/cms-core'));
    }

    #[Test]
    public function removesASystemExtensionThatWasMergedIntoAnother(): void
    {
        // typo3/cms-backend 13 replaces typo3/cms-t3editor
        $this->createProject(12, ['typo3/cms-t3editor' => '^12.4']);

        $output = $this->assertComposerSucceeds('typo3:core:update ^13.4');

        self::assertStringContainsString('typo3/cms-t3editor', $output);
        self::assertStringContainsString('merged into typo3/cms-backend', $output);
        self::assertSame('13.4.0', $this->installedVersion('typo3/cms-core'));
        self::assertNull($this->installedVersion('typo3/cms-t3editor'));
        self::assertArrayNotHasKey('typo3/cms-t3editor', $this->rootRequire());
    }

    #[Test]
    public function explainsASystemExtensionThatNoLongerExists(): void
    {
        $this->createProject(11, ['typo3/cms-taskcenter' => '^11.5']);

        [$exitCode, $output] = $this->runComposer('typo3:core:update ^12.4');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('The system extension typo3/cms-taskcenter has no release for TYPO3 12.4.0', $output);
        self::assertStringNotContainsString("'typo3/cms-taskcenter:^12.4'", $output);

        // Remove it? Apply the changes?
        [$exitCode, $output] = $this->runComposer('typo3:core:update ^12.4', ['y', 'y']);

        self::assertSame(0, $exitCode, $output);
        self::assertSame('12.4.0', $this->installedVersion('typo3/cms-core'));
        self::assertNull($this->installedVersion('typo3/cms-taskcenter'));
        self::assertArrayNotHasKey('typo3/cms-taskcenter', $this->rootRequire());
    }

    #[Test]
    public function stopsWhenThePlatformDoesNotMeetTheRequirementsOfTheTarget(): void
    {
        $this->createProject(12, [], ['config' => ['platform' => ['php' => '8.1.30']]]);
        $composerJson = (string)file_get_contents($this->projectDir . '/composer.json');

        [$exitCode, $output] = $this->runComposer('typo3:core:update ^13.4');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('TYPO3 13.4.0 requires php ^8.2', $output);
        self::assertStringContainsString('8.1.30', $output);
        self::assertStringContainsString('config.platform', $output);
        self::assertSame($composerJson, file_get_contents($this->projectDir . '/composer.json'));
    }

    #[Test]
    public function keepsPackagesNamedLikeCorePackagesThatAreNotPartOfTheCore(): void
    {
        $this->createProject(13, ['typo3/cms-cli' => '^3.1']);

        $this->assertComposerSucceeds('typo3:core:update ^14.3');

        self::assertSame('14.3.0', $this->installedVersion('typo3/cms-core'));
        self::assertSame('^3.1', $this->rootRequire()['typo3/cms-cli']);
    }

    #[Test]
    public function usesAPreReleaseWhenNoStableReleaseSupportsTheTarget(): void
    {
        $this->createProject(13, ['acme/beta' => '^1.0']);

        $output = $this->assertComposerSucceeds('typo3:core:update ^14.3');

        self::assertSame('2.0.0-beta1', $this->installedVersion('acme/beta'));
        self::assertSame('2.0.0-beta1', $this->rootRequire()['acme/beta']);
        self::assertStringContainsString('pre-release', $output);
    }

    #[Test]
    public function updatesConstraintsInRequireDev(): void
    {
        $this->createProject(13, [], ['require-dev' => ['acme/blog' => '^13.0']]);

        $this->assertComposerSucceeds('typo3:core:update ^14.3');

        self::assertSame('14.0.0', $this->installedVersion('acme/blog'));
        self::assertSame('^14.0.0', $this->rootRequire('require-dev')['acme/blog']);
        self::assertArrayNotHasKey('acme/blog', $this->rootRequire());
    }

    #[Test]
    public function updatesConstraintsOfLocalPackages(): void
    {
        $this->addLocalPackage('acme/site', ['typo3/cms-core' => '^13.4', 'acme/news' => '^2.0']);
        $this->createProject(13, ['acme/site' => '^1.0']);

        $this->assertComposerSucceeds('typo3:core:update ^14.3');

        self::assertSame('14.3.0', $this->installedVersion('typo3/cms-core'));
        self::assertSame('3.0.0', $this->installedVersion('acme/news'));
        $sitePackage = $this->readJson($this->projectDir . '/packages/site/composer.json');
        self::assertSame(['typo3/cms-core' => '^14.3', 'acme/news' => '^3.0.0'], $sitePackage['require']);
    }

    #[Test]
    public function dryRunChangesNothing(): void
    {
        $this->addLocalPackage('acme/site', ['typo3/cms-core' => '^13.4']);
        $this->createProject(13, ['acme/site' => '^1.0', 'acme/news' => '^2.0']);
        $composerJson = (string)file_get_contents($this->projectDir . '/composer.json');
        $sitePackage = (string)file_get_contents($this->projectDir . '/packages/site/composer.json');

        $output = $this->assertComposerSucceeds('typo3:core:update ^14.3 --dry-run');

        self::assertStringContainsString('acme/news', $output);
        self::assertStringContainsString('acme/site', $output);
        self::assertSame($composerJson, file_get_contents($this->projectDir . '/composer.json'));
        self::assertSame($sitePackage, file_get_contents($this->projectDir . '/packages/site/composer.json'));
        self::assertSame('13.4.0', $this->installedVersion('typo3/cms-core'));
    }
}

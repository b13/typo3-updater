<?php

declare(strict_types=1);

namespace B13\Typo3Updater\Tests\Functional;

/*
 * This file is part of the b13/typo3-updater Composer plugin by b13.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\Test;

final class UpdateExtensionsCommandTest extends FunctionalTestCase
{
    #[Test]
    public function preparesExtensionsForTheNextMajorOnTheCurrentCore(): void
    {
        $this->createProject(12, ['acme/news' => '^1.0', 'acme/news-addon' => '^1.0', 'acme/blog' => '^12.0']);

        $output = $this->assertComposerSucceeds('typo3:extensions:update ^13.4');

        // Newest versions that still run on TYPO3 12 and already support 13
        self::assertSame('12.4.0', $this->installedVersion('typo3/cms-core'));
        self::assertSame('2.0.0', $this->installedVersion('acme/news'));
        self::assertSame('2.0.0', $this->installedVersion('acme/news-addon'));
        self::assertSame('^2.0.0', $this->rootRequire()['acme/news']);
        // No release supports both, it needs the core update
        self::assertSame('12.0.0', $this->installedVersion('acme/blog'));
        self::assertStringContainsString('version 13.0.0 would be compatible', $output);
    }

    #[Test]
    public function updatesExtensionsToTheNewestVersionAfterTheCoreUpdate(): void
    {
        $this->createProject(12, ['acme/news' => '^1.0', 'acme/news-addon' => '^1.0', 'acme/blog' => '^12.0']);
        $this->assertComposerSucceeds('typo3:extensions:update ^13.4');
        $this->assertComposerSucceeds('typo3:core:update ^13.4');

        $this->assertComposerSucceeds('typo3:extensions:update ^13.4');

        self::assertSame('13.4.0', $this->installedVersion('typo3/cms-core'));
        self::assertSame('3.0.0', $this->installedVersion('acme/news'));
        self::assertSame('3.0.0', $this->installedVersion('acme/news-addon'));
        self::assertSame('13.0.0', $this->installedVersion('acme/blog'));
    }

    #[Test]
    public function bumpsConstraintsOfLocalPackages(): void
    {
        $this->addLocalPackage('acme/site', ['typo3/cms-core' => '^12.4', 'acme/news' => '^1.0']);
        $this->createProject(12, ['acme/site' => '^1.0', 'acme/news' => '^1.0']);

        $this->assertComposerSucceeds('typo3:extensions:update ^13.4');

        self::assertSame('2.0.0', $this->installedVersion('acme/news'));
        self::assertSame('^2.0.0', $this->readJson($this->projectDir . '/packages/site/composer.json')['require']['acme/news']);
    }

    #[Test]
    public function dryRunChangesNothing(): void
    {
        $this->createProject(12, ['acme/news' => '^1.0']);
        $composerJson = (string)file_get_contents($this->projectDir . '/composer.json');

        $output = $this->assertComposerSucceeds('typo3:extensions:update ^13.4 --dry-run');

        self::assertStringContainsString('acme/news', $output);
        self::assertSame($composerJson, file_get_contents($this->projectDir . '/composer.json'));
        self::assertSame('1.0.0', $this->installedVersion('acme/news'));
    }
}

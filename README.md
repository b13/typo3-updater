# b13/typo3-updater - A Composer plugin to help you update TYPO3 core and extensions

Upgrading a TYPO3 project to a new major version involves several manual
steps:
- checking which extensions are compatible,
- finding newer versions,
- updating constraints in multiple `composer.json` files,
- and running the right Composer commands in the right order.

This plugin automates that entire workflow into two commands and a clear three-step process.

## Installation

```bash
composer require b13/typo3-updater
```

You can set it up for all your projects in a global way:

```bash
composer global require b13/typo3-updater
```

## Upgrade workflow

Upgrading from e.g. TYPO3 12 to 13 is a three-step process:

### Step 1: Prepare extensions for the target TYPO3 version

```bash
composer typo3:extensions:update ^13.4 --dry-run
```

Updates extensions to versions that are compatible with the **target** TYPO3
version, while still running on the **current** core. This is the safest first
step because it doesn't touch the core yet — only extensions are updated.

The command shows a compatibility table comparing each extension against
both the current and target TYPO3 versions, then interactively offers to bump
constraints and run `composer require`.

Use `--dry-run` to only see the table without making changes.


### Step 2: Update TYPO3 core (and remaining extensions)

```bash
composer typo3:core:update ^13.4
```

Moves the project to the next TYPO3 major in one run. Before anything is
changed, it checks every installed package against the target core: extensions
that need a newer release, libraries the new core needs in another version,
your platform (PHP), and system extensions that were merged or removed.
Everything that can be resolved is resolved in a single `composer update -W`.
Where the upgrade cannot work, it stops before changing anything and explains,
package by package, what is in the way and what you can do about it.

Use `--dry-run` to preview all changes without modifying anything.

### Step 3: Update extensions to their latest versions

```bash
composer typo3:extensions:update ^13.4
```

Now that the core is at 13.4, running the same command again finds the
**latest available version** of each extension for the running TYPO3 version.
This ensures you're not stuck on the minimum compatible version but running
the newest release.

Use `--dry-run` to audit which extensions have newer versions available.

### Quick reference

```bash
# Step 1: Prepare extensions for the upgrade
composer typo3:extensions:update ^13.4

# Step 2: Upgrade TYPO3 core and remaining extensions
composer typo3:core:update ^13.4

# Step 3: Bring all extensions to their latest version
composer typo3:extensions:update ^13.4
```

## Commands

### `composer typo3:core:update <version>` - Update TYPO3 core and extensions

The main command for upgrading the TYPO3 core. It handles core packages and third-party extensions in one go.

```bash
composer typo3:core:update ^13.4 --dry-run    # Preview all changes without modifying anything
composer typo3:core:update ^13.4              # Apply changes after confirmation
```

**What it does under the hood:**

1. Resolves the target core: the newest `typo3/cms-core` release matching the constraint, and the matching release of every installed system extension
2. Analyses the project against it, without changing anything:
   - **Platform:** the PHP version (and extensions) the target core requires, including `config.platform` overrides
   - **Packages:** every installed package that requires a `typo3/cms-*` package, a library the target core needs in another version (e.g. `psr/log`), or an old version of a package that has to be upgraded itself. For each, it looks for the oldest release that works with the target (stable first, falls back to a pre-release)
   - **System extensions:** one merged into another (e.g. `typo3/cms-setup` into `typo3/cms-backend` in TYPO3 14) is removed from `composer.json`; one that no longer exists blocks the upgrade
   - **Your own constraints:** a root requirement that rules out what the new core needs is raised; constraints in local packages (path repositories) are updated too
3. Displays the plan: core constraints, merged system extensions, packages to upgrade (with the reason why each one does not work with the target, and the newest compatible version), and local package changes
4. If a package blocks the upgrade, explains why (e.g. "requires psr/log ^1.0, but TYPO3 12.4.0 requires psr/log ^2.0 || ^3.0"), who requires it, and what you can do. If it is only required by your `composer.json`, it offers to remove it (default: no). Otherwise it stops without changing anything
5. Shows the Composer commands to make the same changes by hand, also with `--dry-run`
6. On confirmation: writes the new constraints to `composer.json` (respecting `require` vs `require-dev`) and runs one `composer update <packages> -W --no-autoloader --no-scripts`, so Composer picks the newest versions that fit together
7. Sets the constraints of the upgraded packages to the versions actually installed (`^x.y.z`, or the exact version for a pre-release), then runs `composer update --lock` in a new process to generate the autoloader and run scripts. A new process avoids conflicts with Composer plugins that were replaced during the update (e.g. `typo3/class-alias-loader` 1 -> 2 for TYPO3 14), so `post-update-cmd` scripts run in it
8. If `composer update` fails: reverts `composer.json`, and explains the typical causes, with `composer why-not typo3/cms-core <version>` to dig deeper. Conflicts deeper than the direct requirements of the core are left to Composer's solver, whose report names the packages involved

**Without this plugin** you would need to manually: open `composer.json`, change every `typo3/cms-*` constraint, search Packagist or TER for each extension to find a compatible version, update those constraints too, run `composer update`, and if it fails, figure out which package is the problem and revert your changes.

---

### `composer typo3:extensions:update <version>` - Check and update extension compatibility

A versatile command for managing extensions. It serves two purposes depending on the context:

- **Before a core upgrade** (target version > installed version): shows which extensions are compatible with the target TYPO3 version and offers to update them
- **After a core upgrade** (target version = installed version): finds the latest available version of each extension for the running TYPO3 version and offers to update them

```bash
composer typo3:extensions:update ^13.4 --dry-run    # Show compatibility table only
composer typo3:extensions:update ^13.4               # Interactively update extensions
```

**What it does under the hood:**

1. Loads all installed TYPO3 extensions (from `require`, `require-dev`, and path repositories)
2. For each extension, queries Packagist for the latest version compatible with the **currently installed** TYPO3 core
3. When the target version is newer than the installed version (upgrade scenario), additionally:
   - Queries Packagist for the latest version compatible with the **target** TYPO3 version
   - Shows a compatibility column comparing current vs target
4. Displays a compatibility table with columns:
   - Current installed version
   - Latest compatible version (for the current core)
   - Compatibility status for the current TYPO3 version
   - Target TYPO3 compatibility (only in upgrade scenario)
5. With `--dry-run`: stops after the table
6. Without `--dry-run`: asks for confirmation, then interactively offers to:
   - Bump version constraints in local package `composer.json` files (e.g. path repository extensions)
   - Write the new constraints with `composer require --no-update` (and `composer require --dev --no-update` separately for dev dependencies)
7. Runs `composer update <extensions> -W --no-autoloader --no-scripts`, followed by `composer install` in a new process, like `typo3:core:update`. Extensions that need each other's update (e.g. an add-on requiring the next major of its base extension) are updated together
8. If writing the constraints or `composer update` fails: reverts all modified `composer.json` files to their original state. If only `composer install` fails, the changes are kept, and you can run `composer install` again

**Without this plugin** you would need to: manually check each extension's page on Packagist or TER, compare version constraints, figure out which version supports your target TYPO3 version, and update constraints in potentially multiple `composer.json` files across your project.

## Development

```bash
composer install
composer ci          # cs:check, phpstan and test
composer cs:fix      # apply the TYPO3 coding standards
```

The functional tests (`tests/Functional`, PHP 8.2+) create real Composer
projects and run the commands in them, against fake TYPO3 11 to 14 packages
from a local artifact repository, with the real Composer plugins of the core
(`typo3/class-alias-loader`, `typo3/cms-composer-installers`). They cover every
major upgrade and the conflicts described above, and need no network.
Run only them with `vendor/bin/phpunit --testsuite Functional`. Set
`TYPO3_UPDATER_KEEP_PROJECTS=1` to keep the project of a failing test for
inspection.

### Trying the commands with DDEV

`ddev start` installs a fresh TYPO3 instance in `Build/` with a few real
extensions, and installs this checkout as a global Composer plugin (linked, so
changes apply right away). Every `ddev start` and `ddev restart` resets the
instance, so you can run an upgrade, look at the result, and start over.

```bash
ddev start
ddev typo3-updater core:update ^14.3 --dry-run
ddev typo3-updater core:update ^14.3
ddev typo3-updater extensions:update ^14.3
ddev typo3-updater            # lists the commands
```

The backend is at https://typo3-updater.ddev.site/typo3/ (`admin` / `Password.1`).

The instance starts on TYPO3 13 by default. To start from another major
(11, 12, 13 or 14), set it in `.ddev/.env` and restart:

```bash
echo "TYPO3_VERSION=12" > .ddev/.env
ddev restart
```

The packages of each major are in `.ddev/typo3/composer-<major>.json`. They
include cases the updater has to handle, e.g. `typo3/cms-t3editor` (merged
into `typo3/cms-backend` in TYPO3 13), `typo3/cms-setup` (merged in 14),
`helhum/typo3-console` and `georgringer/news`, which need a new major for the
next TYPO3 version. Free TYPO3 11 and 12 releases all have security
advisories, so the instances for them allow insecure packages.

## Credits

This extension was created by Jochen Roth in 2023 for [b13 GmbH, Stuttgart](https://b13.com).

[Find more TYPO3 extensions we have developed](https://b13.com/useful-typo3-extensions-from-b13-to-you) that help us deliver value in client projects. As part of the way we work, we focus on testing and best practices to ensure long-term performance, reliability, and results in all our code.

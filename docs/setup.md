# Local Development Environment

**NOTE: Documentation assumes you are using MacOS with at least 8GB of memory on an Intel, M1, or M2 processor**

:clap: Thank you for considering to contribute to the YaleSites Platform!

## Requirements & Setup

1. [Contact YaleSites](mailto:yalesites@yale.edu?subject=Developer%20Access%20Request) for access to resources such as Pantheon, Figma designs, etc.
2. [GitHub](#github)
   1. SSH authorization key
   2. [Github Package Personal Access Token](#package-personal-access-token) in environment variable `YALESITES_BUILD_TOKEN`
3. [NVM](#additional-tools)
4. [Node.js 20.x](#additional-tools) (see `.nvmrc`)
5. [Composer](#additional-tools): Version 2.x.
6. [Terminus](#terminus): Machine auth token
7. [Lando](#lando) or [DDEV](#ddev)
8. Docker: Use the version your local development tool wants to install and increase memory resources to at least 3GB memory and 3 CPUs if possible
9. **PHP Version**: 8.3 (as configured in composer.json platform requirement)
10. [Project Setup](#project-setup)
    ```bash
    # Set up local development version of repo
    git clone git@github.com:yalesites-org/yalesites-project
    cd yalesites-project
    npm run setup
    ```
11. [Project Commands](#project-commands)

## Repository Links

Repositories used to make the platform:

- [Yalesites Project](https://github.com/yalesites-org/yalesites-project): Drupal Platform Site (This repo)
  - [Yalsites Project Profile modules](https://github.com/yalesites-org/yalesites-project/tree/develop/web/profiles/custom/yalesites_profile/modules/custom): Each subdirectory should have a README describing the function
- [Atomic Theme](https://github.com/yalesites-org/atomic): Atomic Drupal Theme bridging the Drupal site and the component library
- [Component Library Twig](https://github.com/yalesites-org/component-library-twig): Component Library
  - [Deployed Storybook](https://yalesites-org.github.io/component-library-twig)
- [Tokens](https://github.com/yalesites-org/tokens): Style tokens from Figma used to drive design of the platform and components
- [ESLint Config and Other Formatting](https://github.com/yalesites-org/eslint-config-and-other-formatting): Reusable Linting/Formatting included in the project

## Requirement Details

### GitHub

While the project can be cloned and run locally without it, one must setup an SSH key on their development machine if they wish to push code on any of the yalesites repositories.
Luckily, [GitHub has an intuitive guide on how to setup an SSH key on your machine and register it with your GitHub Account](https://docs.github.com/en/authentication/connecting-to-github-with-ssh/generating-a-new-ssh-key-and-adding-it-to-the-ssh-agent)

In some cases, git will complain about ownership issues when building packages. If this happens to you you can execute the following to mark things like atomic as a safe directory.

```bash
git config --global --add safe.directory /app/web/themes/contrib/atomic'
```

If you use **DDEV**, Composer may instead warn about paths under `/var/www/html/...` inside the container. The committed `.ddev/config.yaml` runs a `post-start` hook that adds `/var/www/html` as a safe directory there so you usually do not need a separate manual step for DDEV.

Keep in mind the above command is a global so it will stay in your `.gitconfig` for future builds.

#### Package Personal Access Token

Each environment that needs to pull @yalesites-org packages from GitHub needs to be authenticated using a "Personal Access Token". This only needs to be done once per-environment.

- Go to `https://github.com/settings/tokens/new`
  - In the "Note" field add something like "YaleSites GitHub Packages"
  - Choose an expiration value
  - Check the box for "write:packages" (this will automatically check all of the "repo" boxes as well)
  - Click "Generate token"
- On your local machine, create an environment variable. This process varies depending on the shell and operating system you use. It will be something similar to this though: `export KEY=value`.
  - The `key` for YaleSites projects needs to be `YALESITES_BUILD_TOKEN`
  - The `value` is the token you created above
- Done!

- [Here's a stack overflow post showing how to set persistent environment variables for various shells](https://unix.stackexchange.com/questions/117467/how-to-permanently-set-environmental-variables)

### Terminus

Pantheon's Terminus is a command-line tool for managing sites. The CLI is required to run many of the scripts for building, updating, and deploying changes between the local development environment and the Pantheon platform.

1. [Install Terminus](https://pantheon.io/docs/terminus/install/)
2. [Setup a valid machine token](https://pantheon.io/docs/machine-tokens)
3. Log in to terminus using the machine token\
   `terminus auth:login --email=<email@example.com> --machine-token=<machine_token>`
4. [Review documentation](https://pantheon.io/docs/terminus/) to get started with the CLI

### Lando

This project supports development with Lando using the Pantheon recipe. This produces a local development environment that matches the hardware and configuration of the Pantheon platform. Most local tooling, including Composer, Drush, Drupal Console, and node applications are available through this recipe.

1. [Review the preflight checks](https://docs.devwithlando.io/installation/preflight.html)
2. [Download and install the latest release](https://github.com/lando/lando/releases)
3. [Setup local certificate authority](https://docs.devwithlando.io/config/security.html)
4. Increase Docker resources: Locate the 'Resources' section in your Docker preferences. For most architectures, this project requires at least 3GB of memory and 3 CPUs. Additional CPUs and memory may be helpful but should stay under the halfway mark of your total available resources. Also disable the _'Start Docker when you log in'_ setting under the 'General' tab.

### DDEV

This project supports development with **DDEV** as well as Lando. The committed `.ddev` configuration provides a local environment suitable for Drupal work with **PHP, MariaDB, Redis** (via the [ddev-redis](https://github.com/ddev/ddev-redis) add-on), and **Nginx**.

1. [Install DDEV](https://docs.ddev.com/en/stable/users/install/ddev-installation/). DDEV must be kept up to date: use the latest release, and upgrade an existing install before working on this project.
2. Ensure Docker Desktop (or your supported Docker engine) is running.
3. Increase Docker resources the same way as for [Lando](#lando): at least **3GB memory** and **3 CPUs** where possible.
4. Add your Terminus machine token to the global DDEV config (see [Pantheon pulls under DDEV](#pantheon-pulls-under-ddev)). Without it, `npm run db:get` and `npm run files:get` fail.

On the Drupal 11 branch the committed `.ddev/config.yaml` sets PHP 8.5 and project type `drupal11`; run `ddev restart` after switching to it. This needs DDEV v1.24.9 or newer, the first release with PHP 8.5 (the `drupal11` project type is older); older DDEV versions cannot run PHP 8.5. The newest DDEV is the safest choice, since v1.24.9 lacks some PHP extensions for 8.5. If you already have a local database from before the switch, run `ddev drush updatedb -y` before `ddev drush cr`, or the cache rebuild fails. If your `web/sites/default/settings.local.php` is an older copy that calls `\Drupal\Component\Assertion\Handle::register();`, remove that line, because Drupal 11 no longer has that class (`web/sites/ys.settings.local.php` has the current version). `scripts/local/setup.sh` warns when it finds it.

The local scripts **default to Lando**. To use DDEV for a shell session when running setup or other `npm run` local scripts:

```bash
export YALESITES_LOCAL_DOCKER_TOOL=ddev
npm run setup
```

The shared selector lives in `scripts/local/local-dev-tool.sh`. It defaults to `lando`, and supports `ddev` for Composer, Drush, cache rebuilds, and Pantheon database/file pulls.

#### Pantheon pulls under DDEV

`ddev pull pantheon` (used by `npm run db:get` and `npm run files:get`) needs a Terminus machine token in your **global** DDEV config — the project config cannot supply it. Set it once per machine:

```bash
ddev config global --web-environment-add="TERMINUS_MACHINE_TOKEN=<your-token>"
```

Without it the pull stops with `Please make sure you have set TERMINUS_MACHINE_TOKEN in ~/.ddev/global_config.yaml`.

Current DDEV reads its global config only from `~/.ddev/`. If you set the token with an older DDEV, it may be in `~/.config/ddev/` instead, which is no longer read; run the command above again to add it to the current config.

The site and environment come from **`DDEV_PANTHEON_SITE`** and **`DDEV_PANTHEON_ENVIRONMENT`** in the committed `.ddev/config.yaml`. To point at a different site or environment without editing that file, create **`.ddev/config.local.yaml`** (ignored by the `.ddev/.gitignore` DDEV generates on first start; do not commit it):

```yaml
web_environment:
  - DDEV_PANTHEON_SITE=my-site-name
  - DDEV_PANTHEON_ENVIRONMENT=dev
```

DDEV merges every `.ddev/config.*.yaml` file into the project configuration, so only create one when you actually want it applied.

Note that `ddev pull` writes the dump to `.ddev/.downloads/db.sql.gz`. The `reference/` directory and its `backup.sql.gz` rotation are Lando-only.

Useful commands:

- **`ddev describe`** — local URL, services, and ports.
- **`ddev drush uli`** — one-time login link.
- **`ddev phpunit <path>`** — run PHPUnit with the project root **`phpunit.xml`**. The command
  supplies `SIMPLETEST_DB` and `SIMPLETEST_BASE_URL`, so kernel tests work as well as unit tests:

  ```bash
  ddev phpunit web/profiles/custom/yalesites_profile/modules/custom/ys_embed/tests
  ```

  Pass a module or test path, not the whole `modules/custom` tree. Drupal's unit and kernel
  tests contaminate each other's container state when hundreds run in one PHPUnit process,
  which produces failures that do not reproduce per module. Running with no path at all also
  pulls in contrib tests with unmet dependencies.

- **`ddev composer unit-test`** — run the PHPUnit Unit suite for every custom module, one
  PHPUnit process per module (Lando: **`lando composer unit-test`**). This is the same command CI
  runs, and it fails if any Unit test fails. It needs no database. Kernel tests are not part of it;
  use **`ddev phpunit <path>`** for those.
- **`ddev redis-cli`** / **`ddev redis-flush`** — inspect or clear the local Redis instance. If these report `service redis does not exist`, run **`ddev restart`**: the Redis container is only created on a restart after the add-on files arrive (for example on first checkout of a branch that adds them).

If **`ddev pull pantheon`** fails with **`mkdir .../.ddev/.downloads: file exists`** while Mutagen performance mode is on, set **`performance_mode: "none"`** for this project (already set in the committed `config.yaml`) or see comments in that file.

### Additional tools

- [Composer](https://getcomposer.org/download/): PHP package manager. Version 2.x. (Can use your selected local development tool instead if you prefer)
- [NVM](https://github.com/nvm-sh/nvm#install--update-script): Node Version Manager
- Node.js 20.x (the version pinned in `.nvmrc`). Via NVM. DDEV installs the same major version in the web container via `nodejs_version` in `.ddev/config.yaml`.

### Cloning the project

To clone the project, the above requirements must be met first. If you have not already cloned the repository:

`git clone git@github.com:yalesites-org/yalesites-project.git`

## Project setup

This repository is a Pantheon Custom Upstream used to create and manage every site on the YaleSites platform. Out of the box this project is not connected to an individual Drupal site. To contribute to this project, we need to connect the local development environment to a Drupal site to leverage the site's files and database.

```bash
# Executing the setup script will prepare the local development environment.
npm run setup
```

Visit the local dev site for **Lando** at the HTTPS URL that follows the `name` in `.lando.local.yml` (with the defaults from `.lando.local.example.yml`, that is [https://yalesites-platform.lndo.site/](https://yalesites-platform.lndo.site/)). For **DDEV**, open the HTTPS URL from `ddev describe` (typically `https://<project>.ddev.site`, matching the `name` in `.ddev/config.yaml`), or run `ddev drush uli`. You can also run `npm run build` to obtain a login link using your selected local tool.

## Working on projects within this repository

_The steps in this section are completed in the aforementioned setup script._

The YaleSites platform organizes work across a series of custom modules, themes, and an installation profile. To avoid an unnecessarily monolithic architecture, each of these dependencies exist in unique repositories that are included via composer. The previously created local development environment is an ideal place for working on these projects within the context of a YaleSite.

By default, composer dependencies are downloaded in a dist packaged version of the project with git metadata removed. When working on a Yale-managed package such as Atomic or the Component Library, the originally downloaded composer dependency must be replaced with the source packaged version. This allows any changes to be tracked in version control.

### Atomic theme

The [YaleSites Atomic theme](https://github.com/yalesites-org/atomic) is a flexible Drupal theme based on the YaleSites design system. The theme is included in the YaleSite installation profile and is the default theme for all new web properties.

```bash
# Step 1: Configure Composer to use source packaged versions.
# Use `ddev composer ...` instead if DDEV is your selected local tool.
lando composer config --global 'preferred-install.yalesites-org/*' source

# Step 2: Manually remove the originally downloaded dist packaged version.
rm -rf web/themes/contrib/atomic

# Step 3: Use Composer to download the new version of the theme.
# Use `ddev composer ...` instead if DDEV is your selected local tool.
lando composer update atomic

# Step 4: Verify that the theme is tracking a remote repository.
git -C web/themes/contrib/atomic ls-remote --get-url
# Returns: https://github.com/yalesites-org/atomic.git

# Step 5: Setup npm linked packages for theme dependencies
npm run local:theme-link
```

## Project Commands

**NOTE: There are more commands, but these are those that current developers feel are most used.**

### NPM

```bash
npm run setup                                   # Setup whole environment
```

```bash
npm run build-with-assets                       # Build/Rebuild with replaced assets
```

```bash
npm run build-with-install                      # Rebuild with fresh imports
```

```bash
npm run local:git-checkout -- -b <branch>       # Switch all four repos to <branch>:
                                                #   updates composer dependencies (skip with -s)
                                                #   switches yalesites-project, atomic,
                                                #   component-library-twig, and tokens to <branch>,
                                                #   falling back to develop (yalesites-project) or
                                                #   main (the others) where it does not exist;
                                                #   with no -b, uses those defaults
                                                #   fast-forwards each repo to its upstream
                                                #   re-links and rebuilds tokens and the component library
                                                # Run `npm run confim` afterward to import config
```

```bash
npm run local:git-checkout -- -h                # More command help
```

```bash
npm run confex                                  # Export drupal configuration
```

```bash
npm run confim                                  # Import drupal configuration
```

```bash
npm run db:get                                  # Download a dev database locally from a pantheon site
```

```bash
npm run files:get                               # Download dev files locally from a pantheon site
```

```bash
npm run content-import                          # Import starterkit content
```

```bash
npm run lint                                    # Lints js, php, and styles
```

```bash
npm run lint:js                                 # ESLint for custom JavaScript code
```

```bash
npm run lint:php                                # PHP CodeSniffer via composer
```

```bash
npm run lint:styles                             # Stylelint for SCSS files
```

```bash
npm run fix:js                                  # Fixes js linting errors if possible
```

```bash
npm run prettier                                # Prettier formatting check
```

```bash
npm run test                                    # Runs prettier and linting
```

### Composer

```bash
lando composer code-sniff                       # Test for PHP linting issues that CI tests against
ddev composer code-sniff                        # DDEV equivalent
```

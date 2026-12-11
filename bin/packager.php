<?php

declare(strict_types=1);

use PhingPackager\BuildSettings;
use PhingPackager\Packager;
use PhingPackager\PhingCommand;

require_once dirname(__DIR__) . '/src/Packager.php';
require_once dirname(__DIR__) . '/src/PhingCommand.php';

$arguments = array_slice($argv, 1);
$command = array_shift($arguments) ?? 'info';
$options = [];
$properties = [];

if (in_array($command, ['help', '--help', '-h'], true)
    || array_intersect(['--help', '-h'], $arguments) !== []) {
    echo <<<'HELP'
Usage: php packager.php <command> [--option=value]

Commands:
  info             Show project packaging configuration
  package          Build a staged release ZIP (alias: package-release)
  package-dev      Build a staged developer ZIP
  prepare-release  Apply release metadata to the working tree
  prepare-dev      Apply developer metadata to the working tree
  reset-since      Restore the @since deployment token
  phing            Launch an existing Phing build or the shared build.xml

Options:
  --cwd=PATH         Project working directory (default: current directory)
  --config=PATH      Project JSON config (default: .pf/build/package.config.json)
  --workspace=PATH   Optional workspace JSON profile (or PF_PACKAGER_PROFILE)
  --root=PATH        Override the project source root
  --version=VERSION  Override the package version
  --date=DATE        Override the metadata date
  --output-dir=PATH  Override the package output directory
  --stage-dir=PATH   Override the staging directory
  --github-env=PATH  Append package facts to a GitHub environment file
  --env-file=PATH    Alias for --github-env
  --phing=PATH       Shared PHAR for phing command (or PHING_PHAR)
  --build-file=PATH  Project XML for phing command (default: shared build.xml)
  --target=NAME      Phing target (default: selected XML's default target)
  --property=K=V     Extra Phing property, repeatable
  --help, -h        Show this help without loading a project config

HELP;
    exit(0);
}

try {
    if (PHP_VERSION_ID < 80100) {
        throw new RuntimeException('Phing Packager requires PHP CLI 8.1 or later.');
    }
    $valid = $command === 'phing'
        ? ['cwd', 'config', 'workspace', 'version', 'date', 'phing', 'build-file', 'target', 'property']
        : ['cwd', 'config', 'workspace', 'root', 'version', 'date', 'output-dir', 'stage-dir', 'github-env', 'env-file'];
    foreach ($arguments as $argument) {
        if (!preg_match('/^--([a-z-]+)=(.*)$/sD', $argument, $parts) || !in_array($parts[1], $valid, true)) {
            throw new RuntimeException('Unknown option or missing =VALUE: ' . $argument);
        }
        [, $name, $value] = $parts;
        if ($name === 'property') {
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9._-]*)=(.*)$/sD', $value, $property)) {
                throw new RuntimeException('Use --property=NAME=VALUE.');
            }
            $properties[$property[1]] = $property[2];
        } elseif (array_key_exists($name, $options)) {
            throw new RuntimeException('Option is repeated: --' . $name);
        } else {
            $options[$name] = $value;
        }
    }
    $cwd = BuildSettings::resolvePath($options['cwd'] ?? '.', getcwd());
    if (!is_dir($cwd)) {
        throw new RuntimeException('Project working directory not found: ' . $cwd);
    }
    unset($options['cwd']);

    if ($command === 'phing') {
        exit(PhingCommand::run($options, $properties, $cwd));
    }

    $config = $options['config'] ?? BuildSettings::projectConfig($cwd);
    unset($options['config']);
    Packager::fromConfig($config, $options, $cwd)->run($command);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}

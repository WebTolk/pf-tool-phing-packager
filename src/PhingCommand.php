<?php

declare(strict_types=1);

namespace PhingPackager;

use RuntimeException;

require_once __DIR__ . '/BuildSettings.php';

final class PhingCommand
{
    public static function run(array $options, array $properties, string $cwd): int
    {
        $rawPhar = $options['phing'] ?? (getenv('PHING_PHAR') ?: '');
        if ($rawPhar === '') {
            throw new RuntimeException('Supply a shared Phing PHAR with --phing=PATH or PHING_PHAR.');
        }
        $phar = BuildSettings::resolvePath($rawPhar, $cwd);
        $sharedBuild = dirname(__DIR__) . '/build.xml';
        $build = BuildSettings::resolvePath($options['build-file'] ?? $sharedBuild, $cwd);
        if (!is_file($phar) || strtolower(pathinfo($phar, PATHINFO_EXTENSION)) !== 'phar') {
            throw new RuntimeException('Phing PHAR file not found: ' . $phar);
        }
        if (!is_file($build)) {
            throw new RuntimeException('Phing build file not found: ' . $build);
        }

        $workspace = BuildSettings::workspace($options['workspace'] ?? null, $cwd);
        $usesPackager = $build === realpath($sharedBuild) || isset($options['config']);
        $values = $usesPackager
            ? self::adapterProperties($options, $workspace, $cwd)
            : self::nativeProperties($options, $workspace, $cwd);
        $conflicts = array_intersect_key($properties, $values);
        if ($conflicts !== []) {
            throw new RuntimeException('These Phing properties are set by the build options: ' . implode(', ', array_keys($conflicts)));
        }

        $command = [PHP_BINARY, $phar, '-f', $build];
        foreach (array_replace($values, $properties) as $name => $value) {
            $command[] = "-D$name=$value";
        }
        if (isset($options['target'])) {
            $target = $options['target'];
            if ($target === '' || str_starts_with($target, '-')) {
                throw new RuntimeException('Supply a Phing target name with --target.');
            }
            $command[] = $target;
        }

        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $cwd, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException('Failed to launch Phing using the selected PHP CLI.');
        }

        return proc_close($process);
    }

    private static function adapterProperties(array $options, array $workspace, string $cwd): array
    {
        $properties = [
            'packagerRoot' => dirname(__DIR__),
            'config' => isset($options['config'])
                ? BuildSettings::resolvePath($options['config'], $cwd)
                : BuildSettings::projectConfig($cwd),
        ];
        if ($workspace['path'] !== null) {
            $properties['workspaceConfig'] = $workspace['path'];
        }
        if (isset($options['version'])) {
            $properties['buildVersion'] = BuildSettings::version($options['version']);
        }
        if (isset($options['date'])) {
            $properties['buildDate'] = $options['date'];
        }

        return $properties;
    }

    private static function nativeProperties(array $options, array $workspace, string $cwd): array
    {
        $data = $workspace['data'];
        $defaults = BuildSettings::readJson(dirname(__DIR__) . '/config/defaults.json');
        $version = isset($options['version']) ? BuildSettings::version($options['version']) : null;
        $date = BuildSettings::date($data, $options['date'] ?? null);
        $tokens = BuildSettings::tokens([$workspace], [
            'root' => $cwd, 'config' => null, 'version' => $version, 'date' => $date, 'mode' => 'phing',
        ]);
        $patterns = [];
        foreach ([...$defaults['exclude'], ...BuildSettings::stringList($data['exclude'] ?? [], 'workspace exclude')] as $pattern) {
            $pattern = str_replace('\\', '/', trim($pattern));
            if (preg_match('/[,\s]/', $pattern)) {
                throw new RuntimeException('Native Phing excludes cannot contain comma or whitespace: ' . $pattern);
            }
            $patterns[] = str_ends_with($pattern, '/') ? $pattern . '**' : $pattern;
        }
        $properties = ['PACKAGER_EXCLUDES' => implode(',', $patterns), 'BUILD_DATE' => $date];
        if ($version !== null) {
            $properties['BUILD_VERSION'] = $version;
        }
        foreach ($tokens as $token => $value) {
            if (in_array($token, ['__BUILD_DATE__', '__BUILD_VERSION__'], true)) {
                continue;
            }
            $properties['workspace.' . substr($token, 2, -2)] = $value;
        }

        return $properties;
    }
}

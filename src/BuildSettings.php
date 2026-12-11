<?php

declare(strict_types=1);

namespace PhingPackager;

use JsonException;
use RuntimeException;

final class BuildSettings
{
    public const REQUIRED_TOKENS = ['__BUILD_VERSION__', '__BUILD_DATE__', '__AUTHOR_URL__'];

    public static function readJson(string $path): array
    {
        if (!is_file($path) || ($contents = file_get_contents($path)) === false) {
            throw new RuntimeException('JSON file is missing or unreadable: ' . $path);
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid JSON in ' . $path . '. ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($data) || !str_starts_with(ltrim($contents), '{')) {
            throw new RuntimeException('Expected a JSON object in ' . $path);
        }

        return $data;
    }

    public static function resolvePath(string $path, string $base): string
    {
        $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        $absolute = str_starts_with($path, DIRECTORY_SEPARATOR)
            || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;
        $candidate = $absolute ? $path : $base . DIRECTORY_SEPARATOR . $path;

        return self::canonicalPath($candidate);
    }

    private static function canonicalPath(string $path): string
    {
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }
        $parent = dirname($path);
        if ($parent === $path) {
            return $path;
        }
        $canonicalParent = self::canonicalPath($parent);

        return match (basename($path)) {
            '.' => $canonicalParent,
            '..' => dirname($canonicalParent),
            default => rtrim($canonicalParent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($path),
        };
    }

    public static function projectConfig(string $cwd): string
    {
        $standard = self::resolvePath('.pf/build/package.config.json', $cwd);
        $legacy = self::resolvePath('.agents/build/package.config.json', $cwd);

        return !is_file($standard) && is_file($legacy) ? $legacy : $standard;
    }

    /** @return array{path: string|null, data: array} */
    public static function workspace(?string $profile, string $cwd): array
    {
        $profile = $profile ?: (getenv('PF_PACKAGER_PROFILE') ?: null);
        if ($profile === null) {
            return ['path' => null, 'data' => []];
        }
        $path = self::resolvePath($profile, $cwd);
        $data = self::readJson($path);
        $unknown = array_diff(array_keys($data), ['dateFormat', 'tokens', 'exclude', 'requiredTokens', 'tokenProvider']);
        if ($unknown !== []) {
            throw new RuntimeException('Unknown workspace settings: ' . implode(', ', $unknown));
        }

        return ['path' => $path, 'data' => $data];
    }

    public static function version(string $version): string
    {
        $version = preg_replace('/^v(?=[0-9])/', '', $version);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._+\-]*$/D', $version)) {
            throw new RuntimeException('Supply a version containing only letters, digits, dot, underscore, plus or hyphen.');
        }

        return $version;
    }

    public static function date(array $settings, ?string $override): string
    {
        if ($override !== null && $override !== '') {
            return $override;
        }
        $format = $settings['dateFormat'] ?? 'Y-m-d';
        if (!is_string($format) || $format === '') {
            throw new RuntimeException('dateFormat must be a nonempty PHP date format.');
        }

        return gmdate($format);
    }

    public static function stringList(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new RuntimeException($field . ' must be a list of strings.');
        }
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new RuntimeException($field . ' must contain nonempty strings.');
            }
        }

        return $value;
    }

    public static function tokens(array $layers, array $context): array
    {
        $tokens = ['__BUILD_DATE__' => $context['date']];
        if ($context['version'] !== null) {
            $tokens['__BUILD_VERSION__'] = $context['version'];
        }
        foreach ($layers as $layer) {
            $settings = $layer['data'];
            $values = $settings['tokens'] ?? [];
            if (!is_array($values)) {
                throw new RuntimeException('tokens must be an object that maps markers to strings.');
            }
            $tokens = array_replace($tokens, self::validateTokens($values));
            if (isset($settings['tokenProvider'])) {
                $tokens = array_replace($tokens, self::providerTokens($layer, $context, $tokens));
            }
        }

        return $tokens;
    }

    private static function providerTokens(array $layer, array $context, array $tokens): array
    {
        $provider = $layer['data']['tokenProvider'];
        if (!is_string($provider) || $provider === '' || $layer['path'] === null) {
            throw new RuntimeException('tokenProvider must name a PHP file relative to its configuration.');
        }
        $path = self::resolvePath($provider, dirname($layer['path']));
        if (!is_file($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
            throw new RuntimeException('PHP token provider not found: ' . $path);
        }

        // Isolate the included file from variables in this method.
        $callback = (static fn (string $file) => require $file)($path);
        if (!is_callable($callback)) {
            throw new RuntimeException('Token provider must return a callable: ' . $path);
        }
        $values = $callback($context + ['tokens' => $tokens]);
        if (!is_array($values)) {
            throw new RuntimeException('Token provider must return an array: ' . $path);
        }

        return self::validateTokens($values);
    }

    private static function validateTokens(array $tokens): array
    {
        foreach ($tokens as $name => $value) {
            if (!is_string($name) || !preg_match('/^__[A-Z][A-Z0-9_]*__$/D', $name) || !is_string($value)) {
                throw new RuntimeException('Tokens must map names such as __AUTHOR_URL__ to strings.');
            }
            if (in_array($name, ['__BUILD_VERSION__', '__BUILD_DATE__'], true)) {
                throw new RuntimeException('Set ' . $name . ' through the build version or date.');
            }
        }

        return $tokens;
    }
}

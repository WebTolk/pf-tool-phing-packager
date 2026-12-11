<?php

declare(strict_types=1);

namespace PhingPackager;

use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

require_once __DIR__ . '/BuildSettings.php';

final class Packager
{
    private array $config;
    private string $configPath;
    private string $projectBaseDir;
    private string $root;
    private string $version;
    private string $date;
    private string $outputDir;
    private ?string $stageDir;
    private ?string $envFile;
    private array $workspace;
    private array $projectSettings;
    private array $requiredTokens;
    private array $tokenFiles;

    public static function fromConfig(string $configPath, array $options = [], ?string $baseDir = null): self
    {
        return new self($configPath, $options, $baseDir ?? getcwd());
    }

    private function __construct(string $configPath, array $options, string $baseDir)
    {
        $this->projectBaseDir = $this->resolvePath($baseDir, getcwd());
        $this->configPath = $this->resolvePath($configPath, $this->projectBaseDir);

        $defaults = BuildSettings::readJson(dirname(__DIR__) . '/config/defaults.json');
        $project = BuildSettings::readJson($this->configPath);
        $this->workspace = BuildSettings::workspace($options['workspace'] ?? null, $this->projectBaseDir);
        $workspace = $this->workspace['data'];
        $this->projectSettings = $project;
        if (isset($project['authorUrl']) || isset($project['link'])) {
            $this->projectSettings['tokens'] = array_replace(
                ['__AUTHOR_URL__' => $project['authorUrl'] ?? $project['link']],
                $project['tokens'] ?? []
            );
        }
        $this->config = array_replace($defaults, $workspace, $project);
        $this->config['replace'] = array_replace($defaults['replace'], $project['replace'] ?? []);
        $this->config['exclude'] = [
            ...$defaults['exclude'],
            ...BuildSettings::stringList($workspace['exclude'] ?? [], 'workspace exclude'),
            ...BuildSettings::stringList($project['exclude'] ?? [], 'project exclude'),
        ];
        $this->config['include'] = BuildSettings::stringList($project['include'] ?? [], 'include');
        $this->config['textExtensions'] = BuildSettings::stringList($this->config['textExtensions'], 'textExtensions');
        $this->requiredTokens = array_unique([
            ...BuildSettings::REQUIRED_TOKENS,
            ...BuildSettings::stringList($workspace['requiredTokens'] ?? [], 'workspace requiredTokens'),
            ...BuildSettings::stringList($project['requiredTokens'] ?? [], 'project requiredTokens'),
        ]);
        foreach ($this->requiredTokens as $token) {
            if (!preg_match('/^__[A-Z][A-Z0-9_]*__$/D', $token)) {
                throw new RuntimeException('Invalid required token: ' . $token);
            }
        }
        $this->tokenFiles = $this->normalizeExcludePatterns(BuildSettings::stringList($project['tokenFiles'] ?? [], 'tokenFiles'));

        $configRoot = dirname($this->configPath);
        $rootOption = $this->stringOption($options, 'root');

        if ($rootOption !== '') {
            $this->root = $this->resolvePath($rootOption, $this->projectBaseDir);
        } elseif (!empty($this->config['root'])) {
            $this->root = $this->resolvePath((string) $this->config['root'], $configRoot);
        } else {
            $this->root = $this->projectBaseDir;
        }

        if (!is_dir($this->root)) {
            throw new RuntimeException('Project source root is not a directory: ' . $this->root);
        }

        if (!is_string($this->config['name'] ?? null) || trim($this->config['name']) === '') {
            throw new RuntimeException('Config must define a nonempty package name.');
        }

        $this->version = BuildSettings::version($this->stringOption($options, 'version', (string) ($this->config['version'] ?? '')));
        $this->date = BuildSettings::date($this->config, $options['date'] ?? null);
        $this->outputDir = $this->resolvePath(
            $this->stringOption($options, 'output-dir', (string) ($this->config['packageDir'] ?? '.packages')),
            $this->root
        );
        $stageOption = $this->stringOption($options, 'stage-dir', (string) ($this->config['stageDir'] ?? ''));
        $this->stageDir = $stageOption !== '' ? $this->resolvePath($stageOption, $this->root) : null;
        $this->envFile = $this->stringOption($options, 'github-env', $this->stringOption($options, 'env-file')) ?: null;
    }

    public function run(string $command): void
    {
        $command = $this->normalizeCommand($command);

        match ($command) {
            'info' => $this->info(),
            'prepareRelease' => $this->prepareRelease(),
            'packageRelease' => $this->packageRelease(),
            'prepareDev' => $this->prepareDev(),
            'packageDev' => $this->packageDev(),
            'resetSince' => $this->resetSince(),
            default => throw new RuntimeException('Unknown packager command: ' . $command),
        };
    }

    public function info(): void
    {
        $this->writeln('==== Project Info ===');
        $this->writeln('Name               ' . (string) $this->config['name']);
        $this->writeln('[RELEASE] Version  ' . $this->version);
        $this->writeln('[RELEASE] Package  ' . $this->getPackageName($this->version));
        $this->writeln('[DEV] Version      ' . $this->getDevVersion());
        $this->writeln('[DEV] Package      ' . $this->getPackageName($this->getDevVersion()));
        $this->writeln('Base Directory     ' . $this->root);
        $this->writeln('Config             ' . $this->configPath);
        if ($this->workspace['path'] !== null) {
            $this->writeln('Workspace profile  ' . $this->workspace['path']);
        }
        $this->writeln('Package Directory  ' . $this->outputDir);
    }

    public function prepareRelease(): void
    {
        $this->writeln('==== Prepare ' . (string) $this->config['name'] . ' ' . $this->version . ' Release ===');
        $changed = $this->applyMetadata($this->root, $this->getFiles($this->root), $this->version, false);
        $this->writeln('Prepared files: ' . count($changed));
    }

    public function packageRelease(): void
    {
        $this->writeln('==== Package ' . (string) $this->config['name'] . ' ' . $this->version . ' Release ===');
        $packagePath = $this->createStagedPackage($this->version, false);
        $this->appendEnv($packagePath, $this->version);
        $this->writeln('Package created: ' . $packagePath);
    }

    public function prepareDev(): void
    {
        $devVersion = $this->getDevVersion();
        $this->writeln('==== Prepare ' . (string) $this->config['name'] . ' ' . $devVersion . ' Dev ===');
        $this->applyMetadata($this->root, $this->getFiles($this->root), $devVersion, true);
        $this->updatePhpStormCopyrights((string) $this->replaceConfig('deployVersionToken'), date('F Y'));
        $this->writeln('Dev metadata restored');
    }

    public function packageDev(): void
    {
        $devVersion = $this->getDevVersion();
        $this->writeln('==== Package ' . (string) $this->config['name'] . ' ' . $devVersion . ' Dev ===');
        $packagePath = $this->createStagedPackage($devVersion, true);
        $this->appendEnv($packagePath, $devVersion);
        $this->writeln('Package created: ' . $packagePath);
    }

    public function resetSince(): void
    {
        $token = (string) $this->replaceConfig('sinceResetToken');
        $this->writeln('==== Reset @since to ' . $token . ' ===');

        $changed = [];
        foreach ($this->getFiles($this->root) as $path) {
            if (!$this->isTextFile($path)) {
                continue;
            }

            $file = $this->root . DIRECTORY_SEPARATOR . $this->normalizePath($path);
            $original = (string) file_get_contents($file);
            $updated = $this->replaceDocblockValue($original, '@since', $token);

            if ($updated !== $original) {
                $this->writeFile($file, $updated);
                $changed[] = $path;
            }
        }

        $this->writeln('Reset files: ' . count($changed));
    }

    private function createStagedPackage(string $version, bool $dev): string
    {
        $stageBase = $this->stageDir ?? $this->resolvePath('.stage', $this->outputDir);
        $extraExclude = [];
        foreach (array_unique([$stageBase, $this->outputDir]) as $generatedDirectory) {
            $relative = $this->relativePath($this->root, $generatedDirectory);
            if ($relative !== $generatedDirectory) {
                $extraExclude[] = $relative . '/';
            }
            if ($this->isSamePath($generatedDirectory, $this->root)) {
                throw new RuntimeException('Output and staging directories must differ from the source root.');
            }
        }
        foreach ([$this->configPath, $this->workspace['path']] as $controlFile) {
            if ($controlFile !== null && ($relative = $this->relativePath($this->root, $controlFile)) !== $controlFile) {
                $extraExclude[] = $relative;
            }
        }
        $packageName = $this->getPackageName($version);
        $files = $this->getFiles($this->root, $extraExclude, $this->config['include']);
        if ($files === []) {
            throw new RuntimeException('The package file selection is empty.');
        }

        $stageRoot = $stageBase . DIRECTORY_SEPARATOR . 'pf-packager-' . bin2hex(random_bytes(12));
        if (!mkdir($stageRoot, 0777, true)) {
            throw new RuntimeException('Failed to create a unique staging directory: ' . $stageRoot);
        }

        try {
            $tokens = BuildSettings::tokens(
                [$this->workspace, ['path' => $this->configPath, 'data' => $this->projectSettings]],
                ['root' => $this->root, 'config' => $this->configPath, 'version' => $version, 'date' => $this->date, 'mode' => $dev ? 'dev' : 'release']
            );
            $this->copyFiles($this->root, $stageRoot, $files);
            $this->applyMetadata($stageRoot, $files, $version, $dev, $tokens);

            if (!is_dir($this->outputDir) && !mkdir($this->outputDir, 0777, true) && !is_dir($this->outputDir)) {
                throw new RuntimeException('Failed to create output directory: ' . $this->outputDir);
            }

            $packagePath = $this->outputDir . DIRECTORY_SEPARATOR . $packageName;
            $this->createZipArchive($stageRoot, $packagePath, $files);

            return $packagePath;
        } finally {
            $this->removeDirectory($stageRoot);
        }
    }

    private function applyMetadata(string $root, array $files, string $version, bool $dev, ?array $tokens = null): array
    {
        $changed = [];
        $docVersion = $dev ? (string) $this->replaceConfig('deployVersionToken') : $version;
        $deployVersion = $dev ? (string) $this->replaceConfig('deployVersionToken') : $version;

        foreach ($files as $path) {
            $legacyText = $this->isTextFile($path);
            $tokenText = $tokens !== null && ($this->tokenFiles === [] ? $legacyText : $this->isExcluded($path, $this->tokenFiles));
            if (!$legacyText && !$tokenText) {
                continue;
            }

            $file = $root . DIRECTORY_SEPARATOR . $this->normalizePath($path);
            $original = file_get_contents($file);
            if ($original === false) {
                throw new RuntimeException('Failed to read package source: ' . $path);
            }
            $updated = $original;

            if ($legacyText) {
                $updated = $this->applyLegacyMetadata($updated, $version, $docVersion, $deployVersion);
            }
            if ($tokenText) {
                $updated = strtr($updated, $tokens);
                foreach ($this->requiredTokens as $token) {
                    if (str_contains($updated, $token)) {
                        throw new RuntimeException('Unresolved required token ' . $token . ' in ' . $path);
                    }
                }
            }

            if ($updated !== $original) {
                $this->writeFile($file, $updated);
                $changed[] = $path;
            }
        }

        if ($this->replaceEnabled('versionPackageJson')) {
            $relative = str_replace('\\', '/', (string) ($this->config['packageJsonPath'] ?? 'build/package.json'));
            if (in_array($relative, $files, true)) {
                $packageJson = $root . DIRECTORY_SEPARATOR . $this->normalizePath($relative);
                $original = file_get_contents($packageJson);
                if ($original === false) {
                    throw new RuntimeException('Failed to read ' . $relative);
                }
                $updated = preg_replace_callback('/"version":\s*"[^"\r\n]*"/', fn () => '"version": "' . $version . '"', $original) ?? $original;
                if ($updated !== $original) {
                    $this->writeFile($packageJson, $updated);
                    $changed[] = $relative;
                }
            }
        }

        return array_values(array_unique($changed));
    }

    private function applyLegacyMetadata(string $updated, string $version, string $docVersion, string $deployVersion): string
    {
        if ($this->replaceEnabled('versionDocblock')) {
            $updated = $this->replaceDocblockValue($updated, '@version', $docVersion);
            $updated = $this->replaceDocblockValue($updated, '* Version:', $version);
        }

        if ($this->replaceEnabled('versionXml')) {
            $updated = $this->replaceXmlValue($updated, 'version', $version);
        }

        if ($this->replaceEnabled('dateDocblock')) {
            $updated = $this->replaceDocblockValue($updated, '@date', $this->date);
        }

        if ($this->replaceEnabled('dateXml')) {
            $updated = $this->replaceXmlValue($updated, 'date', $this->date);
        }

        if ($this->replaceEnabled('creationDateXml')) {
            $updated = $this->replaceXmlValue($updated, 'creationDate', $this->date);
        }

        if ($this->replaceEnabled('package') && !empty($this->config['name'])) {
            $updated = $this->replaceDocblockValue($updated, '@package', $this->config['name']);
        }

        if ($this->replaceEnabled('author') && !empty($this->config['author'])) {
            $updated = $this->replaceDocblockValue($updated, '@author', $this->config['author']);
            $updated = $this->replaceXmlValue($updated, 'author', $this->config['author']);
        }

        if ($this->replaceEnabled('authorEmail') && !empty($this->config['authorEmail'])) {
            $updated = $this->replaceDocblockValue($updated, '@authorEmail', $this->config['authorEmail']);
            $updated = $this->replaceDocblockValue($updated, '@email', $this->config['authorEmail']);
            $updated = $this->replaceXmlValue($updated, 'authorEmail', $this->config['authorEmail']);
        }

        if ($this->replaceEnabled('link') && !empty($this->config['link'])) {
            $updated = $this->replaceDocblockValue($updated, '@link', $this->config['link']);
            $updated = $this->replaceXmlValue($updated, 'authorUrl', $this->config['link']);
        }

        if ($this->replaceEnabled('copyright') && !empty($this->config['copyright'])) {
            $copyright = $this->getCopyrightText();
            $updated = $this->replaceDocblockValue($updated, '@copyright', $copyright);
            $updated = $this->replaceXmlValue($updated, 'copyright', $copyright);
        }

        $updated = str_replace(
            [(string) $this->replaceConfig('deployVersionToken'), (string) $this->replaceConfig('deployDateToken')],
            [$deployVersion, $this->date],
            $updated
        );

        return $updated;
    }

    private function replaceDocblockValue(string $source, string $label, string $value): string
    {
        return preg_replace_callback(
            '~(' . preg_quote($label, '~') . '[ \t]+)[^\r\n]*?(?=[ \t]*\*/|\r?$)~m',
            static fn (array $match): string => $match[1] . $value,
            $source
        ) ?? $source;
    }

    private function replaceXmlValue(string $source, string $element, string $value): string
    {
        $escaped = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8', false);
        $pattern = '~(<' . $element . '>)[^<]*(</' . $element . '>)~';

        return preg_replace_callback($pattern, static fn (array $match): string => $match[1] . $escaped . $match[2], $source) ?? $source;
    }

    private function createZipArchive(string $root, string $packagePath, array $files): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Enable the PHP ZIP extension for package builds.');
        }
        $temporary = tempnam(dirname($packagePath), '.pf-zip-');
        if ($temporary === false) {
            throw new RuntimeException('Failed to create a temporary ZIP beside ' . $packagePath);
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Failed to open temporary ZIP for ' . $packagePath);
            }
            try {
                foreach ($files as $path) {
                    $absolute = $root . DIRECTORY_SEPARATOR . $this->normalizePath($path);
                    if (!$zip->addFile($absolute, $path)) {
                        throw new RuntimeException('Failed to add to ZIP: ' . $path);
                    }
                }
            } finally {
                if (!$zip->close()) {
                    throw new RuntimeException('Failed to finalize ZIP: ' . $packagePath);
                }
            }
            if (!rename($temporary, $packagePath)) {
                throw new RuntimeException('Failed to publish completed ZIP: ' . $packagePath);
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function getFiles(string $root, array $extraExclude = [], array $include = []): array
    {
        $exclude = array_merge((array) ($this->config['exclude'] ?? []), $extraExclude);
        $patterns = $this->normalizeExcludePatterns($exclude);
        $include = $this->normalizeExcludePatterns($include);
        $root = rtrim($this->normalizePath($root), DIRECTORY_SEPARATOR);
        $rootLength = strlen($root) + 1;
        $files = [];

        if (!is_dir($root)) {
            return [];
        }

        $directories = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator($directories, function ($item) use ($rootLength, $patterns): bool {
            if ($item->isLink()) {
                return false;
            }
            $relative = str_replace('\\', '/', substr($item->getPathname(), $rootLength));

            return !$this->isExcluded($relative, $patterns)
                && (!$item->isDir() || !$this->isExcluded($relative . '/', $patterns));
        });
        $iterator = new RecursiveIteratorIterator($filter);
        foreach ($iterator as $item) {
            if (!$item->isFile()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($item->getPathname(), $rootLength));
            if ($include === [] || $this->isExcluded($relative, $include)) {
                $files[] = $relative;
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }

    private function copyFiles(string $sourceRoot, string $targetRoot, array $files): void
    {
        foreach ($files as $path) {
            $source = $sourceRoot . DIRECTORY_SEPARATOR . $this->normalizePath($path);
            $target = $targetRoot . DIRECTORY_SEPARATOR . $this->normalizePath($path);
            $directory = dirname($target);

            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                throw new RuntimeException('Failed to create staged directory: ' . $directory);
            }

            if (!copy($source, $target)) {
                throw new RuntimeException('Failed to copy staged file: ' . $path);
            }
        }
    }

    private function updatePhpStormCopyrights(string $version, string $date): void
    {
        $root = $this->root . DIRECTORY_SEPARATOR . $this->normalizePath((string) ($this->config['phpStormCopyrightsPath'] ?? '.idea/copyright'));
        if (!is_dir($root)) {
            return;
        }

        foreach ($this->getFiles($root, ['profiles_settings.xml']) as $path) {
            $file = $root . DIRECTORY_SEPARATOR . $this->normalizePath($path);
            $original = (string) file_get_contents($file);
            $updated = preg_replace('/@version(\s*).+?\&#10/', '@version${1}' . $version . '&#10', $original) ?? $original;
            $updated = preg_replace('/@date(\s*).+?\&#10/', '@date${1}' . $date . '&#10;', $updated) ?? $updated;
            if ($updated !== $original) {
                $this->writeFile($file, $updated);
            }
        }
    }

    private function appendEnv(string $packagePath, string $version): void
    {
        if ($this->envFile === null) {
            return;
        }

        $lines = [
            'PACKAGE_DISPLAY_NAME=' . (string) $this->config['name'],
            'PACKAGE_BUILD_VERSION=' . $version,
            'PACKAGE_RELEASE_TAG=v' . ltrim($version, 'v'),
            'PACKAGE_FILE=' . str_replace('\\', '/', $this->relativePath($this->root, $packagePath)),
        ];

        if (file_put_contents($this->envFile, implode(PHP_EOL, $lines) . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Failed to append GitHub env file: ' . $this->envFile);
        }
    }

    private function normalizeCommand(string $command): string
    {
        return match ($command) {
            'package', 'package-release', 'packageRelease' => 'packageRelease',
            'package-dev', 'packageDev' => 'packageDev',
            'prepare-release', 'prepareRelease' => 'prepareRelease',
            'prepare-dev', 'prepareDev' => 'prepareDev',
            'reset-since', 'resetSince' => 'resetSince',
            default => $command,
        };
    }

    private function getDevVersion(): string
    {
        $parts = explode('.', $this->version);
        $last = array_key_last($parts);

        foreach ($parts as $index => $part) {
            if ($index === $last) {
                $parts[$index] = (string) (((int) $part) + 1) . '-dev';
            }
        }

        return implode('.', $parts);
    }

    private function getPackageName(string $version): string
    {
        $name = strtr(
            (string) ($this->config['packageNamePattern'] ?? '{name}_{version}.zip'),
            ['{name}' => $this->config['name'], '{version}' => $version]
        );
        if (!str_ends_with(strtolower($name), '.zip') || preg_match('~[\\\\/:*?"<>|\x00-\x1F]~', $name)) {
            throw new RuntimeException('Package name must be a portable ZIP filename.');
        }

        return $name;
    }

    private function getCopyrightText(): string
    {
        $year = date('Y');
        $date = !empty($this->config['projectDateStart']) && $this->config['projectDateStart'] !== $year
            ? (string) $this->config['projectDateStart'] . ' - ' . $year
            : $year;

        return sprintf((string) $this->config['copyright'], $date);
    }

    private function replaceEnabled(string $name): bool
    {
        return !empty($this->config['replace'][$name]);
    }

    private function replaceConfig(string $name): mixed
    {
        return $this->config['replace'][$name] ?? null;
    }

    private function isTextFile(string $path): bool
    {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        return in_array($extension, (array) ($this->config['textExtensions'] ?? []), true);
    }

    private function normalizeExcludePatterns(array $exclude): array
    {
        $patterns = [];
        foreach ($exclude as $pattern) {
            if (!is_string($pattern) || trim($pattern) === '') {
                continue;
            }

            $normalized = str_replace('\\', '/', trim($pattern));
            if (str_ends_with($normalized, '/')) {
                $patterns[] = rtrim($normalized, '/');
                $normalized .= '**';
            }

            $patterns[] = $normalized;
            if (strpbrk($normalized, '/') === false) {
                $patterns[] = '**/' . $normalized;
            }
        }

        return array_values(array_unique($patterns));
    }

    private function isExcluded(string $path, array $patterns): bool
    {
        $path = str_replace('\\', '/', $path);
        foreach ($patterns as $pattern) {
            $regex = strtr(preg_quote($pattern, '~'), [
                '\\*\\*/' => '(?:.*/)?',
                '\\*\\*' => '.*',
                '\\*' => '[^/]*',
                '\\?' => '[^/]',
            ]);
            if (preg_match('~^' . $regex . '$~i', $path) === 1) {
                return true;
            }
        }

        return false;
    }

    private function resolvePath(string $path, string $baseDir): string
    {
        return BuildSettings::resolvePath($path, $baseDir);
    }

    private function relativePath(string $root, string $path): string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $normalized = str_replace('\\', '/', $path);
        $prefix = substr($normalized, 0, strlen($root));

        return $this->isSamePath($prefix, $root) ? substr($normalized, strlen($root)) : $path;
    }

    private function normalizePath(string $path): string
    {
        return str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }

    private function isSamePath(string $left, string $right): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                if (!rmdir($item->getPathname())) {
                    throw new RuntimeException('Failed to remove directory: ' . $item->getPathname());
                }
            } elseif (!unlink($item->getPathname())) {
                throw new RuntimeException('Failed to remove file: ' . $item->getPathname());
            }
        }

        if (!rmdir($directory)) {
            throw new RuntimeException('Failed to remove directory: ' . $directory);
        }
    }

    private function writeFile(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Failed to write file: ' . $path);
        }
    }

    private function stringOption(array $options, string $name, string $default = ''): string
    {
        return trim((string) ($options[$name] ?? $default));
    }

    private function writeln(string $message): void
    {
        fwrite(STDOUT, $message . PHP_EOL);
    }
}





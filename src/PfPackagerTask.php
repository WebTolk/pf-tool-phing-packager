<?php

declare(strict_types=1);

require_once __DIR__ . '/Packager.php';

if (!class_exists('PfPackagerTaskBase', false)) {
    if (class_exists(\Phing\Task::class)) {
        class_alias(\Phing\Task::class, 'PfPackagerTaskBase');
    } elseif (class_exists(\Task::class)) {
        class_alias(\Task::class, 'PfPackagerTaskBase');
    }
}

if (!class_exists('PfPackagerBuildException', false)) {
    if (class_exists(\Phing\Exception\BuildException::class)) {
        class_alias(\Phing\Exception\BuildException::class, 'PfPackagerBuildException');
    } elseif (class_exists(\BuildException::class)) {
        class_alias(\BuildException::class, 'PfPackagerBuildException');
    }
}

class PfPackagerTask extends PfPackagerTaskBase
{
    protected ?string $action = null;
    protected ?string $config = null;
    protected ?string $root = null;
    protected ?string $workspace = null;
    protected ?string $version = null;
    protected ?string $date = null;

    public function setAction(string $action): void
    {
        $this->action = $action;
    }

    public function setConfig(string $config): void
    {
        $this->config = $config;
    }

    public function setRoot(string $root): void
    {
        $this->root = $root;
    }

    public function setWorkspace(string $workspace): void
    {
        $this->workspace = $workspace;
    }

    public function setVersion(string $version): void
    {
        $this->version = $version;
    }

    public function setDate(string $date): void
    {
        $this->date = $date;
    }

    public function main()
    {
        if (!$this->config) {
            throw new PfPackagerBuildException('Missing required -Dconfig path');
        }

        try {
            $options = array_filter(
                ['root' => $this->root, 'workspace' => $this->workspace, 'version' => $this->version, 'date' => $this->date],
                static fn ($value) => $value !== null && $value !== ''
            );

            \PhingPackager\Packager::fromConfig($this->config, $options, $this->getProjectBaseDir())->run((string) $this->action);
        } catch (\Throwable $exception) {
            throw new PfPackagerBuildException($exception->getMessage());
        }
    }

    protected function getProjectBaseDir(): string
    {
        $baseDir = null;
        if ($this->project !== null) {
            $baseDir = $this->project->getBasedir();
        }

        if (!is_string($baseDir) || trim($baseDir) === '') {
            $baseDir = getcwd();
        }

        $resolved = realpath($baseDir);

        return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $resolved !== false ? $resolved : $baseDir), DIRECTORY_SEPARATOR);
    }
}

<?php

declare(strict_types=1);

return static function (array $build): array {
    $site = rtrim($build['tokens']['__AUTHOR_URL__'] ?? '', '/');
    if ($site === '' || $build['version'] === null) {
        return [];
    }

    return ['__RELEASE_PAGE__' => $site . '/releases/' . rawurlencode($build['version'])];
};

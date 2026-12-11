<?php

declare(strict_types=1);

use Phing\Task;

final class ExampleProjectLabel extends Task
{
    public function main(): void
    {
        $this->getProject()->setNewProperty('project.label', 'native-php');
    }
}

<?php

declare(strict_types=1);

use Vherbaut\Deja\Tests\TestCase;

pest()->extend(TestCase::class)->in('Unit', 'Feature', 'Concurrency');

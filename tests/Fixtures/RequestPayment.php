<?php

declare(strict_types=1);

namespace Electron\Tests\Fixtures;

use Proton\Command\Command;

final readonly class RequestPayment implements Command
{
    public function __construct(
        public string $orderId,
        public int $amount,
    ) {}
}

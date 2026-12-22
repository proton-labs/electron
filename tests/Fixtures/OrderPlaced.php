<?php

declare(strict_types=1);

namespace Electron\Tests\Fixtures;

use Electron\Routing\CorrelateBy;
use Proton\Event\DomainEvent;

final readonly class OrderPlaced extends DomainEvent
{
    public function __construct(
        #[CorrelateBy]
        public string $orderId,
        public int $amount,
    ) {
        parent::__construct($orderId);
    }
}
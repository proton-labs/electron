<?php

declare(strict_types=1);

namespace Electron\Tests\Fixtures;

use Electron\Routing\CorrelateBy;
use Proton\Event\DomainEvent;

#[CorrelateBy('orderId')]
final readonly class ShipmentDispatched extends DomainEvent
{
    public function __construct(
        string $shipmentId,
        public string $orderId,
    ) {
        parent::__construct($shipmentId);
    }
}

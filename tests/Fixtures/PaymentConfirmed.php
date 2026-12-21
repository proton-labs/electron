<?php

declare(strict_types=1);

namespace Electron\Tests\Fixtures;

use Electron\Routing\CorrelateBy;
use Proton\Event\DomainEvent;

final readonly class PaymentConfirmed extends DomainEvent
{
    public function __construct(
        string $paymentId,
        private string $orderId,
    ) {
        parent::__construct($paymentId);
    }

    #[CorrelateBy]
    public function orderId(): string
    {
        return $this->orderId;
    }
}
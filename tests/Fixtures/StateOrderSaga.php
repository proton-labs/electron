<?php

declare(strict_types=1);

namespace Electron\Tests\Fixtures;

use Electron\Saga\AbstractStateSaga;

final class StateOrderSaga extends AbstractStateSaga
{
    private bool $paid = false;
    private bool $shipped = false;

    public function isPaid(): bool
    {
        return $this->paid;
    }

    public function isShipped(): bool
    {
        return $this->shipped;
    }

    protected function onOrderPlaced(OrderPlaced $event): void
    {
        $this->dispatch(new RequestPayment($event->orderId, $event->amount));
    }

    protected function onPaymentConfirmed(PaymentConfirmed $event): void
    {
        $this->paid = true;
        $this->dispatch(new ShipOrder($event->orderId()));
    }

    protected function onShipmentDispatched(ShipmentDispatched $event): void
    {
        $this->shipped = true;
        $this->complete();
    }
}

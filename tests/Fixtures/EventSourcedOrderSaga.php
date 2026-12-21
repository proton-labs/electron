<?php

declare(strict_types=1);

namespace Electron\Tests\Fixtures;

use Electron\Saga\AbstractEventSourcedSaga;

final class EventSourcedOrderSaga extends AbstractEventSourcedSaga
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
        $this->recordThat($event);
        $this->dispatch(new RequestPayment($event->orderId, $event->amount));
    }

    protected function onPaymentConfirmed(PaymentConfirmed $event): void
    {
        $this->recordThat($event);
        $this->dispatch(new ShipOrder($event->orderId()));
    }

    protected function onShipmentDispatched(ShipmentDispatched $event): void
    {
        $this->recordThat($event);
        $this->complete();
    }

    protected function applyOrderPlaced(OrderPlaced $event): void
    {
        // Zdarzenie inicjujące zapisane w historii
    }

    protected function applyPaymentConfirmed(PaymentConfirmed $event): void
    {
        $this->paid = true;
    }

    protected function applyShipmentDispatched(ShipmentDispatched $event): void
    {
        $this->shipped = true;
        $this->complete();
    }
}

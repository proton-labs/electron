<?php

declare(strict_types=1);

namespace Electron\Tests\Routing;

use Electron\Routing\CorrelateBy;
use Electron\Routing\CorrelationResolver;
use Electron\Tests\Fixtures\OrderPlaced;
use Electron\Tests\Fixtures\PaymentConfirmed;
use Electron\Tests\Fixtures\ShipmentDispatched;
use Electron\Tests\Fixtures\UncorrelatedEvent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Proton\Event\DomainEvent;
use \InvalidArgumentException;

final class CorrelationResolverTest extends TestCase
{
    private CorrelationResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new CorrelationResolver();
    }

    #[Test]
    public function resolves_id_from_property_attribute(): void
    {
        $event = new OrderPlaced('order-101', 2500);

        self::assertSame('order-101', $this->resolver->resolve($event));
    }

    #[Test]
    public function resolves_id_from_method_attribute(): void
    {
        $event = new PaymentConfirmed('pay-1', 'order-102');

        self::assertSame('order-102', $this->resolver->resolve($event));
    }

    #[Test]
    public function resolves_id_from_class_attribute(): void
    {
        $event = new ShipmentDispatched('ship-1', 'order-103');

        self::assertSame('order-103', $this->resolver->resolve($event));
    }

    #[Test]
    public function returns_null_when_event_has_no_correlation_attribute(): void
    {
        $event = new UncorrelatedEvent('evt-1');

        self::assertNull($this->resolver->resolve($event));
    }

    #[Test]
    public function throws_exception_when_correlation_value_is_empty(): void
    {
        $event = new OrderPlaced('', 100);

        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve($event);
    }

    #[Test]
    public function throws_exception_when_class_attribute_points_to_missing_target(): void
    {
        $event = new #[CorrelateBy('nonExistentField')] readonly class ('id-1') extends DomainEvent {
            public function __construct(string $id)
            {
                parent::__construct($id);
            }
        };

        $this->expectException(InvalidArgumentException::class);
        $this->resolver->resolve($event);
    }
}
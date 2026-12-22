<?php

declare(strict_types=1);

namespace Electron\Routing;

use \InvalidArgumentException;
use Proton\Event\DomainEvent;
use \ReflectionClass;
use \ReflectionException;
use \Stringable;

final readonly class CorrelationResolver
{
    public function resolve(DomainEvent $event): ?string
    {
        $reflection = new ReflectionClass($event);

        // 1. Atrybut #[CorrelateBy] na właściwości
        foreach ($reflection->getProperties() as $property) {
            if ($property->getAttributes(CorrelateBy::class) !== []) {
                return $this->normalizeCorrelationId($property->getValue($event), $event::class, $property->getName());
            }
        }

        // 2. Atrybut #[CorrelateBy] na metodzie
        foreach ($reflection->getMethods() as $method) {
            if ($method->getAttributes(CorrelateBy::class) !== []) {
                if ($method->getNumberOfRequiredParameters() > 0) {
                    throw new InvalidArgumentException(sprintf(
                        'Method "%s::%s()" marked with #[CorrelateBy] cannot require parameters.',
                        $event::class,
                        $method->getName(),
                    ));
                }

                return $this->normalizeCorrelationId($method->invoke($event), $event::class, $method->getName() . '()');
            }
        }

        // 3. Atrybut #[CorrelateBy('propertyOrMethod')] na klasie zdarzenia
        $classAttributes = $reflection->getAttributes(CorrelateBy::class);
        if ($classAttributes !== []) {
            /** @var CorrelateBy $attribute */
            $attribute = $classAttributes[0]->newInstance();
            $target = $attribute->propertyOrMethod;

            if ($target === null || $target === '') {
                throw new InvalidArgumentException(sprintf(
                    'Attribute #[CorrelateBy] on class "%s" requires a non-empty property or method name.',
                    $event::class,
                ));
            }

            return $this->resolveFromTarget($reflection, $event, $target);
        }

        return null;
    }

    /**
     * @param ReflectionClass<DomainEvent> $reflection
     */
    private function resolveFromTarget(ReflectionClass $reflection, DomainEvent $event, string $target): string
    {
        try {
            if ($reflection->hasProperty($target)) {
                $value = $reflection->getProperty($target)->getValue($event);

                return $this->normalizeCorrelationId($value, $event::class, $target);
            }

            if ($reflection->hasMethod($target)) {
                $method = $reflection->getMethod($target);
                if ($method->getNumberOfRequiredParameters() > 0) {
                    throw new InvalidArgumentException(sprintf(
                        'Method "%s::%s()" referenced by #[CorrelateBy] cannot require parameters.',
                        $event::class,
                        $target,
                    ));
                }

                return $this->normalizeCorrelationId($method->invoke($event), $event::class, $target . '()');
            }
        } catch (ReflectionException $e) {
            throw new InvalidArgumentException(sprintf(
                'Failed to resolve correlation target "%s" on "%s": %s',
                $target,
                $event::class,
                $e->getMessage(),
            ), 0, $e);
        }

        throw new InvalidArgumentException(sprintf(
            'Property or method "%s" referenced by #[CorrelateBy] does not exist on "%s".',
            $target,
            $event::class,
        ));
    }

    private function normalizeCorrelationId(mixed $value, string $eventClass, string $source): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif ($value instanceof Stringable) {
            $value = (string) $value;
        }

        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException(sprintf(
                'Correlation value resolved from "%s::%s" must be a non-empty string, int, or Stringable.',
                $eventClass,
                $source,
            ));
        }

        return $value;
    }
}


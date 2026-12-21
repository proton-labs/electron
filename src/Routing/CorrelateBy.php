<?php

declare(strict_types=1);

namespace Electron\Routing;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD | Attribute::TARGET_CLASS)]
final readonly class CorrelateBy
{
    public function __construct(
        public ?string $propertyOrMethod = null,
    ) {}
}
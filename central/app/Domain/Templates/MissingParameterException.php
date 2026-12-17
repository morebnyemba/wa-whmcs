<?php

namespace App\Domain\Templates;

use RuntimeException;

/** A template parameter has no mapping, or its payload field is empty (planner skip reason missing_param). */
class MissingParameterException extends RuntimeException
{
    public function __construct(
        public readonly string $component,
        public readonly string $key,
        public readonly ?string $path,
    ) {
        parent::__construct($path === null || $path === ''
            ? "Template parameter {$component} {{{$key}}} is not mapped to a payload field."
            : "Template parameter {$component} {{{$key}}} maps to \"{$path}\", which is empty in this event.");
    }
}

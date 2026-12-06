<?php

/**
 * @package ThemePlate
 */

namespace Tests;

use ReflectionMethod;
use ReflectionProperty;

trait MakesAccessible
{
    /**
     * PHP 8.1 lets reflection reach non-public members and 8.5 deprecates
     * setAccessible(), so only older versions need the call.
     *
     * @template T of ReflectionMethod|ReflectionProperty
     * @param T $reflector
     * @return T
     */
    protected function accessible($reflector)
    {
        if (PHP_VERSION_ID < 80100) {
            $reflector->setAccessible(true);
        }

        return $reflector;
    }
}

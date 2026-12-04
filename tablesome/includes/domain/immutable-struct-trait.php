<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!trait_exists('\Tablesome\Includes\Domain\Immutable_Struct_Trait')) {
    /**
     * Shared read-only property access and mutation guard for PHP 7.4 immutable value objects.
     */
    trait Immutable_Struct_Trait
    {
        /**
         * @param string $name
         * @return mixed
         */
        public function __get($name)
        {
            if (property_exists($this, $name)) {
                return $this->$name;
            }
            trigger_error(sprintf('Undefined property: %s::$%s', __CLASS__, (string) $name), E_USER_NOTICE);
            return null;
        }

        /**
         * @param string $name
         * @return bool
         */
        public function __isset($name)
        {
            return property_exists($this, $name) && isset($this->$name);
        }

        /**
         * @param string $name
         * @param mixed  $value
         * @return void
         */
        public function __set($name, $value)
        {
            throw new \LogicException(sprintf('%s is immutable and cannot modify property "%s".', __CLASS__, (string) $name));
        }
    }
}

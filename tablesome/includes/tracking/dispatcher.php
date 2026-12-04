<?php

namespace Tablesome\Includes\Tracking;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

if (!class_exists('\Tablesome\Includes\Tracking\Dispatcher')) {
    /**
     * Legacy Amplitude dispatcher kept as a backward-compatible no-op.
     * Amplitude telemetry is sunset; zero HTTP requests may be sent to Amplitude.
     */
    class Dispatcher
    {
        public $errors = array();
        public $data = array();

        public $api_url = 'https://api2.amplitude.com/2/httpapi';

        protected $api_key = '';

        public function __construct($data = array())
        {
            $this->data = is_array($data) ? $data : array();
        }

        protected function get_headers()
        {
            return array(
                'Content-Type: application/json',
                'Accept: */*',
            );
        }

        /**
         * Amplitude sunset: intentionally performs zero HTTP requests.
         *
         * @return false
         */
        public function send()
        {
            return false;
        }
    }
}

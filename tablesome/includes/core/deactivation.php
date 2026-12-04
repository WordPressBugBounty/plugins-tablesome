<?php

namespace Tablesome\Includes\Core;

if (!defined('ABSPATH')) {
    exit;
} // Exit if accessed directly

if (!class_exists('\Tablesome\Includes\Core\Deactivation')) {
    class Deactivation
    {
        public function init()
        {
            $this->clear_cron_event();

            $this->track_data();
        }

        public function clear_cron_event()
        {
            /** Clear the legacy cron event */
            $scheduler = new \Tablesome\Includes\Cron();
            $scheduler->action('clear');
        }

        /**
         * Dispatch rich schema v2 deactivation event to Mixpanel only (zero Amplitude calls).
         *
         * @param array<string, mixed> $context
         * @return bool
         */
        public function track_data(array $context = array())
        {
            $controller = new \Tablesome\Includes\Tracking\Controller();
            return (bool) $controller->track_deactivate(array(), $context);
        }
    }
}

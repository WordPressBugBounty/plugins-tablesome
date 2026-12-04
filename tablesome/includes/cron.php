<?php

namespace Tablesome\Includes;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

if (!class_exists('\Tablesome\Includes\Cron')) {
    class Cron
    {
        public $fs_utils;

        /** Legacy Tablesome Amplitude cron hook name (sunset; cleared only, never scheduled). */
        public $cron_action_hook = 'tablesome/send_data_to_amplitude';
        public $cron_processed_option_name = 'tablesome_cron_processed';

        public function __construct()
        {
            $this->fs_utils = new \Tablesome\Includes\Freemius_Utils();
        }

        public function event_setup()
        {
            $this->clear();
        }

        public function set_intervals($schedules)
        {
            $schedules['tablesome_data_interval'] = array(
                'interval' => 7 * 24 * 60 * 60,
                'display' => __('Every Week', 'tablesome'),
            );
            $schedules['tablesome_data_test_interval'] = array(
                'interval' => 300,
                'display' => __('Every 5 min', 'tablesome'),
            );
            $schedules['every_min'] = array(
                'interval' => 18000,
                'display' => __('Every 60 Seconds', 'tablsome'),
            );
            $schedules['biweekly'] = array(
                'interval' => 7 * 24 * 60 * 60 * 2,
                'display' => __('Bi-Weekly', 'tablsome'),
            );
            return $schedules;
        }

        /**
         * Amplitude cron is sunset; keep method as safe no-op.
         *
         * @param array<string, mixed> $args
         * @return false
         */
        public function run(array $args = array())
        {
            return false;
        }

        public function cron_processed()
        {
            update_option($this->cron_processed_option_name, 1);
        }

        public function clear()
        {
            wp_clear_scheduled_hook($this->cron_action_hook);
        }

        public function start(array $args = array())
        {
            $this->clear();
        }

        public function action($type, array $args = array())
        {
            if ($type == 'clear' || $type == 'start') {
                $this->clear();
            }
        }
    }
}

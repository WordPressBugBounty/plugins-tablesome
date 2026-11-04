<?php

namespace Pauple\Pluginator\Component;

if (!interface_exists('\Pauple\Pluginator\Component\View_Interface', false)) {

    interface View_Interface
    {
        public function get_html($args);
    }
}
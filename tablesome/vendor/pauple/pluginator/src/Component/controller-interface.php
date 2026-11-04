<?php

namespace Pauple\Pluginator\Component;

if (!interface_exists('\Pauple\Pluginator\Component\Controller_Interface', false)) {

    interface Controller_Interface
    { 
        public function get_view($args);
    }
}
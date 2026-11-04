<?php

namespace Pauple\Pluginator\Component;

if (!interface_exists('\Pauple\Pluginator\Component\Model_Interface', false)) {

    interface Model_Interface
    {
        
        public function get_viewProps($args);
        public function get_viewProps_fallback();
    }
}
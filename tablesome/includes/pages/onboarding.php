<?php

namespace Tablesome\Includes\Pages;

if (!class_exists('\Tablesome\Includes\Pages\Onboarding')) {
    class Onboarding
    {
        public function render()
        {
            if (!current_user_can('manage_options')) {
                return;
            }
            echo '<div id="tablesome-onboarding-page"></div>';
        }
    }
}

<?php

namespace Tablesome\Components\CellTypes;

if (!class_exists('\Tablesome\Components\CellTypes\Email')) {
    class Email
    {
        public function __construct()
        {
            add_filter("tablesome_get_cell_data", [$this, 'get_email_data']);
        }

        public function get_email_data($cell)
        {
            if ($cell['type'] !== 'email') {
                return $cell;
            }

            $value = is_string($cell['value'] ?? null) ? $cell['value'] : '';
            $email = trim($value);
            $cell['html'] = esc_html($value);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) && sanitize_email($email) === $email) {
                [$local, $domain] = explode('@', $email, 2);
                $address = rawurlencode($local) . '@' . rawurlencode($domain);
                $cell['html'] = '<a href="' . esc_url('mailto:' . $address . '?subject=Feedback&body=Message') . '">' . $cell['html'] . '</a>';
            }

            return $cell;
        }
    } // END CLASS
}

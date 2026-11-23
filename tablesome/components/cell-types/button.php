<?php

namespace Tablesome\Components\CellTypes;

if (!class_exists('\Tablesome\Components\CellTypes\Button')) {
    class Button
    {
        public function __construct()
        {
            add_filter("tablesome_get_cell_data", [$this, 'get_button_data']);
        }

        public function get_button_data($cell)
        {
            if ($cell['type'] !== 'button') {
                return $cell;
            }

            $value = is_string($cell['value'] ?? null) ? $cell['value'] : '';
            $label = $cell['linkText'] ?? '';
            $link = tablesome_get_link_cell_href($value);
            $link_text = esc_html(url_shorten(is_string($label) && $label !== '' ? $label : $value, 40));

            $cell['html'] = $link === '' ? $link_text
                : '<a class="tablesome__button" href="' . $link . '" target="_blank" rel="noopener">' . $this->get_button($link_text) . '</a>';

            return $cell;
        }

        public function get_button($link_text)
        {
            return '<button type="submit" class="button">' . $link_text . '</button>';
        }
    } // END CLASS
}

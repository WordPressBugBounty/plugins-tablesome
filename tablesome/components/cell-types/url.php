<?php

namespace Tablesome\Components\CellTypes;

if (!class_exists('\Tablesome\Components\CellTypes\URL')) {
    class URL
    {
        public function __construct()
        {

            add_filter("tablesome_get_cell_data", [$this, 'get_url_data']);
        }

        public function get_url_data($cell)
        {
            if ($cell['type'] !== 'url') {
                return $cell;
            }

            $value = is_string($cell['value'] ?? null) ? $cell['value'] : '';
            $label = $cell['linkText'] ?? '';
            $link = tablesome_get_link_cell_href($value);
            $link_text = esc_html(url_shorten(is_string($label) && $label !== '' ? $label : $value, 40));

            $cell['html'] = $link === '' ? $link_text
                : '<a class="tablesome__url" href="' . $link . '" target="_blank" rel="noopener">' . $link_text . '</a>';

            return $cell;
        }
    } // END CLASS
}

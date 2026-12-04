<?php

namespace Tablesome\Includes\Domain;

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('\Tablesome\Includes\Domain\Form_Ref')) {
    /**
     * Immutable reference to an external WordPress form across supported builders.
     *
     * @property-read string $integration
     * @property-read string $form_id
     * @property-read string $title
     * @property-read string $integration_label
     */
    class Form_Ref
    {
        use Immutable_Struct_Trait;

        const INTEGRATION_LABELS = array(
            'cf7' => 'Contact Form 7',
            'wpforms' => 'WPForms',
            'elementor' => 'Elementor',
            'fluent' => 'Fluent Forms',
            'forminator' => 'Forminator',
            'gravity' => 'Gravity Forms',
        );

        /** @var string */
        private $integration;

        /** @var string */
        private $form_id;

        /** @var string */
        private $title;

        /** @var string */
        private $integration_label;

        /**
         * @param string     $integration
         * @param int|string $form_id
         * @param string     $title
         * @param string     $integration_label
         */
        public function __construct($integration, $form_id, $title = '', $integration_label = '')
        {
            $normalized_integration = is_scalar($integration) ? strtolower(self::utf8_trim((string) $integration)) : '';
            $normalized_form_id = is_scalar($form_id) ? self::utf8_trim((string) $form_id) : '';

            $resolved_label = is_scalar($integration_label) ? self::utf8_trim((string) $integration_label) : '';
            if ($resolved_label === '') {
                $resolved_label = self::integration_label_for($normalized_integration);
            }

            $trimmed_title = is_scalar($title) ? self::utf8_trim((string) $title) : '';
            if ($trimmed_title === '') {
                $trimmed_title = sprintf('%s Form #%s', $resolved_label, $normalized_form_id);
            }

            $this->integration = $normalized_integration;
            $this->form_id = $normalized_form_id;
            $this->title = $trimmed_title;
            $this->integration_label = $resolved_label;
        }

        /**
         * Build a Form_Ref from an associative array.
         *
         * @param array<string, mixed> $data
         * @return self
         */
        public static function from_array(array $data)
        {
            $integration = isset($data['integration']) ? $data['integration'] : '';
            $form_id = isset($data['form_id']) ? $data['form_id'] : '';
            $title = isset($data['title']) ? $data['title'] : '';
            $label = isset($data['integration_label']) ? $data['integration_label'] : '';

            return new self(
                is_scalar($integration) && !is_bool($integration) ? (string) $integration : '',
                is_scalar($form_id) && !is_bool($form_id) ? $form_id : '',
                is_scalar($title) && !is_bool($title) ? (string) $title : '',
                is_scalar($label) && !is_bool($label) ? (string) $label : ''
            );
        }

        /**
         * Resolve the human-readable label for a form builder integration slug.
         *
         * @param string $integration
         * @return string
         */
        public static function integration_label_for($integration)
        {
            $slug = is_scalar($integration) ? strtolower(self::utf8_trim((string) $integration)) : '';
            if (isset(self::INTEGRATION_LABELS[$slug])) {
                return self::INTEGRATION_LABELS[$slug];
            }
            if ($slug === '') {
                return 'Form';
            }

            return ucwords(str_replace(array('-', '_'), ' ', $slug));
        }

        /**
         * @return string
         */
        public function get_integration()
        {
            return $this->integration;
        }

        /**
         * @return string
         */
        public function get_form_id()
        {
            return $this->form_id;
        }

        /**
         * @return string
         */
        public function get_title()
        {
            return $this->title;
        }

        /**
         * @return string
         */
        public function get_integration_label()
        {
            return $this->integration_label;
        }

        /**
         * Canonical composite identifier (integration:form_id).
         *
         * @return string
         */
        public function key()
        {
            return $this->integration . ':' . $this->form_id;
        }

        /**
         * Strict identity equality across integration and string form_id.
         *
         * @param Form_Ref $other
         * @return bool
         */
        public function equals(Form_Ref $other)
        {
            return $this->integration === $other->integration && $this->form_id === $other->form_id;
        }

        /**
         * @return array<string, string>
         */
        public function to_array()
        {
            return array(
                'integration' => $this->integration,
                'form_id' => $this->form_id,
                'title' => $this->title,
                'integration_label' => $this->integration_label,
            );
        }

        /**
         * Trim ASCII and Unicode whitespace from string edges while preserving internal UTF-8/quotes.
         *
         * @param string $value
         * @return string
         */
        private static function utf8_trim($value)
        {
            $str = (string) $value;
            $trimmed = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $str);
            return $trimmed === null ? trim($str) : $trimmed;
        }
    }
}

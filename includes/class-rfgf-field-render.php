<?php
/**
 * Frontend field rendering. Readonly enforcement.
 *
 * @package Read_Only_For_GravityForms
 * @since   1.1.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies readonly/disabled attributes to supported field types on the frontend.
 */
class RFGF_Field_Render {

	/**
	 * Supported field types for read-only.
	 *
	 * @var array
	 */
	private $supported_field_types = array(
		'text',
		'textarea',
		'select',
		'checkbox',
		'radio',
		'number',
		'email',
		'website',
		'date',
		'time',
		'phone',
		'address',
		'name',
		'list',
		'multiselect',
		'password',
	);

	/**
	 * Constructor. Hooks into Gravity Forms.
	 *
	 * @return void
	 */
	public function __construct() {
		add_filter( 'gform_field_content', array( $this, 'enforce_readonly' ), 10, 5 );
	}

	/**
	 * Add readonly/disabled attributes and class to the first input/select/textarea in the field content.
	 *
	 * @param string $content  The field content HTML.
	 * @param object $field    The field object.
	 * @param mixed  $value    The field value (unused, required by GF hook signature).
	 * @param int    $lead_id  The entry ID (unused, required by GF hook signature).
	 * @param int    $form_id  The form ID.
	 *
	 * @return string Modified content.
	 */
	public function enforce_readonly( $content, $field, $value, $lead_id, $form_id ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! $this->is_lockable( $field ) ) {
			return $content;
		}

		// Admins must be able to correct a saved value.
		if ( $field->is_entry_detail() ) {
			return $content;
		}

		$content = $this->remove_field_controls( $content );

		// Add readonly/disabled and class to the input/select/textarea in the field content.
		$content = $this->process_input_types( $content );
		$content = $this->process_textarea( $content );
		$content = $this->process_select( $content );
		$content = $this->process_checkbox_radio( $content );

		return $content . RFGF_Value_Lock::token_input( $form_id, $field->id, $this->hidden_pairs( $content, $field->id ) );
	}

	/**
	 * Whether the read-only setting applies to a field.
	 *
	 * @param object $field The field object.
	 *
	 * @return bool
	 */
	public function is_lockable( $field ) {
		return rgar( $field, 'gf_readonly_enable' ) && in_array( $field->type, $this->supported_field_types, true );
	}

	/**
	 * Collect what the hidden inputs of a locked field will submit.
	 *
	 * @param string $content  The locked field content.
	 * @param int    $field_id Field ID.
	 *
	 * @return array List of input name and value pairs.
	 */
	private function hidden_pairs( $content, $field_id ) {
		preg_match_all( '/<input\b[^>]*>/i', $content, $inputs );

		$pairs = array();
		foreach ( $inputs[0] as $input ) {
			$name = (string) $this->attribute_value( $input, 'name' );

			if ( 'hidden' !== $this->attribute_value( $input, 'type' ) || ! preg_match( '/^input_' . (int) $field_id . '([._]\d+|_other)?(\[\])?$/', $name ) ) {
				continue;
			}

			$pairs[] = array( $name, html_entity_decode( (string) $this->attribute_value( $input, 'value' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		return $pairs;
	}

	/**
	 * Remove the controls that would still change a locked field: the date picker (its init
	 * classes and toggle button) and the List field's add/remove row buttons.
	 *
	 * @param string $content The field content.
	 *
	 * @return string Modified content.
	 */
	private function remove_field_controls( $content ) {
		$content = preg_replace(
			'/<(a|button)\b[^>]*class=["\'][^"\']*\b(?:add_list_item|delete_list_item|gform-datepicker-toggle)(?![\w-])[^>]*>.*?<\/\1>/is',
			'',
			$content
		);

		// Gravity Forms and jQuery UI attach a calendar to these classes.
		return preg_replace_callback(
			'/\bclass=(["\'])([^"\']*\bdatepicker\b[^"\']*)\1/i',
			function ( $matches ) {
				$classes = preg_split( '/\s+/', $matches[2], -1, PREG_SPLIT_NO_EMPTY );

				return 'class=' . $matches[1] . implode( ' ', array_diff( $classes, array( 'datepicker', 'gform-datepicker' ) ) ) . $matches[1];
			},
			$content
		);
	}

	/**
	 * Process text, email, url, number, tel, date, time, password inputs.
	 *
	 * @param string $content The field content.
	 *
	 * @return string Modified content.
	 */
	private function process_input_types( $content ) {
		return preg_replace_callback(
			'/(<input[^>]*type=["\']?(text|email|url|number|tel|date|time|password)[^>]*>)/i',
			array( $this, 'modify_input_markup' ),
			$content
		);
	}

	/**
	 * Process textarea elements.
	 *
	 * @param string $content The field content.
	 *
	 * @return string Modified content.
	 */
	private function process_textarea( $content ) {
		return preg_replace_callback(
			'/(<textarea\b[^>]*>)(.*?)(<\/textarea>)/is',
			array( $this, 'modify_textarea_markup' ),
			$content
		);
	}

	/**
	 * Process select elements.
	 *
	 * @param string $content The field content.
	 *
	 * @return string Modified content.
	 */
	private function process_select( $content ) {
		return preg_replace_callback(
			'/(<select\b[^>]*>)(.*?)(<\/select>)/is',
			array( $this, 'modify_select_markup' ),
			$content
		);
	}

	/**
	 * Process checkbox and radio inputs.
	 *
	 * @param string $content The field content.
	 *
	 * @return string Modified content.
	 */
	private function process_checkbox_radio( $content ) {
		return preg_replace_callback(
			'/(<input[^>]*type=["\']?(checkbox|radio)[^>]*>)/i',
			array( $this, 'modify_checkbox_radio_markup' ),
			$content
		);
	}

	/**
	 * Modify an input element to add class, readonly, and disabled attributes.
	 *
	 * @param array $matches Regex match.
	 *
	 * @return string Modified input markup, followed by a hidden copy of its value when disabled here.
	 */
	private function modify_input_markup( $matches ) {
		$input = $matches[1];

		$input = $this->add_class( $input, 'input' );

		if ( ! $this->has_attribute( $input, 'readonly' ) ) {
			$input = str_replace( '<input', '<input readonly', $input );
		}

		if ( ! $this->has_attribute( $input, 'disabled' ) ) {
			$input = str_replace( '<input', '<input disabled', $input );
		} elseif ( '_other' !== substr( (string) $this->attribute_value( $input, 'name' ), -6 ) ) {
			// Gravity Forms renders the "Other" text box disabled, but its value still has to be sent.
			return $input;
		}

		return $input . $this->hidden_input( $input, (string) $this->attribute_value( $input, 'value' ) );
	}

	/**
	 * Modify a textarea element to add class, readonly, and disabled attributes.
	 *
	 * @param array $matches Regex match: opening tag, content, closing tag.
	 *
	 * @return string Modified textarea markup, followed by a hidden copy of its value when disabled here.
	 */
	private function modify_textarea_markup( $matches ) {
		$input = $matches[1];

		$input = $this->add_class( $input, 'textarea' );

		if ( ! $this->has_attribute( $input, 'readonly' ) ) {
			$input = str_replace( '<textarea', '<textarea readonly', $input );
		}

		if ( $this->has_attribute( $input, 'disabled' ) ) {
			return $input . $matches[2] . $matches[3];
		}

		$input = str_replace( '<textarea', '<textarea disabled', $input );

		return $input . $matches[2] . $matches[3] . $this->hidden_input( $input, $matches[2] );
	}

	/**
	 * Modify a select element to add class and disabled attribute.
	 *
	 * @param array $matches Regex match: opening tag, options, closing tag.
	 *
	 * @return string Modified select markup, followed by hidden copies of its selected values when disabled here.
	 */
	private function modify_select_markup( $matches ) {
		$input = $matches[1];

		$input = $this->add_class( $input, 'select' );

		if ( $this->has_attribute( $input, 'disabled' ) ) {
			return $input . $matches[2] . $matches[3];
		}

		$input = str_replace( '<select', '<select disabled', $input );

		preg_match_all( '/<option\b([^>]*)>(.*?)<\/option>/is', $matches[2], $options, PREG_SET_ORDER );

		$enabled  = array();
		$selected = array();
		foreach ( $options as $option ) {
			if ( $this->has_attribute( '<option' . $option[1] . '>', 'disabled' ) ) {
				continue;
			}

			$enabled[] = $option;

			if ( $this->has_attribute( '<option' . $option[1] . '>', 'selected' ) ) {
				$selected[] = $option;
			}
		}

		// Browsers submit the first enabled option of a single select when none is marked selected.
		if ( ! $selected && $enabled && ! $this->has_attribute( $input, 'multiple' ) ) {
			$selected[] = $enabled[0];
		}

		$hidden = '';
		foreach ( $selected as $option ) {
			$value = $this->attribute_value( '<option' . $option[1] . '>', 'value' );

			$hidden .= $this->hidden_input( $input, null === $value ? trim( $option[2] ) : $value );
		}

		return $input . $matches[2] . $matches[3] . $hidden;
	}

	/**
	 * Modify a checkbox/radio input to add class and disabled attribute.
	 *
	 * @param array $matches Regex match.
	 *
	 * @return string Modified input markup, followed by a hidden copy of its value when checked and disabled here.
	 */
	private function modify_checkbox_radio_markup( $matches ) {
		$input = $matches[1];

		$input = $this->add_class( $input, 'input' );

		if ( $this->has_attribute( $input, 'disabled' ) ) {
			return $input;
		}

		$input = str_replace( '<input', '<input disabled', $input );

		if ( ! $this->has_attribute( $input, 'checked' ) ) {
			return $input;
		}

		return $input . $this->hidden_input( $input, (string) $this->attribute_value( $input, 'value' ) );
	}

	/**
	 * Build a hidden input carrying a locked element's value. Browsers never submit disabled
	 * controls, so without this copy the read-only value would be lost from the entry.
	 *
	 * @param string $tag   The locked element's opening tag HTML.
	 * @param string $value The value to submit, as found in the markup.
	 *
	 * @return string Hidden input HTML, or empty string when the element has no name.
	 */
	private function hidden_input( $tag, $value ) {
		$name = $this->attribute_value( $tag, 'name' );

		if ( null === $name ) {
			return '';
		}

		return '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}

	/**
	 * Read a quoted attribute value from an element tag.
	 *
	 * @param string $tag       The element opening tag HTML.
	 * @param string $attribute The attribute name.
	 *
	 * @return string|null The raw (still HTML-escaped) value, or null when the attribute is missing.
	 */
	private function attribute_value( $tag, $attribute ) {
		if ( ! preg_match( '/\s' . preg_quote( $attribute, '/' ) . '=(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $match ) ) {
			return null;
		}

		return isset( $match[2] ) ? $match[2] : $match[1];
	}

	/**
	 * Whether an element tag has the given boolean attribute. Quoted attribute values are
	 * ignored so a class such as gf_readonly or a placeholder mentioning "disabled" does not count.
	 *
	 * @param string $tag       The element opening tag HTML.
	 * @param string $attribute The attribute name.
	 *
	 * @return bool
	 */
	private function has_attribute( $tag, $attribute ) {
		$tag = preg_replace( '/"[^"]*"|\'[^\']*\'/', '', $tag );

		return 1 === preg_match( '/\s' . preg_quote( $attribute, '/' ) . '(?=[\s=\/>])/i', $tag );
	}

	/**
	 * Add the gf_readonly class to an element.
	 *
	 * @param string $input The element HTML.
	 * @param string $tag   The tag type (unused, kept for signature consistency).
	 *
	 * @return string Modified element with class added.
	 */
	private function add_class( $input, $tag ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$class_count = 0;

		$input = preg_replace(
			'/class=["\']([^"\']*)["\']/',
			'class="$1 gf_readonly"',
			$input,
			1,
			$class_count
		);

		if ( ! $class_count ) {
			$input = preg_replace( '/(<(input|textarea|select))/', '$1 class="gf_readonly"', $input, 1 );
		}

		return $input;
	}
}

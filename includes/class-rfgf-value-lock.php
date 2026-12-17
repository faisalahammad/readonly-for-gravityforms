<?php
/**
 * Server-side check of read-only values.
 *
 * The rendered values of a read-only field are signed into a hidden input. On submission
 * they replace whatever the browser posted for that field.
 *
 * @package Read_Only_For_GravityForms
 * @since   1.2.0
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Gravity Forms handles the nonce of its own submissions, and posted tokens are trusted only after the signature check.
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

/**
 * Makes the server ignore changed values of read-only fields.
 */
class RFGF_Value_Lock {

	/**
	 * POST key holding the signed values, indexed by field ID.
	 *
	 * @var string
	 */
	const TOKEN_KEY = 'rfgf_lock';

	/**
	 * Fields of the current request whose signature could not be verified.
	 *
	 * @var array
	 */
	private static $rejected = array();

	/**
	 * Renderer, which knows the fields that are locked.
	 *
	 * @var RFGF_Field_Render
	 */
	private $render;

	/**
	 * Constructor. Hooks into Gravity Forms.
	 *
	 * @param RFGF_Field_Render $render Field renderer.
	 *
	 * @return void
	 */
	public function __construct( $render ) {
		$this->render   = $render;
		self::$rejected = array();

		add_filter( 'gform_pre_process', array( $this, 'restore_values' ) );
		add_filter( 'gform_field_validation', array( $this, 'validate_field' ), 10, 4 );
	}

	/**
	 * Build the hidden input carrying a field's signed values.
	 *
	 * A field that failed the check gets no new signature, otherwise sending the form a
	 * second time would pass with the changed value.
	 *
	 * @param int   $form_id  Form ID.
	 * @param int   $field_id Field ID.
	 * @param array $pairs    List of input name and value pairs.
	 *
	 * @return string Hidden input HTML, or empty string for a rejected field.
	 */
	public static function token_input( $form_id, $field_id, $pairs ) {
		if ( isset( self::$rejected[ $form_id ][ $field_id ] ) ) {
			return '';
		}

		$payload = base64_encode( wp_json_encode( $pairs ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		return '<input type="hidden" name="' . self::TOKEN_KEY . '[' . (int) $field_id . ']" value="' . esc_attr( $payload . '.' . self::sign( $form_id, $field_id, $payload ) ) . '">';
	}

	/**
	 * Replace the posted values of read-only fields with the signed ones.
	 *
	 * Only web form submissions are checked: API calls run from code that never renders
	 * the form, so they carry no signature.
	 *
	 * @param array $form The form being submitted.
	 *
	 * @return array Unchanged form.
	 */
	public function restore_values( $form ) {
		if ( 1 !== (int) GFFormDisplay::$submission_initiated_by ) {
			return $form;
		}

		foreach ( $form['fields'] as $field ) {
			if ( ! $this->is_checked( $field, $form ) ) {
				continue;
			}

			// Admin-only fields are never rendered, so a browser has nothing to send for them.
			$pairs = 'administrative' === $field->visibility ? array() : $this->posted_pairs( $form['id'], $field->id );

			foreach ( array_keys( $_POST ) as $key ) {
				if ( preg_match( '/^input_' . (int) $field->id . '(_\d+|_other)?$/', $key ) ) {
					unset( $_POST[ $key ] );
				}
			}

			if ( null === $pairs ) {
				self::$rejected[ $form['id'] ][ $field->id ] = true;
				continue;
			}

			foreach ( $pairs as list( $name, $value ) ) {
				$key = str_replace( '.', '_', $name );
				// Browsers send every line break as CRLF.
				$value = preg_replace( '/\r\n|\r|\n/', "\r\n", $value );

				if ( '[]' === substr( $key, -2 ) ) {
					$_POST[ substr( $key, 0, -2 ) ][] = wp_slash( $value );
				} else {
					$_POST[ $key ] = wp_slash( $value );
				}
			}
		}

		return $form;
	}

	/**
	 * Fail validation for a field whose signature could not be verified.
	 *
	 * @param array  $result Validation result.
	 * @param mixed  $value  Field value (unused, required by GF hook signature).
	 * @param array  $form   The form.
	 * @param object $field  The field.
	 *
	 * @return array
	 */
	public function validate_field( $result, $value, $form, $field ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		if ( isset( self::$rejected[ $form['id'] ][ $field->id ] ) ) {
			$result['is_valid'] = false;
			$result['message']  = __( 'This read-only value could not be verified. Please reload the page and try again.', 'readonly-for-gravityforms' );
		}

		return $result;
	}

	/**
	 * Whether the posted value of a field must be checked.
	 *
	 * @param object $field The field.
	 * @param array  $form  The form.
	 *
	 * @return bool
	 */
	private function is_checked( $field, $form ) {
		// Calculations are computed again by Gravity Forms.
		if ( ! $this->render->is_lockable( $field ) || $field->enableCalculation ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			return false;
		}

		/**
		 * Filters whether the server restores the rendered value of a read-only field.
		 *
		 * Return false for fields whose value is set by JavaScript in the browser.
		 *
		 * @param bool   $verify Whether to check the value.
		 * @param object $field  The field.
		 * @param array  $form   The form.
		 */
		return (bool) apply_filters( 'readonly_for_gravityforms_verify_value', true, $field, $form );
	}

	/**
	 * Read and verify the signed values of a field from the request.
	 *
	 * @param int $form_id  Form ID.
	 * @param int $field_id Field ID.
	 *
	 * @return array|null Name and value pairs, or null when missing or not signed by this site.
	 */
	private function posted_pairs( $form_id, $field_id ) {
		$token = isset( $_POST[ self::TOKEN_KEY ][ $field_id ] ) ? wp_unslash( $_POST[ self::TOKEN_KEY ][ $field_id ] ) : null;

		if ( ! is_string( $token ) || false === strpos( $token, '.' ) ) {
			return null;
		}

		list( $payload, $signature ) = explode( '.', $token, 2 );

		if ( ! hash_equals( self::sign( $form_id, $field_id, $payload ), $signature ) ) {
			return null;
		}

		return json_decode( base64_decode( $payload ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	/**
	 * Sign a payload for one field of one form.
	 *
	 * @param int    $form_id  Form ID.
	 * @param int    $field_id Field ID.
	 * @param string $payload  Encoded values.
	 *
	 * @return string
	 */
	private static function sign( $form_id, $field_id, $payload ) {
		return wp_hash( self::TOKEN_KEY . '|' . (int) $form_id . '|' . (int) $field_id . '|' . $payload );
	}
}

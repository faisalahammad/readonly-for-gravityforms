<?php
/**
 * Tests for RFGF_Value_Lock.
 *
 * @package Read_Only_For_GravityForms
 */

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

// The tests build the request themselves.
// phpcs:disable WordPress.Security.NonceVerification.Missing

/**
 * Server-side value check tests.
 */
class Test_RFGF_Value_Lock extends TestCase {

	/**
	 * Renderer.
	 *
	 * @var RFGF_Field_Render
	 */
	private $render;

	/**
	 * Instance under test.
	 *
	 * @var RFGF_Value_Lock
	 */
	private $lock;

	/**
	 * Set up.
	 *
	 * @return void
	 */
	protected function set_up() {
		parent::set_up();
		$this->render                           = new RFGF_Field_Render();
		$this->lock                             = new RFGF_Value_Lock( $this->render );
		$_POST                                  = array();
		$GLOBALS['rfgf_filters']                = array();
		GFFormDisplay::$submission_initiated_by = 1;
	}

	/**
	 * Render a field and return what a browser would post.
	 *
	 * @param string          $html    Field HTML.
	 * @param RFGF_Test_Field $field   Field.
	 * @param int             $form_id Form ID.
	 *
	 * @return array
	 */
	private function browser_post( $html, $field, $form_id = 1 ) {
		$out  = $this->render->enforce_readonly( $html, $field, '', 0, $form_id );
		$post = array();

		preg_match_all( '/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $out, $inputs, PREG_SET_ORDER );
		foreach ( $inputs as $input ) {
			$name  = str_replace( '.', '_', $input[1] );
			$value = addslashes( html_entity_decode( $input[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

			if ( preg_match( '/^rfgf_lock\[(\d+)\]$/', $name, $match ) ) {
				$post['rfgf_lock'][ $match[1] ] = $value;
			} elseif ( '[]' === substr( $name, -2 ) ) {
				$post[ substr( $name, 0, -2 ) ][] = $value;
			} else {
				$post[ $name ] = $value;
			}
		}

		return $post;
	}

	/**
	 * Run the submission filter.
	 *
	 * @param RFGF_Test_Field $field   Field.
	 * @param int             $form_id Form ID.
	 *
	 * @return void
	 */
	private function submit( $field, $form_id = 1 ) {
		$this->lock->restore_values(
			array(
				'id'     => $form_id,
				'fields' => array( $field ),
			)
		);
	}

	/**
	 * Validation result for the field.
	 *
	 * @param RFGF_Test_Field $field Field.
	 *
	 * @return bool
	 */
	private function is_valid( $field ) {
		$result = $this->lock->validate_field(
			array(
				'is_valid' => true,
				'message'  => '',
			),
			'',
			array( 'id' => 1 ),
			$field
		);

		return $result['is_valid'];
	}

	/**
	 * A changed value is replaced with the rendered one.
	 *
	 * @return void
	 */
	public function test_changed_value_is_restored() {
		$field            = new RFGF_Test_Field( 'text' );
		$_POST            = $this->browser_post( "<input name='input_1' type='text' value='Tom &amp; \"Jerry\"'>", $field );
		$_POST['input_1'] = 'hacked';
		$this->submit( $field );

		$this->assertSame( addslashes( 'Tom & "Jerry"' ), $_POST['input_1'] );
		$this->assertTrue( $this->is_valid( $field ) );
	}

	/**
	 * Added checkbox choices and extra list rows are dropped.
	 *
	 * @return void
	 */
	public function test_added_values_are_dropped() {
		$field              = new RFGF_Test_Field( 'checkbox' );
		$_POST              = $this->browser_post( "<input name='input_1.1' type='checkbox' value='One' checked='checked'><input name='input_1.2' type='checkbox' value='Two'>", $field );
		$_POST['input_1_2'] = 'Two';
		$_POST['input_10']  = 'other field';
		$this->submit( $field );

		$this->assertSame( 'One', $_POST['input_1_1'] );
		$this->assertArrayNotHasKey( 'input_1_2', $_POST );
		$this->assertSame( 'other field', $_POST['input_10'] );

		$field              = new RFGF_Test_Field( 'list' );
		$_POST              = $this->browser_post( "<input type='text' name='input_1[]' value='a'><input type='text' name='input_1[]' value='b'>", $field );
		$_POST['input_1'][] = 'c';
		$this->submit( $field );

		$this->assertSame( array( 'a', 'b' ), $_POST['input_1'] );
	}

	/**
	 * The text of a radio "Other" choice is signed and restored like the choice itself.
	 *
	 * @return void
	 */
	public function test_other_choice_text_is_restored() {
		$field                  = new RFGF_Test_Field( 'radio' );
		$_POST                  = $this->browser_post( "<input name='input_1' type='radio' value='gf_other_choice' checked='checked'><input name='input_1_other' type='text' value='Mine' disabled='disabled' />", $field );
		$_POST['input_1_other'] = 'hacked';
		$this->submit( $field );

		$this->assertSame( 'Mine', $_POST['input_1_other'] );
	}

	/**
	 * Restored multiline text has the line breaks a browser would send.
	 *
	 * @return void
	 */
	public function test_line_breaks_match_a_browser() {
		$field = new RFGF_Test_Field( 'textarea' );
		$_POST = $this->browser_post( "<textarea name='input_1'>one\ntwo</textarea>", $field );
		$this->submit( $field );

		$this->assertSame( "one\r\ntwo", $_POST['input_1'] );
	}

	/**
	 * A missing, edited or borrowed signature fails validation and is not signed again.
	 *
	 * @return void
	 */
	public function test_bad_signature_is_rejected() {
		$html  = "<input name='input_1' type='text' value='a'>";
		$field = new RFGF_Test_Field( 'text' );

		foreach ( array( 'missing', 'edited', 'other form' ) as $case ) {
			// Each case is a new request.
			$this->lock = new RFGF_Value_Lock( $this->render );

			$_POST = $this->browser_post( $html, $field, 'other form' === $case ? 2 : 1 );
			if ( 'missing' === $case ) {
				unset( $_POST['rfgf_lock'] );
			} elseif ( 'edited' === $case ) {
				$_POST['rfgf_lock'][1] = base64_encode( '[["input_1","hacked"]]' ) . substr( $_POST['rfgf_lock'][1], strpos( $_POST['rfgf_lock'][1], '.' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			}
			$this->submit( $field );

			$this->assertArrayNotHasKey( 'input_1', $_POST, $case );
			$this->assertFalse( $this->is_valid( $field ), $case );
			$this->assertStringNotContainsString( 'rfgf_lock', $this->render->enforce_readonly( $html, $field, '', 0, 1 ), $case );
		}
	}

	/**
	 * An admin-only field is never rendered, so anything posted for it is dropped.
	 *
	 * @return void
	 */
	public function test_value_for_admin_only_field_is_dropped() {
		$field             = new RFGF_Test_Field( 'text' );
		$field->visibility = 'administrative';
		$_POST             = array( 'input_1' => 'injected' );
		$this->submit( $field );

		$this->assertSame( array(), $_POST );
		$this->assertTrue( $this->is_valid( $field ) );
	}

	/**
	 * API calls, calculations and opted-out fields are not checked.
	 *
	 * @return void
	 */
	public function test_unchecked_submissions_are_left_alone() {
		$field = new RFGF_Test_Field( 'number' );

		foreach ( array( 'api', 'calculation', 'filter', 'off' ) as $case ) {
			$field                                  = new RFGF_Test_Field( 'number', 'off' !== $case );
			$field->enableCalculation               = 'calculation' === $case; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			GFFormDisplay::$submission_initiated_by = 'api' === $case ? 2 : 1;
			$GLOBALS['rfgf_filters']                = 'filter' === $case ? array( 'readonly_for_gravityforms_verify_value' => false ) : array();
			$_POST                                  = array( 'input_1' => '5' );
			$this->submit( $field );

			$this->assertSame( array( 'input_1' => '5' ), $_POST, $case );
		}
	}
}

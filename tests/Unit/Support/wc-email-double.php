<?php
/**
 * Minimal WC_Email stand-in for unit tests, declared only when WooCommerce is not loaded.
 *
 * Mirrors the parts of WC_Email (woocommerce trunk, includes/emails/class-wc-email.php) that the recovery emails use.
 *
 * @package SmartPaymentRecovery
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, WordPress.Files.FileName, Universal.Files.SeparateFunctionsFromOO -- Test double.

if ( ! class_exists( 'WC_Email', false ) ) {
	/**
	 * Test double.
	 */
	class WC_Email {

		/**
		 * Email id.
		 *
		 * @var string
		 */
		public $id = '';

		/**
		 * Title.
		 *
		 * @var string
		 */
		public $title = '';

		/**
		 * Description.
		 *
		 * @var string
		 */
		public $description = '';

		/**
		 * Enabled flag, yes or no.
		 *
		 * @var string
		 */
		public $enabled = 'yes';

		/**
		 * HTML template.
		 *
		 * @var string
		 */
		public $template_html = '';

		/**
		 * Plain template.
		 *
		 * @var string
		 */
		public $template_plain = '';

		/**
		 * Template base path.
		 *
		 * @var string|null
		 */
		public $template_base = null;

		/**
		 * Recipient.
		 *
		 * @var string
		 */
		public $recipient = '';

		/**
		 * Object the email is about.
		 *
		 * @var mixed
		 */
		public $object = null;

		/**
		 * Placeholders.
		 *
		 * @var array<string, string>
		 */
		public $placeholders = array();

		/**
		 * Customer email flag.
		 *
		 * @var bool
		 */
		protected $customer_email = false;

		/**
		 * Result send() returns.
		 *
		 * @var bool
		 */
		public $send_result = true;

		/**
		 * Recorded send() calls.
		 *
		 * @var array<int, array<int, mixed>>
		 */
		public $sent = array();

		/**
		 * Constructor: merges placeholders and the template base like WC_Email does.
		 */
		public function __construct() {
			$this->placeholders = array_merge( array( '{site_title}' => 'Test Store' ), $this->placeholders );

			if ( is_null( $this->template_base ) ) {
				$this->template_base = '/woocommerce/templates/';
			}
		}

		/**
		 * Replace placeholders.
		 *
		 * @param string $text Text.
		 * @return string
		 */
		public function format_string( $text ) {
			return str_replace( array_keys( $this->placeholders ), array_values( $this->placeholders ), $text );
		}

		/**
		 * No-op.
		 */
		public function setup_locale() {}

		/**
		 * No-op.
		 */
		public function restore_locale() {}

		/**
		 * Default subject.
		 *
		 * @return string
		 */
		public function get_default_subject() {
			return '';
		}

		/**
		 * Default heading.
		 *
		 * @return string
		 */
		public function get_default_heading() {
			return '';
		}

		/**
		 * Default additional content.
		 *
		 * @return string
		 */
		public function get_default_additional_content() {
			return '';
		}

		/**
		 * Additional content.
		 *
		 * @return string
		 */
		public function get_additional_content() {
			return $this->format_string( $this->get_default_additional_content() );
		}

		/**
		 * Subject.
		 *
		 * @return string
		 */
		public function get_subject() {
			return $this->format_string( $this->get_default_subject() );
		}

		/**
		 * Heading.
		 *
		 * @return string
		 */
		public function get_heading() {
			return $this->format_string( $this->get_default_heading() );
		}

		/**
		 * Recipients that pass is_email().
		 *
		 * @return string
		 */
		public function get_recipient() {
			$list = array_filter( array_map( 'trim', explode( ',', (string) $this->recipient ) ), 'is_email' );

			return implode( ', ', $list );
		}

		/**
		 * Headers.
		 *
		 * @return string
		 */
		public function get_headers() {
			return "Content-Type: text/html\r\n";
		}

		/**
		 * Attachments.
		 *
		 * @return array<int, string>
		 */
		public function get_attachments() {
			return array();
		}

		/**
		 * Whether enabled.
		 *
		 * @return bool
		 */
		public function is_enabled() {
			return 'yes' === $this->enabled;
		}

		/**
		 * HTML content.
		 *
		 * @return string
		 */
		public function get_content_html() {
			return '';
		}

		/**
		 * Plain content.
		 *
		 * @return string
		 */
		public function get_content_plain() {
			return '';
		}

		/**
		 * Content.
		 *
		 * @return string
		 */
		public function get_content() {
			return $this->get_content_html();
		}

		/**
		 * Records the call and returns the scripted result.
		 *
		 * @param string $to          Recipient.
		 * @param string $subject     Subject.
		 * @param string $message     Message.
		 * @param string $headers     Headers.
		 * @param array  $attachments Attachments.
		 * @return bool
		 */
		public function send( $to, $subject, $message, $headers, $attachments ) {
			$this->sent[] = array( $to, $subject, $message, $headers, $attachments );

			return $this->send_result;
		}
	}
}

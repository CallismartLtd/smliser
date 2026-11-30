<?php
/**
 * Email Provider Interface.
 *
 * Defines the contract that all email service providers must implement.
 *
 * @package Callismart\MailClient\Providers
 * @since   1.0.0
 */
declare( strict_types = 1 );

namespace Callismart\MailClient\Providers;

use Callismart\MailClient\EmailMessage;
use Callismart\MailClient\EmailResponse;
use Callismart\MailClient\Exceptions\EmailTransportException;

interface EmailProviderInterface {

	/**
	 * Unique, stable provider ID, e.g. "smtp". Used as the settings storage key.
	 *
	 * @return string
	 */
	public static function get_id() : string;

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public static function get_name() : string;

	/**
	 * Return required configuration fields.
	 *
	 * This allows the system to dynamically build a settings UI.
	 *
	 * Example return structure:
	 * [
	 *      'api_key' => [
	 *          'type'           => 'text',
	 *          'label'          => 'API Key',
	 *          'required'       => true,
	 *          'default'        => 'your api key' 
	 *          'description'    => 'Your provider API key.'
	 *      ]
	 * ]
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_settings_schema() : array;

	/**
	 * Set provider configuration.
	 *
	 * @param array<string, mixed> $settings
	 * @return void
	 */
	public function set_settings( array $settings ) : void;

	/**
	 * Send an email message.
	 *
	 * @param EmailMessage $message
	 * @return EmailResponse
	 *
	 * @throws EmailTransportException
	 */
	public function send( EmailMessage $message ) : EmailResponse;

}

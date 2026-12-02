<?php
defined( 'ABSPATH' ) || exit;

final class ThreadTandem_API {
	/** Errors deliberately contain no remote body, token or request URL. */
	public static function call( $method, $params = array(), $creates_message = false, $files = array() ) {
		$settings = ThreadTandem_Settings::get();
		$token    = ThreadTandem_Settings::token();
		if ( $token === '' ) {
			return new WP_Error( 'threadtandem_token', __( 'Save the bot token first.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'failed' ) );
		}
		$content_type = 'application/json';
		$body = wp_json_encode( (object) $params );
		if ( $files ) {
			$boundary = 'ThreadTandem' . wp_generate_password( 32, false, false );
			$content_type = 'multipart/form-data; boundary=' . $boundary;
			$body = '';
			foreach ( $params as $name => $value ) {
				$body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . sanitize_key( $name ) . "\"\r\n\r\n" . ( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) ) . "\r\n";
			}
			foreach ( $files as $name => $file ) {
				$filename = str_replace( array( '"', "\r", "\n" ), '', sanitize_file_name( $file['name'] ) );
				$body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . sanitize_key( $name ) . '"; filename="' . $filename . "\"\r\nContent-Type: " . $file['type'] . "\r\n\r\n" . $file['data'] . "\r\n";
			}
			$body .= '--' . $boundary . "--\r\n";
		}
		$started = microtime( true );
		$request_bytes = strlen( $body );
		$response = wp_safe_remote_post(
			$settings['api_url'] . '/bot' . $token . '/' . $method,
			array(
				// Allow time to upload and process a poster; ordinary requests stay short.
				'timeout'             => $files ? 45 : 15,
				'redirection'         => 0,
				'headers'             => array( 'Content-Type' => $content_type ),
				'body'                => $body,
				'limit_response_size' => $method === 'getUpdates' ? 8388608 : 262144,
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::request_error(
				'threadtandem_transport',
				$creates_message
				? __( 'The send result is unknown. Check Telegram before retrying.', 'threadtandem-sync-for-telegram' )
				: __( 'Could not connect to Telegram.', 'threadtandem-sync-for-telegram' ),
				array( 'state' => $creates_message ? 'uncertain' : 'pending' ),
				$method, 0, 'transport', $request_bytes, $started
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = wp_remote_retrieve_body( $response );
		$body   = json_decode( $raw_body, true );
		$format = is_array( $body ) ? 'JSON' : ( preg_match( '/^\s*<(?:!doctype|html)\b/i', $raw_body ) ? 'HTML' : 'non-JSON' );
		// A reverse proxy may reject a large upload with an HTML error before Telegram sees it.
		if ( $status === 413 ) {
			return self::request_error(
				'threadtandem_upload_limit',
				__( 'The Bot API server rejected the upload as too large (HTTP 413). Use a smaller photo or increase the server upload limit.', 'threadtandem-sync-for-telegram' ),
				array( 'state' => 'failed' ), $method, $status, $format, $request_bytes, $started
			);
		}
		if ( $status === 200 && is_array( $body ) && ! empty( $body['ok'] ) && array_key_exists( 'result', $body ) ) {
			return $body['result'];
		}
		if ( in_array( $method, array( 'editMessageText', 'editMessageMedia', 'editMessageCaption' ), true ) && is_array( $body ) && isset( $body['description'] )
			&& strpos( $body['description'], 'message is not modified' ) !== false && $status === 400 ) {
			return true;
		}
		if ( $method === 'deleteMessage' && $status === 400 && is_array( $body )
			&& strpos( $body['description'] ?? '', 'message to delete not found' ) !== false ) {
			return true;
		}
		$code = is_array( $body ) && isset( $body['error_code'] ) ? (int) $body['error_code'] : $status;
		if ( $code === 429 ) {
			$delay = max( 1, (int) ( $body['parameters']['retry_after'] ?? 60 ) );
			return new WP_Error(
				'threadtandem_rate_limit',
				__( 'Telegram has limited the request rate.', 'threadtandem-sync-for-telegram' ),
				array(
					'state' => 'pending',
					'delay' => $delay,
				)
			);
		}
		if ( $status >= 500 || ! is_array( $body ) || ! isset( $body['ok'] ) ) {
			return self::request_error(
				'threadtandem_response',
				__( 'Telegram did not confirm the operation result.', 'threadtandem-sync-for-telegram' ),
				array(
					'state' => $creates_message ? 'uncertain' : 'pending',
				), $method, $status, $format, $request_bytes, $started
			);
		}
		$messages = array(
			400 => __( 'Telegram rejected the parameters. Check the destination and bot permissions.', 'threadtandem-sync-for-telegram' ),
			401 => __( 'Telegram rejected the bot token.', 'threadtandem-sync-for-telegram' ),
			403 => __( 'The bot does not have access or permission to send messages.', 'threadtandem-sync-for-telegram' ),
			409 => __( 'Another getUpdates request or webhook is using this bot. Use a dedicated bot and stop the other receiver.', 'threadtandem-sync-for-telegram' ),
		);
		return new WP_Error( 'threadtandem_api', $messages[ $code ] ?? __( 'Telegram rejected the request.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'failed' ) );
	}

	/** Record bounded facts only, never remote bodies, credentials, URLs or message text. */
	private static function request_error( $code, $message, $data, $method, $status, $format, $bytes, $started ) {
		$method = preg_match( '/^[a-zA-Z][a-zA-Z0-9]{0,47}$/D', $method ) ? $method : 'API';
		$elapsed = (int) round( max( 0, microtime( true ) - $started ) * 1000 );
		/* translators: 1: Bot API method, 2: HTTP status, 3: response format, 4: request size in bytes, 5: elapsed milliseconds. */
		$message .= ' ' . sprintf( __( 'Request %1$s: HTTP %2$d, format %3$s, %4$d bytes, %5$d ms.', 'threadtandem-sync-for-telegram' ), $method, $status, $format, $bytes, $elapsed );
		return new WP_Error( $code, $message, array_merge( $data, array( 'method' => $method, 'http_status' => $status, 'response_format' => $format, 'request_bytes' => $bytes, 'elapsed_ms' => $elapsed ) ) );
	}

	/** Keep retry metadata and safe error text while identifying the failed connection step. */
	private static function check_error( $error, $context, $bot = array() ) {
		$message = sprintf(
			/* translators: 1: connection check step, 2: safe Telegram error message. */
			__( '%1$s: %2$s', 'threadtandem-sync-for-telegram' ),
			$context,
			$error->get_error_message()
		);
		if ( ! empty( $bot['username'] ) ) {
			/* translators: %s: Telegram bot username, without the @ prefix. */
			$message .= ' ' . sprintf( __( 'Bot: @%s.', 'threadtandem-sync-for-telegram' ), $bot['username'] );
		}
		return new WP_Error( $error->get_error_code(), $message, $error->get_error_data() );
	}

	public static function check() {
		$bot = self::call( 'getMe' );
		if ( is_wp_error( $bot ) ) {
			delete_option( 'threadtandem_connection' );
			return self::check_error( $bot, __( 'Bot token check', 'threadtandem-sync-for-telegram' ) );
		}
		$settings = ThreadTandem_Settings::get();
		if ( $settings['chat_id'] === '' ) {
			delete_option( 'threadtandem_connection' );
			return new WP_Error( 'threadtandem_chat', __( 'Save the channel before checking the connection.', 'threadtandem-sync-for-telegram' ) );
		}
		$chat = self::call( 'getChat', array( 'chat_id' => $settings['chat_id'] ) );
		if ( is_wp_error( $chat ) ) {
			delete_option( 'threadtandem_connection' );
			return self::check_error( $chat, __( 'Channel access', 'threadtandem-sync-for-telegram' ), $bot );
		}
		if ( ( $chat['type'] ?? '' ) !== 'channel' ) {
			delete_option( 'threadtandem_connection' );
			return new WP_Error( 'threadtandem_mode', __( 'Select a Telegram channel. Forum groups are not supported by this release.', 'threadtandem-sync-for-telegram' ) );
		}
		$member = self::call(
			'getChatMember',
			array(
				'chat_id' => $chat['id'],
				'user_id' => $bot['id'],
			)
		);
		if ( is_wp_error( $member ) ) {
			delete_option( 'threadtandem_connection' );
			return self::check_error( $member, __( 'Channel permissions', 'threadtandem-sync-for-telegram' ), $bot );
		}
		if ( ( $member['status'] ?? '' ) !== 'administrator' || empty( $member['can_post_messages'] ) ) {
			delete_option( 'threadtandem_connection' );
			return new WP_Error( 'threadtandem_rights', __( 'Add the bot as a channel administrator with permission to publish.', 'threadtandem-sync-for-telegram' ) );
		}
		$connection = array(
			'fingerprint'        => ThreadTandem_Settings::fingerprint(),
			'bot_id'             => (string) $bot['id'],
			'username'           => $bot['username'] ?? '',
			'chat_id'            => (string) $chat['id'],
			'title'              => $chat['title'] ?? '',
			'discussion_chat_id' => isset( $chat['linked_chat_id'] ) ? (string) $chat['linked_chat_id'] : '',
			'checked_at'         => time(),
		);
		$error = self::discussion_access( $connection, $bot );
		$connection['discussion_error'] = is_wp_error( $error ) ? $error->get_error_message() : '';
		update_option( 'threadtandem_connection', $connection, false );
		return $connection;
	}

	private static function discussion_access( $connection, $bot ) {
		if ( empty( $connection['discussion_chat_id'] ) ) {
			return new WP_Error( 'threadtandem_group', __( 'Link a discussion group to the channel before enabling comment synchronization.', 'threadtandem-sync-for-telegram' ) );
		}
		$group_member = self::call(
			'getChatMember',
			array(
				'chat_id' => $connection['discussion_chat_id'],
				'user_id' => $bot['id'],
			)
		);
		if ( is_wp_error( $group_member ) ) {
			return self::check_error( $group_member, __( 'Discussion group access', 'threadtandem-sync-for-telegram' ), $bot );
		}
		if ( ( $group_member['status'] ?? '' ) !== 'administrator' ) {
			return new WP_Error( 'threadtandem_group_rights', __( 'Add the bot as an administrator of the linked discussion group.', 'threadtandem-sync-for-telegram' ) );
		}
		return true;
	}

	public static function register_webhook() {
		if ( ThreadTandem_Settings::updates_mode() === 'polling' ) {
			return new WP_Error( 'threadtandem_mode', __( 'Cron polling is selected. A webhook will not be registered.', 'threadtandem-sync-for-telegram' ) );
		}
		if ( ! ThreadTandem_Settings::ready() ) {
			return new WP_Error( 'threadtandem_connection', __( 'Check the connection first.', 'threadtandem-sync-for-telegram' ) );
		}
		$url = ThreadTandem_Settings::webhook_url();
		if ( ! ThreadTandem_Settings::valid_https_url( $url ) ) {
			return new WP_Error( 'threadtandem_https', __( 'The webhook requires a public HTTPS URL.', 'threadtandem-sync-for-telegram' ) );
		}
		$info = self::call( 'getWebhookInfo' );
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		if ( ! empty( $info['url'] ) && ! ThreadTandem_Migration::owns_webhook( $info['url'], $url ) ) {
			return new WP_Error( 'threadtandem_conflict', __( 'This bot already uses a different webhook. Use a dedicated bot or disconnect the previous integration first.', 'threadtandem-sync-for-telegram' ) );
		}
		if ( get_current_user_id() ) {
			update_option( 'threadtandem_import_author', get_current_user_id(), false );
		}
		$result = self::call(
			'setWebhook',
			array(
				'url'                  => $url,
				'secret_token'         => ThreadTandem_Settings::secret(),
				'allowed_updates'      => array( 'message', 'edited_message', 'channel_post', 'edited_channel_post' ),
				'max_connections'      => 1,
				'drop_pending_updates' => false,
			)
		);
		if ( ! is_wp_error( $result ) ) { delete_option( 'threadtandem_webhook_upgrade' ); }
		return $result;
	}

	public static function disconnect_webhook() {
		$info = self::call( 'getWebhookInfo' );
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		if ( empty( $info['url'] ) ) {
			return true;
		}
		if ( ! ThreadTandem_Migration::owns_webhook( $info['url'], ThreadTandem_Settings::webhook_url() ) ) {
			return new WP_Error( 'threadtandem_conflict', __( 'The bot uses a different webhook. ThreadTandem will not change it.', 'threadtandem-sync-for-telegram' ) );
		}
		return self::call( 'deleteWebhook', array( 'drop_pending_updates' => false ) );
	}

	/** Recover one pending batch after a delivery outage; acknowledge only durable receipts. */
	public static function recover_updates() {
		if ( ! ThreadTandem_Settings::ready() ) {
			return new WP_Error( 'threadtandem_connection', __( 'Check the connection first.', 'threadtandem-sync-for-telegram' ) );
		}
		$disconnected = self::disconnect_webhook();
		if ( is_wp_error( $disconnected ) ) { return $disconnected; }
		$result = true;
		try {
			$updates = self::call( 'getUpdates', array( 'limit' => 100, 'timeout' => 0 ) );
			if ( is_wp_error( $updates ) || ! is_array( $updates ) ) {
				$result = is_wp_error( $updates ) ? $updates : new WP_Error( 'threadtandem_update', __( 'Invalid Telegram update.', 'threadtandem-sync-for-telegram' ) );
			} else {
				$last = -1;
				foreach ( $updates as $update ) {
					$request = new WP_REST_Request( 'POST', '/threadtandem/v1/webhook' );
					$request->set_header( 'Content-Type', 'application/json' );
					$request->set_body( wp_json_encode( $update ) );
					$accepted = ThreadTandem_Webhook::receive( $request );
					if ( is_wp_error( $accepted ) || $accepted->get_status() >= 300 ) {
						$result = is_wp_error( $accepted ) ? $accepted : new WP_Error( 'threadtandem_storage', __( 'Could not store the Telegram update.', 'threadtandem-sync-for-telegram' ) );
						break;
					}
					$last = max( $last, $update['update_id'] );
				}
				if ( $result === true && $last >= 0 ) {
					// A response may include the next update; it remains unconfirmed for webhook delivery.
					$ack = self::call( 'getUpdates', array( 'offset' => $last + 1, 'limit' => 1, 'timeout' => 0 ) );
					if ( is_wp_error( $ack ) ) { $result = $ack; }
				}
			}
		} finally {
			$restored = ThreadTandem_Settings::updates_mode() === 'webhook' ? self::register_webhook() : true;
		}
		return is_wp_error( $restored ) ? $restored : $result;
	}
}

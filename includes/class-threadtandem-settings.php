<?php
defined( 'ABSPATH' ) || exit;

final class ThreadTandem_Settings {
	/** Fill new bundled strings even while an older WordPress.org language pack is installed. */
	public static function load_translations( $locale = null ) {
		$locale = $locale ?: determine_locale();
		if ( ! in_array( $locale, array( 'ru_RU', 'en_US' ), true ) ) {
			return;
		}
		$domain = 'threadtandem-sync-for-telegram';
		$filename = $domain . '-' . $locale . '.mo';
		$official = WP_LANG_DIR . '/plugins/' . $filename;
		if ( is_readable( $official ) ) {
			load_textdomain( $domain, $official, $locale );
		}
		// WordPress keeps earlier translations and fills missing entries from this catalog.
		load_textdomain( $domain, THREADTANDEM_DIR . 'languages/' . $filename, $locale );
	}

	public static function get() {
		return wp_parse_args(
			get_option( 'threadtandem_settings', array() ),
			array(
				'token'               => '',
				'api_url'             => 'https://api.telegram.org',
				'chat_id'             => '',
				'webhook_url'         => '',
				'updates_mode'        => 'webhook',
				'article_link_text'   => '',
				'announcement_template' => '',
				'publication_format'  => 'preview',
				'enabled'             => 0,
				'import_enabled'      => 0,
				'comments_enabled'    => 0,
				'telegram_moderation' => 1,
				'retain_data'         => 1,
			)
		);
	}

	/** Public Telegram text follows the site language, independently of the administrator. */
	public static function default_article_link_text() {
		$switched = switch_to_locale( get_option( 'WPLANG' ) ?: 'en_US' );
		try {
			return __( 'Read the article', 'threadtandem-sync-for-telegram' );
		} finally {
			if ( $switched ) { restore_previous_locale(); }
		}
	}

	public static function article_link_text() {
		$value = self::get()['article_link_text'];
		$text  = is_string( $value ) ? trim( sanitize_text_field( $value ) ) : '';
		return $text === '' ? self::default_article_link_text() : wp_html_excerpt( $text, 100, '' );
	}

	public static function default_announcement_template() {
		return "{title}\n\n{excerpt}\n\n{link_label}\n{url}";
	}

	public static function sanitize_announcement_template( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = str_replace( array( "\r\n", "\r" ), "\n", wp_check_invalid_utf8( $value ) );
		preg_match( '/\A.{0,4096}/us', wp_strip_all_tags( $value ), $match );
		return trim( $match[0] ?? '' );
	}

	public static function token() {
		return defined( 'THREADTANDEM_BOT_TOKEN' ) ? (string) THREADTANDEM_BOT_TOKEN : self::get()['token'];
	}

	public static function publication_format() {
		return self::get()['publication_format'] === 'photo' ? 'photo' : 'preview';
	}

	public static function updates_mode() {
		return self::get()['updates_mode'] === 'polling' ? 'polling' : 'webhook';
	}

	public static function fingerprint( $legacy_comments = false ) {
		$settings = self::get();
		return hash( 'sha256', self::token() . '|' . $settings['api_url'] . '|' . $settings['chat_id'] . '|' . (int) $legacy_comments );
	}

	public static function matches_fingerprint( $value ) {
		return is_string( $value ) && ( hash_equals( self::fingerprint(), $value ) || hash_equals( self::fingerprint( true ), $value ) );
	}

	public static function connection() {
		$connection = get_option( 'threadtandem_connection', array() );
		return ! empty( $connection['fingerprint'] ) && self::matches_fingerprint( $connection['fingerprint'] )
			? $connection : array();
	}

	public static function ready() {
		return self::token() !== '' && ! empty( self::connection()['chat_id'] );
	}

	public static function webhook_url() {
		$settings = self::get();
		return $settings['webhook_url'] ?: rest_url( 'threadtandem/v1/webhook' );
	}

	public static function secret() {
		$secret = get_option( 'threadtandem_webhook_secret', '' );
		if ( $secret === '' ) {
			add_option( 'threadtandem_webhook_secret', wp_generate_password( 48, false, false ), '', false );
			$secret = get_option( 'threadtandem_webhook_secret', '' );
		}
		return $secret;
	}

	public static function valid_https_url( $url ) {
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && isset( $parts['scheme'], $parts['host'] )
			&& strtolower( $parts['scheme'] ) === 'https'
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] )
			&& ! isset( $parts['fragment'] );
	}

	public static function sanitize( $input ) {
		$old = self::get();
		if ( ! is_array( $input ) ) {
			return $old;
		}
		$new                        = $old;
		$new['enabled']             = empty( $input['enabled'] ) ? 0 : 1;
		$new['import_enabled']      = empty( $input['import_enabled'] ) ? 0 : 1;
		$new['comments_enabled']    = empty( $input['comments_enabled'] ) ? 0 : 1;
		$new['telegram_moderation'] = empty( $input['telegram_moderation'] ) ? 0 : 1;
		$new['retain_data']         = empty( $input['retain_data'] ) ? 0 : 1;
		if ( array_key_exists( 'updates_mode', $input ) ) {
			if ( is_string( $input['updates_mode'] ) && in_array( $input['updates_mode'], array( 'webhook', 'polling' ), true ) ) {
				$new['updates_mode'] = $input['updates_mode'];
			} else {
				add_settings_error( 'threadtandem', 'updates_mode', __( 'Select a supported update delivery mode. The previous value was kept.', 'threadtandem-sync-for-telegram' ) );
			}
		}
		if ( array_key_exists( 'publication_format', $input ) ) {
			if ( is_string( $input['publication_format'] ) && in_array( $input['publication_format'], array( 'preview', 'photo' ), true ) ) {
				$new['publication_format'] = $input['publication_format'];
			} else {
				add_settings_error( 'threadtandem', 'publication_format', __( 'Select a supported publication format. The previous value was kept.', 'threadtandem-sync-for-telegram' ) );
			}
		}
		if ( array_key_exists( 'article_link_text', $input ) && is_string( $input['article_link_text'] ) ) {
			$new['article_link_text'] = wp_html_excerpt( trim( sanitize_text_field( $input['article_link_text'] ) ), 100, '' );
		}
		if ( isset( $input['announcement_template'] ) && is_string( $input['announcement_template'] ) ) {
			$new['announcement_template'] = self::sanitize_announcement_template( $input['announcement_template'] );
		}
		if ( ! defined( 'THREADTANDEM_BOT_TOKEN' ) ) {
			$token = isset( $input['token'] ) && is_string( $input['token'] ) ? trim( $input['token'] ) : '';
			if ( ! empty( $input['clear_token'] ) ) {
				$new['token'] = '';
			} elseif ( $token !== '' ) {
				if ( preg_match( '/^\d+:[A-Za-z0-9_-]{20,}$/D', $token ) ) {
					$new['token'] = $token;
				} else {
					add_settings_error( 'threadtandem', 'token', __( 'The token format is invalid. The previous token was kept.', 'threadtandem-sync-for-telegram' ) );
				}
			}
		}
		$chat = isset( $input['chat_id'] ) && is_string( $input['chat_id'] ) ? trim( $input['chat_id'] ) : '';
		// The Bot API expects an @username; accept the equivalent public channel link in the form.
		if ( preg_match( '~^(?:https?://)?t\.me/([A-Za-z0-9_]{5,})/?$~iD', $chat, $matches ) ) {
			$chat = '@' . $matches[1];
		}
		if ( $chat === '' || preg_match( '/^(?:-100\d+|@[A-Za-z0-9_]{5,})$/D', $chat ) ) {
			$new['chat_id'] = $chat;
		} else {
			add_settings_error( 'threadtandem', 'chat', __( 'Enter a channel ID starting with -100, an @username or a link like https://t.me/username.', 'threadtandem-sync-for-telegram' ) );
		}
		$api   = isset( $input['api_url'] ) && is_string( $input['api_url'] ) ? rtrim( trim( $input['api_url'] ), '/' ) : '';
		$api   = $api ?: 'https://api.telegram.org';
		$parts = wp_parse_url( $api );
		if ( self::valid_https_url( $api ) && ! isset( $parts['query'] ) ) {
			$new['api_url'] = esc_url_raw( $api, array( 'https' ) );
		} else {
			add_settings_error( 'threadtandem', 'api', __( 'The API URL must use HTTPS without credentials or query parameters.', 'threadtandem-sync-for-telegram' ) );
		}
		$url = isset( $input['webhook_url'] ) && is_string( $input['webhook_url'] ) ? trim( $input['webhook_url'] ) : '';
		if ( $url === '' || self::valid_https_url( $url ) ) {
			$new['webhook_url'] = esc_url_raw( $url, array( 'https' ) );
		} else {
			add_settings_error( 'threadtandem', 'webhook', __( 'The external webhook URL must use HTTPS.', 'threadtandem-sync-for-telegram' ) );
		}
		if ( $new['comments_enabled'] ) {
			$same = $old['token'] === $new['token'] && $old['chat_id'] === $new['chat_id'] && $old['api_url'] === $new['api_url'];
			$checked = $same ? ThreadTandem_API::check() : array();
			$error = is_wp_error( $checked ) ? $checked->get_error_message()
				: ( $checked['discussion_error'] ?? __( 'Check the connection first.', 'threadtandem-sync-for-telegram' ) );
			if ( $error !== '' ) {
				$new['comments_enabled'] = 0;
				add_settings_error( 'threadtandem', 'discussion_access', $error );
			}
		}
		return $new;
	}
}

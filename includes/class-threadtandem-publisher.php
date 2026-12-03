<?php
defined( 'ABSPATH' ) || exit;

final class ThreadTandem_Publisher {
	public static function hooks() {
		add_action( 'add_meta_boxes_post', array( __CLASS__, 'meta_box' ) );
		add_action( 'save_post_post', array( __CLASS__, 'save_preference' ), 10, 3 );
		// REST controllers fire this only after terms and registered metadata are saved.
		add_action( 'wp_after_insert_post', array( __CLASS__, 'queue' ), 20, 1 );
	}

	public static function eligible( $post, $status = 'publish' ) {
		return $post instanceof WP_Post && $post->post_type === 'post' && $post->post_status === $status
			&& $post->post_password === '' && get_post_meta( $post->ID, '_threadtandem_disabled', true ) !== '1';
	}

	public static function queue( $post_or_id ) {
		$post     = get_post( $post_or_id );
		$settings = ThreadTandem_Settings::get();
		if ( ! empty( $settings['enabled'] ) && ThreadTandem_Settings::token() !== '' && $settings['chat_id'] !== '' && self::eligible( $post )
			&& ! wp_is_post_revision( $post->ID ) && ! wp_is_post_autosave( $post->ID ) ) {
			ThreadTandem_Queue::post( $post->ID );
		}
	}

	public static function text( $post, $maximum = 4096, $template_override = null, $url = null ) {
		$url = $url ?? get_permalink( $post );
		$url_units = self::text_units( $url );
		if ( $url_units > $maximum ) {
			return new WP_Error( 'threadtandem_link_length', __( 'The article URL is too long for this Telegram message.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'failed' ) );
		}
		$template = $template_override ?? get_post_meta( $post->ID, '_threadtandem_announcement_template', true );
		if ( $template === '' ) {
			$template = ThreadTandem_Settings::get()['announcement_template'];
		}
		if ( is_string( $template ) && $template !== '' && $template !== ThreadTandem_Settings::default_announcement_template() ) {
			return self::render_template( $template, $post, $url, $maximum - $url_units );
		}
		$label = self::clip( ThreadTandem_Settings::article_link_text(), $maximum - $url_units - 1 );
		$link  = $label === '' ? $url : $label . "\n" . $url;
		$left  = $maximum - self::text_units( $link ) - 2;
		$title = self::clip( self::plain( $post->post_title ), min( 200, $left ) );
		$left -= $title === '' ? 0 : self::text_units( $title ) + 2;
		$excerpt = self::clip( self::excerpt( $post ), min( 650, $left ) );
		return implode( "\n\n", array_filter( array( $title, $excerpt, $link ), 'strlen' ) );
	}

	/** Telegram uses UTF-16 offsets in both JSON messages and multipart photo captions. */
	public static function announcement( $post, $maximum, $template = null, $url = null ) {
		$url = $url ?: get_permalink( $post );
		if ( strpos( $url, 'http://' ) === 0 && ( is_ssl() || wp_is_https_supported() ) ) {
			$url = set_url_scheme( $url, 'https' );
		}
		$text = self::text( $post, $maximum, $template, $url );
		if ( is_wp_error( $text ) ) { return $text; }
		$entities = array();
		$label = ThreadTandem_Settings::article_link_text();
		$suffix = $label . "\n" . $url;
		if ( $label !== '' && substr( $text, -strlen( $suffix ) ) === $suffix ) {
			$prefix = substr( $text, 0, -strlen( $suffix ) );
			$text = $prefix . $label;
			$entities[] = array( 'type' => 'text_link', 'url' => $url, 'offset' => self::text_units( $prefix ), 'length' => self::text_units( $label ) );
		}
		return array( 'text' => $text, 'entities' => $entities, 'url' => $url );
	}

	private static function render_template( $template, $post, $url, $budget ) {
		// Keep one whole permalink even when the surrounding text exceeds the caption limit.
		$parts = explode( '{url}', $template, 2 );
		$before = $parts[0] . ( count( $parts ) === 1 ? "\n\n" : '' );
		$after  = str_replace( '{url}', '', $parts[1] ?? '' );
		$values = array(
			'{title}'      => self::clip( self::plain( $post->post_title ), 200 ),
			'{excerpt}'    => '',
			'{link_label}' => ThreadTandem_Settings::article_link_text(),
		);
		$excerpts = substr_count( $before, '{excerpt}' ) + substr_count( $after, '{excerpt}' );
		if ( $excerpts ) {
			$fixed = self::text_units( strtr( $before, $values ) ) + self::text_units( strtr( $after, $values ) );
			$values['{excerpt}'] = self::clip( self::excerpt( $post ), min( 650, intdiv( $budget - $fixed, $excerpts ) ) );
		}
		$before = ltrim( strtr( $before, $values ) );
		if ( self::text_units( $before ) > $budget ) {
			$before = $budget > 1 ? self::clip( $before, $budget - 1 ) . "\n" : '';
		}
		$after  = self::clip( rtrim( strtr( $after, $values ) ), $budget - self::text_units( $before ) );
		return $before . $url . $after;
	}

	private static function excerpt( $post ) {
		$source = $post->post_excerpt !== '' ? $post->post_excerpt : get_extended( $post->post_content )['main'];
		// Keep paragraph and list breaks while removing all rich formatting.
		$source = preg_replace( '~<br\b[^>]*>|</(?:p|div|li|h[1-6]|blockquote|pre|tr)>~i', "\n\n", strip_shortcodes( $source ) );
		$source = html_entity_decode( wp_strip_all_tags( $source ), ENT_QUOTES, 'UTF-8' );
		$source = str_replace( array( "\r\n", "\r", "\xc2\xa0" ), array( "\n", "\n", ' ' ), $source );
		$source = preg_replace( '/[^\S\n]+/u', ' ', $source );
		$source = preg_replace( '/ *\n */u', "\n", $source );
		$source = preg_replace( '/\n{3,}/', "\n\n", $source );
		return trim( $source );
	}

	private static function text_units( $text ) {
		preg_match_all( '/./us', wp_check_invalid_utf8( $text ), $matches );
		$units = 0;
		foreach ( $matches[0] as $char ) { $units += strlen( $char ) === 4 ? 2 : 1; }
		return $units;
	}

	private static function clip( $text, $maximum ) {
		if ( $maximum <= 0 ) { return ''; }
		if ( self::text_units( $text ) <= $maximum ) { return $text; }
		preg_match_all( '/./us', wp_check_invalid_utf8( $text ), $matches );
		$clipped = ''; $units = 0;
		foreach ( $matches[0] as $char ) {
			$units += strlen( $char ) === 4 ? 2 : 1;
			if ( $units > $maximum - 1 ) { break; }
			$clipped .= $char;
		}
		return rtrim( $clipped ) . 'вЂ¦';
	}

	public static function plain( $text ) {
		return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) ) );
	}

	public static function uses_photo( $media, $binding ) {
		return $media || ( ! empty( $binding['message_id'] ) && in_array( $binding['media_type'] ?? '', array( 'photo', 'caption' ), true ) );
	}

	public static function truncate( $text, $length ) {
		// WordPress ships a UTF-8 implementation even when mbstring is unavailable.
		return wp_html_excerpt( $text, $length, 'вЂ¦' );
	}

	public static function publish( $payload ) {
		if ( ! ThreadTandem_Sync::lock() ) {
			return new WP_Error( 'threadtandem_busy', __( 'Another synchronization job is running.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'pending' ) );
		}
		try {
			return self::deliver( $payload );
		} finally {
			ThreadTandem_Sync::unlock();
		}
	}

	private static function deliver( $payload ) {
		if ( empty( $payload['connection'] ) || ! ThreadTandem_Settings::matches_fingerprint( $payload['connection'] ) ) {
			return new WP_Error( 'threadtandem_connection_changed', __( 'Telegram connection settings changed after this job was queued. Nothing was sent. Check the current bot and channel, then queue this post again from the Synchronization page.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'failed' ) );
		}
		$post = get_post( (int) ( $payload['post_id'] ?? 0 ) );
		if ( empty( ThreadTandem_Settings::get()['enabled'] ) || ! self::eligible( $post ) ) {
			return true;
		}
		$connection = ThreadTandem_Settings::connection();
		if ( ! $connection ) {
			// Revalidate in the worker so changed settings cannot silently discard a new publication.
			$connection = ThreadTandem_API::check();
			if ( is_wp_error( $connection ) ) {
				return $connection;
			}
		}
		$binding = get_post_meta( $post->ID, '_threadtandem_publication', true );
		$binding = is_array( $binding ) ? $binding : array();
		if ( $binding && ( $binding['chat_id'] !== $connection['chat_id'] || $binding['bot_id'] !== $connection['bot_id'] ) ) {
			return new WP_Error( 'threadtandem_binding', __( 'This post is already linked to a different bot or channel. Its mapping cannot be moved automatically.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'failed' ) );
		}
		if ( ! empty( $binding['message_id'] ) && ! self::save_message_key( $post->ID, $binding ) ) {
			return new WP_Error( 'threadtandem_index', __( 'Could not save the publication mapping index.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'pending' ) );
		}
		$editing = ! empty( $binding['message_id'] );
		$media = ThreadTandem_Settings::publication_format() === 'photo' ? ThreadTandem_Media::for_post( $post ) : false;
		if ( is_wp_error( $media ) ) { return $media; }
		// Telegram cannot turn an existing photo into a plain text message without replacing it.
		$photo = self::uses_photo( $media, $binding );
		$params = array( 'chat_id' => $connection['chat_id'] );
		$message = self::announcement( $post, $photo ? 1024 : 4096 );
		if ( is_wp_error( $message ) ) { return $message; }
		$params[ $photo ? 'caption' : 'text' ] = $message['text'];
		if ( $message['entities'] ) {
			$params[ $photo ? 'caption_entities' : 'entities' ] = $message['entities'];
		}
		if ( ! $photo ) {
			$params['link_preview_options'] = array( 'is_disabled' => false, 'url' => $message['url'], 'prefer_large_media' => true, 'show_above_text' => false );
		}
		$photo_hash = $media ? $media['hash'] : ( $binding['photo_hash'] ?? '' );
		$hash_data = $params;
		if ( $photo ) { $hash_data['photo_hash'] = $photo_hash; }
		$hash   = hash( 'sha256', wp_json_encode( $hash_data ) );
		if ( ! empty( $binding['hash'] ) && hash_equals( $binding['hash'], $hash ) ) {
			return true;
		}
		$files = array();
		$method = $photo ? 'editMessageCaption' : ( $editing ? 'editMessageText' : 'sendMessage' );
		if ( $photo && $media ) {
			$changed = ! $editing || ( $binding['media_type'] ?? '' ) !== 'photo' || ( $binding['photo_hash'] ?? '' ) !== $photo_hash;
			if ( $changed ) {
				$files = $media['files'];
				if ( $editing ) {
					$method = 'editMessageMedia';
					$input = array( 'type' => 'photo', 'media' => $media['reference'], 'caption' => $params['caption'] );
					if ( $message['entities'] ) { $input['caption_entities'] = $message['entities']; }
					$params['media'] = wp_json_encode( $input );
					unset( $params['caption'], $params['caption_entities'] );
				} else {
					$method = 'sendPhoto';
					$params['photo'] = $media['reference'];
				}
			}
		}
		if ( $editing ) {
			$params['message_id'] = (int) $binding['message_id'];
		}
		$result = ThreadTandem_API::call( $method, $params, ! $editing, $files );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $editing && ( ! is_array( $result ) || empty( $result['message_id'] ) ) ) {
			return new WP_Error( 'threadtandem_message', __( 'Telegram did not return a publication ID. Check the channel.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'uncertain' ) );
		}
		$binding = array_merge(
			$binding,
			array(
				'bot_id'     => $connection['bot_id'],
				'chat_id'    => $connection['chat_id'],
				'message_id' => $editing ? $binding['message_id'] : (int) $result['message_id'],
				'hash'       => $hash,
				'media_type' => $photo ? ( $media ? 'photo' : $binding['media_type'] ) : 'text',
				'photo_hash' => $photo_hash,
				'updated_at' => time(),
			)
		);
		if ( ! update_post_meta( $post->ID, '_threadtandem_publication', $binding ) ) {
			return new WP_Error( 'threadtandem_mapping', __( 'The message was sent but the mapping could not be saved. Check Telegram before retrying.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'uncertain' ) );
		}
		if ( ! self::save_message_key( $post->ID, $binding ) ) {
			return new WP_Error( 'threadtandem_index', __( 'Could not save the publication mapping index.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'pending' ) );
		}
		if ( ! ThreadTandem_Sync::site_origin( $post->ID, $binding ) ) {
			return new WP_Error( 'threadtandem_index', __( 'Could not save the publication mapping index.', 'threadtandem-sync-for-telegram' ), array( 'state' => 'pending' ) );
		}
		return true;
	}

	private static function save_message_key( $post_id, $binding ) {
		$key   = $binding['bot_id'] . ':' . $binding['chat_id'] . ':' . $binding['message_id'];
		$saved = get_post_meta( $post_id, '_threadtandem_message_key', true ) === $key
			|| update_post_meta( $post_id, '_threadtandem_message_key', $key ) !== false;
		return $saved && ThreadTandem_Messages::save(
			array(
				'chat_id'    => $binding['chat_id'],
				'message_id' => $binding['message_id'],
				'post_id'    => $post_id,
				'origin'     => 'publication',
			)
		);
	}

	public static function link( $binding ) {
		if ( ! is_array( $binding ) || empty( $binding['chat_id'] ) || empty( $binding['message_id'] ) ) {
			return '';
		}
		return 'https://t.me/c/' . substr( $binding['chat_id'], 4 ) . '/' . (int) $binding['message_id'];
	}

	public static function meta_box( $post = null ) {
		if ( $post instanceof WP_Post && ThreadTandem_Editor::uses_native_panel( $post ) ) {
			return;
		}
		add_meta_box( 'threadtandem', __( 'ThreadTandem В· Telegram', 'threadtandem-sync-for-telegram' ), array( __CLASS__, 'render_box' ), 'post', 'side' );
	}

	public static function render_box( $post ) {
		wp_nonce_field( 'threadtandem_post', 'threadtandem_post_nonce' );
		$disabled = get_post_meta( $post->ID, '_threadtandem_disabled', true ) === '1';
		echo '<p><label><input type="checkbox" name="threadtandem_publish" value="1" ' . checked( ! $disabled, true, false ) . '> ' . esc_html__( 'Publish to Telegram', 'threadtandem-sync-for-telegram' ) . '</label></p>';
		?>
		<p><label for="threadtandem-post-template"><?php esc_html_e( 'Announcement template', 'threadtandem-sync-for-telegram' ); ?></label>
			<textarea id="threadtandem-post-template" name="threadtandem_announcement_template" class="widefat" rows="5" maxlength="4096" placeholder="<?php echo esc_attr( ThreadTandem_Settings::get()['announcement_template'] ?: ThreadTandem_Settings::default_announcement_template() ); ?>"><?php echo esc_textarea( get_post_meta( $post->ID, '_threadtandem_announcement_template', true ) ); ?></textarea>
			<span class="description"><?php esc_html_e( 'Leave blank to use the site template.', 'threadtandem-sync-for-telegram' ); ?></span>
		</p>
		<p><button type="button" class="button" id="threadtandem-preview-button"><?php esc_html_e( 'Preview announcement', 'threadtandem-sync-for-telegram' ); ?></button></p>
		<div id="threadtandem-announcement-preview" aria-live="polite" style="white-space:pre-wrap;overflow-wrap:anywhere"></div>
		<?php
		$binding = get_post_meta( $post->ID, '_threadtandem_publication', true );
		$url     = self::link( $binding );
		if ( $url ) {
			echo '<p><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open publication', 'threadtandem-sync-for-telegram' ) . '</a></p>';
		} else {
			echo '<p>' . esc_html__( 'No publication is linked yet.', 'threadtandem-sync-for-telegram' ) . '</p>';
		}
		if ( empty( ThreadTandem_Settings::get()['enabled'] ) ) {
			echo '<p>' . esc_html__( 'Automatic publishing is disabled in ThreadTandem settings.', 'threadtandem-sync-for-telegram' ) . '</p>';
		}
		echo '<p>' . esc_html__( 'Saving this post queues its changes in the background.', 'threadtandem-sync-for-telegram' ) . '</p>';
	}

	public static function save_preference( $id ) {
		if ( wp_is_post_revision( $id ) || wp_is_post_autosave( $id )
			|| ! current_user_can( 'edit_post', $id ) || empty( $_POST['threadtandem_post_nonce'] )
			|| ! is_string( $_POST['threadtandem_post_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['threadtandem_post_nonce'] ) ), 'threadtandem_post' ) ) {
			return;
		}
		update_post_meta( $id, '_threadtandem_disabled', empty( $_POST['threadtandem_publish'] ) ? '1' : '0' );
		if ( isset( $_POST['threadtandem_announcement_template'] ) && is_string( $_POST['threadtandem_announcement_template'] ) ) {
			$template = ThreadTandem_Settings::sanitize_announcement_template( wp_unslash( $_POST['threadtandem_announcement_template'] ) );
			update_post_meta( $id, '_threadtandem_announcement_template', wp_slash( $template ) );
		}
	}
}

<?php
/** Native block-editor controls with a classic-editor fallback. */
defined( 'ABSPATH' ) || exit;

final class ThreadTandem_Editor {

	public static function hooks() {
		register_post_meta(
			'post',
			'_threadtandem_disabled',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '0',
				'sanitize_callback' => array( __CLASS__, 'sanitize_preference' ),
				'auth_callback'     => array( __CLASS__, 'can_edit_preference' ),
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'string',
						'enum'    => array( '0', '1' ),
						'default' => '0',
						'context' => array( 'edit' ),
					),
				),
			)
		);
		register_post_meta(
			'post',
			'_threadtandem_announcement_template',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => array( 'ThreadTandem_Settings', 'sanitize_announcement_template' ),
				'auth_callback'     => array( __CLASS__, 'can_edit_preference' ),
				'show_in_rest'      => array( 'schema' => array( 'type' => 'string', 'context' => array( 'edit' ) ) ),
			)
		);
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_classic' ) );
	}

	public static function routes() {
		register_rest_route(
			'threadtandem/v1',
			'/announcement-preview/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'permission_callback' => array( __CLASS__, 'can_preview' ),
				'callback'            => array( __CLASS__, 'preview' ),
				'args'                => array(
					'title'          => array( 'type' => 'string' ),
					'excerpt'        => array( 'type' => 'string' ),
					'content'        => array( 'type' => 'string' ),
					'template'       => array( 'type' => 'string' ),
					'permalink'      => array( 'type' => 'string' ),
					'featured_media' => array( 'type' => 'integer', 'minimum' => 0 ),
				),
			)
		);
	}

	public static function can_preview( $request ) {
		$id = (int) $request->get_url_params()['id'];
		return get_post_type( $id ) === 'post' && current_user_can( 'edit_post', $id );
	}

	public static function preview( $request ) {
		$id   = (int) $request->get_url_params()['id'];
		$post = clone get_post( $id );
		foreach ( array( 'title', 'excerpt', 'content' ) as $field ) {
			if ( isset( $request[ $field ] ) ) {
				$post->{ 'post_' . $field } = $request[ $field ];
			}
		}
		$thumbnail = $request['featured_media'] ?? (int) get_post_thumbnail_id( $id );
		$source    = ThreadTandem_Settings::publication_format() === 'photo' && ThreadTandem_Media::source( $post, $thumbnail );
		$binding   = get_post_meta( $id, '_threadtandem_publication', true );
		$photo     = ThreadTandem_Publisher::uses_photo( $source, $binding );
		$template  = isset( $request['template'] ) ? ThreadTandem_Settings::sanitize_announcement_template( $request['template'] ) : null;
		$url       = esc_url_raw( $request['permalink'] ?? '', array( 'http', 'https' ) );
		$message   = ThreadTandem_Publisher::announcement( $post, $photo ? 1024 : 4096, $template, $url ?: null );
		if ( is_wp_error( $message ) ) {
			return new WP_Error( $message->get_error_code(), $message->get_error_message(), array( 'status' => 400 ) );
		}
		return rest_ensure_response( $message + array( 'format' => $photo ? 'photo' : 'preview' ) );
	}

	public static function sanitize_preference( $value ) {
		return (string) $value === '1' ? '1' : '0';
	}

	public static function can_edit_preference( $allowed, $meta_key, $post_id ) {
		return current_user_can( 'edit_post', (int) $post_id );
	}

	public static function uses_native_panel( $post ) {
		return $post->post_type === 'post' && post_type_supports( 'post', 'custom-fields' )
			&& use_block_editor_for_post( $post );
	}

	public static function enqueue() {
		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== 'post' || ! post_type_supports( 'post', 'custom-fields' ) ) {
			return;
		}
		self::enqueue_script( array( 'wp-plugins', 'wp-editor', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data' ) );
	}

	public static function enqueue_classic( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$post = get_post();
		if ( $post && $post->post_type === 'post' && ! self::uses_native_panel( $post ) ) {
			self::enqueue_script( array() );
		}
	}

	private static function enqueue_script( $dependencies ) {
		wp_enqueue_script(
			'threadtandem-editor',
			plugins_url( 'assets/editor.js', THREADTANDEM_FILE ),
			array_merge( $dependencies, array( 'wp-api-fetch', 'wp-i18n' ) ),
			(string) filemtime( THREADTANDEM_DIR . 'assets/editor.js' ),
			true
		);
		$post   = get_post();
		$config = array(
			'publishingEnabled' => ! empty( ThreadTandem_Settings::get()['enabled'] ),
			'publicationUrl'    => $post ? ThreadTandem_Publisher::link( get_post_meta( $post->ID, '_threadtandem_publication', true ) ) : '',
			'defaultTemplate'   => ThreadTandem_Settings::get()['announcement_template'] ?: ThreadTandem_Settings::default_announcement_template(),
		);
		wp_add_inline_script( 'threadtandem-editor', 'window.threadtandemEditor = ' . wp_json_encode( $config ) . ';', 'before' );
		wp_set_script_translations( 'threadtandem-editor', 'threadtandem-sync-for-telegram', THREADTANDEM_DIR . 'languages' );
	}
}

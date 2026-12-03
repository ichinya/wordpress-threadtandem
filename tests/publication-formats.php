<?php
/** Both publication formats and safe updates, using real WordPress with an offline Bot API. */
require __DIR__ . '/posters.php';
add_filter( 'pre_http_request', 'threadtandem_test_http', 10, 3 );
// The preview suite ends with an intentionally uncertain send; isolate the next scenario.
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', ThreadTandem_Queue::table() ) );
$settings = ThreadTandem_Settings::get();
$fingerprint = ThreadTandem_Settings::fingerprint();
$calls_before = count( $threadtandem_test_calls );
$jobs_before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ThreadTandem_Queue::table() ) );
threadtandem_test_expect( ThreadTandem_Settings::publication_format() === 'preview', 'Existing settings default to link previews' );
$settings = ThreadTandem_Settings::sanitize( array_merge( $settings, array( 'publication_format' => 'photo' ) ) );
update_option( 'threadtandem_settings', $settings );
threadtandem_test_expect( ThreadTandem_Settings::publication_format() === 'photo' && ThreadTandem_Settings::fingerprint() === $fingerprint && ThreadTandem_Settings::ready(), 'Saving photo mode preserves the verified Telegram connection' );
$invalid = ThreadTandem_Settings::sanitize( array_merge( $settings, array( 'publication_format' => array( 'unexpected' ) ) ) );
$omitted = $settings; unset( $omitted['publication_format'] );
threadtandem_test_expect( $invalid['publication_format'] === 'photo' && ThreadTandem_Settings::sanitize( $omitted )['publication_format'] === 'photo', 'Malformed format values are rejected and omitted settings preserve the saved format' );
threadtandem_test_expect( count( $threadtandem_test_calls ) === $calls_before && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ThreadTandem_Queue::table() ) ) === $jobs_before, 'Changing formats does not enqueue or resend the archive' );
$photo_id = wp_insert_post( array( 'post_title' => 'Photo & description 🚀', 'post_excerpt' => str_repeat( '<p>Plain <b>text</b> & emoji 🚀.</p>', 90 ), 'post_status' => 'publish', 'meta_input' => array( '_thumbnail_id' => $attachment ) ) );
$photos_before = count( threadtandem_test_methods( 'sendPhoto' ) );
threadtandem_test_run();
$photos = threadtandem_test_methods( 'sendPhoto' ); $last = end( $photos );
$photo_binding = get_post_meta( $photo_id, '_threadtandem_publication', true );
threadtandem_test_expect( count( $photos ) === $photos_before + 1 && $last['params']['photo'] === 'attach://photo' && ! empty( $last['files']['photo']['data'] ) && $photo_binding['media_type'] === 'photo', 'Photo mode uploads the local featured image with a new announcement' );
threadtandem_test_expect( $last['params']['caption'] === ThreadTandem_Publisher::announcement( get_post( $photo_id ), 1024 )['text'] && ! empty( $last['params']['caption_entities'] ) && strlen( iconv( 'UTF-8', 'UTF-16LE', $last['params']['caption'] ) ) / 2 <= 1024 && ! isset( $last['params']['parse_mode'] ) && ! isset( $last['params']['link_preview_options'] ), 'Photo caption is plain text, includes the article link and fits Telegram UTF-16 limits' );
$calls_before = count( $threadtandem_test_calls ); ThreadTandem_Queue::post( $photo_id ); threadtandem_test_run();
threadtandem_test_expect( count( $threadtandem_test_calls ) === $calls_before, 'An unchanged photo job does not resend or reupload the poster' );
wp_update_post( array( 'ID' => $photo_id, 'post_excerpt' => 'Changed caption & link' ) ); threadtandem_test_run();
$captions = threadtandem_test_methods( 'editMessageCaption' ); $last = end( $captions );
threadtandem_test_expect( $last['params']['message_id'] === $photo_binding['message_id'] && ! $last['files'] && ! isset( $last['params']['parse_mode'] ), 'Caption-only changes keep the same message and do not reupload the image' );
$replacement = wp_upload_bits( 'qa-format-replacement.png', null, file_get_contents( ABSPATH . 'wp-admin/images/about-texture.png' ) );
threadtandem_test_expect( ! $replacement['error'], 'A distinct valid local PNG is available for image-only updates' );
$replacement_id = wp_insert_attachment( array( 'post_title' => 'Replacement poster', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ), $replacement['file'] );
update_post_meta( $photo_id, '_thumbnail_id', $replacement_id ); ThreadTandem_Queue::post( $photo_id ); threadtandem_test_run();
$media_edits = threadtandem_test_methods( 'editMessageMedia' ); $last = end( $media_edits );
threadtandem_test_expect( (int) $last['params']['message_id'] === $photo_binding['message_id'] && $last['files']['photo']['data'] === file_get_contents( $replacement['file'] ) && json_decode( $last['params']['media'], true )['caption_entities'][0]['type'] === 'text_link' && json_decode( $last['params']['media'], true )['caption'] === ThreadTandem_Publisher::announcement( get_post( $photo_id ), 1024 )['text'], 'Changing only the poster updates media on the same message' );
delete_post_meta( $photo_id, '_thumbnail_id' ); wp_update_post( array( 'ID' => $photo_id, 'post_excerpt' => 'Poster removed from the site' ) ); threadtandem_test_run();
$captions = threadtandem_test_methods( 'editMessageCaption' );
threadtandem_test_expect( (int) end( $captions )['params']['message_id'] === $photo_binding['message_id'] && get_post_meta( $photo_id, '_threadtandem_publication', true )['media_type'] === 'photo', 'Removing the local poster preserves an already sent photo and its discussion' );
$without = wp_insert_post( array( 'post_title' => 'No poster fallback', 'post_status' => 'publish' ) ); threadtandem_test_run();
threadtandem_test_expect( get_post_meta( $without, '_threadtandem_publication', true )['media_type'] === 'text', 'Photo mode falls back to a text link preview when no image exists' );

$settings['publication_format'] = 'preview'; update_option( 'threadtandem_settings', $settings );
$convert = wp_insert_post( array( 'post_title' => 'Convert existing preview', 'post_status' => 'publish', 'meta_input' => array( '_thumbnail_id' => $attachment ) ) ); threadtandem_test_run();
$old_binding = get_post_meta( $convert, '_threadtandem_publication', true );
$settings['publication_format'] = 'photo'; update_option( 'threadtandem_settings', $settings );
$sends_before = count( threadtandem_test_methods( 'sendMessage' ) ) + count( threadtandem_test_methods( 'sendPhoto' ) );
ThreadTandem_Queue::post( $convert ); threadtandem_test_run();
$converted = get_post_meta( $convert, '_threadtandem_publication', true );
$media_edits = threadtandem_test_methods( 'editMessageMedia' );
threadtandem_test_expect( $converted['media_type'] === 'photo' && $converted['message_id'] === $old_binding['message_id'] && (int) end( $media_edits )['params']['message_id'] === $old_binding['message_id'] && count( threadtandem_test_methods( 'sendMessage' ) ) + count( threadtandem_test_methods( 'sendPhoto' ) ) === $sends_before, 'Choosing photo mode converts an existing text message without a duplicate or a new message ID' );
$settings['publication_format'] = 'preview'; update_option( 'threadtandem_settings', $settings );
wp_update_post( array( 'ID' => $convert, 'post_excerpt' => 'Preview mode keeps the existing photo' ) ); threadtandem_test_run();
$captions = threadtandem_test_methods( 'editMessageCaption' );
threadtandem_test_expect( (int) end( $captions )['params']['message_id'] === $old_binding['message_id'] && get_post_meta( $convert, '_threadtandem_publication', true )['media_type'] === 'photo', 'Switching back to previews keeps an existing photo rather than deleting its discussion' );

$settings['publication_format'] = 'photo'; update_option( 'threadtandem_settings', $settings );
$calls_before = count( $threadtandem_test_calls );
$invalid_photo = wp_insert_post( array( 'post_title' => 'Invalid selected poster', 'post_status' => 'publish', 'meta_input' => array( '_thumbnail_id' => 999999999 ) ) ); threadtandem_test_run();
threadtandem_test_expect( threadtandem_test_job( 'post:' . $invalid_photo )->status === 'failed' && count( $threadtandem_test_calls ) === $calls_before && ! get_post_meta( $invalid_photo, '_threadtandem_publication', true ), 'An invalid selected poster fails visibly without sending an unexpected text fallback' );
update_post_meta( $invalid_photo, '_threadtandem_disabled', '1' ); ThreadTandem_Queue::post( $invalid_photo ); threadtandem_test_run();
ob_start(); ThreadTandem_Admin::render(); $format_html = ob_get_clean();
$dom = new DOMDocument(); @$dom->loadHTML( $format_html ); $xpath = new DOMXPath( $dom );
threadtandem_test_expect( $xpath->query( '//select[@name="threadtandem_settings[publication_format]"]/option' )->length === 2 && $xpath->query( '//select[@id="threadtandem-publication-format"]/option[@value="photo" and @selected]' )->length === 1, 'Settings expose exactly two formats and retain the saved selection' );

$sample = clone get_post( $photo_id );
$link = ThreadTandem_Settings::article_link_text() . "\n" . get_permalink( $sample );
$more_block = "<p>Short <b>intro</b>.</p>\n<!-- wp:more -->\n<!--more-->\n<!-- /wp:more -->\n<h2>Next section</h2>";
foreach ( array(
	'Gutenberg More'    => array( $more_block, '', 'Short intro.' ),
	'custom More label' => array( '<p>One.</p><p>Two.</p><!--more Read on-->Hidden.', '', "One.\n\nTwo." ),
	'empty intro'       => array( '<!--more-->Hidden.', '', '' ),
	'exact limit'       => array( str_repeat( 'я', 650 ) . '<!--more-->Hidden.', '', str_repeat( 'я', 650 ) ),
	'long intro'        => array( str_repeat( 'я', 651 ) . '<!--more-->Hidden.', '', str_repeat( 'я', 649 ) . '…' ),
	'no More tag'       => array( '<p>Whole post.</p>', '', 'Whole post.' ),
	'long uncut post'   => array( str_repeat( 'я', 700 ), '', str_repeat( 'я', 649 ) . '…' ),
	'manual excerpt'    => array( $more_block, 'Editor summary.', 'Editor summary.' ),
) as $case => list( $content, $manual, $expected ) ) {
	$sample->post_content = $content;
	$sample->post_excerpt = $manual;
	$message = implode( "\n\n", array_filter( array( $sample->post_title, $expected, $link ), 'strlen' ) );
	threadtandem_test_expect( ThreadTandem_Publisher::text( $sample ) === $message && ThreadTandem_Media::caption( $sample ) === $message, 'Announcement excerpt: ' . $case );
}

$preview = static function ( $id, $fields = array() ) {
	$request = new WP_REST_Request( 'POST', '/threadtandem/v1/announcement-preview/' . $id );
	$request->set_body_params( $fields );
	return rest_do_request( $request );
};
wp_set_current_user( 1 );
$draft = wp_insert_post( array( 'post_title' => 'Saved draft', 'post_status' => 'draft' ) );
$default = $preview( $draft )->get_data();
threadtandem_test_expect( $default['format'] === 'preview' && $default['text'] === ThreadTandem_Publisher::announcement( get_post( $draft ), 4096 )['text'], 'Photo mode without a poster previews the actual link fallback' );
$saved = get_post( $draft );
$unsaved = $preview( $draft, array( 'title' => 'Unsaved title', 'content' => '<p>Unsaved body</p>', 'template' => "{title}\n{excerpt}" ) );
threadtandem_test_expect( $unsaved->get_status() === 200 && strpos( $unsaved->get_data()['text'], "Unsaved title\nUnsaved body\n\n" ) === 0
	&& get_post( $draft )->post_title === $saved->post_title && ! threadtandem_test_job( 'post:' . $draft ), 'Preview uses unsaved editor fields and adds the missing URL without writing to the post or queue' );
$more_block = "<!-- wp:paragraph -->\n<p>Short <b>intro</b>.</p>\n<!-- /wp:paragraph -->\n<!-- wp:more -->\n<!--more-->\n<!-- /wp:more -->\n<h2>Next section</h2>";
$fallback = $preview( $draft, array( 'content' => $more_block ) )->get_data()['text'];
threadtandem_test_expect( strpos( $fallback, 'Short intro.' ) !== false && strpos( $fallback, 'Next section' ) === false, 'Default announcement stops at the Gutenberg More block' );
foreach ( array(
	'custom More label' => array( '<p>One.</p><p>Two.</p><!--more Read on-->Hidden.', '', "One.\n\nTwo." ),
	'empty intro'       => array( '<!--more-->Hidden.', '', '' ),
	'long intro'        => array( str_repeat( 'я', 651 ) . '<!--more-->Hidden.', '', str_repeat( 'я', 649 ) . '…' ),
	'exact limit'       => array( str_repeat( 'я', 650 ) . '<!--more-->Hidden.', '', str_repeat( 'я', 650 ) ),
	'no More tag'       => array( '<p>Whole post.</p>', '', 'Whole post.' ),
	'long uncut post'   => array( str_repeat( 'я', 700 ), '', str_repeat( 'я', 649 ) . '…' ),
	'manual excerpt'    => array( $more_block, 'Editor summary.', 'Editor summary.' ),
) as $case => list( $content, $excerpt, $expected ) ) {
	$fields = array( 'content' => $content, 'excerpt' => $excerpt, 'template' => '{excerpt}|{url}' );
	$actual = $preview( $draft, $fields )->get_data()['text'];
	threadtandem_test_expect( $actual === $expected . '|' . $preview( $draft, $fields )->get_data()['url'], 'Custom announcement excerpt: ' . $case );
}
wp_set_current_user( 0 );
threadtandem_test_expect( $preview( $draft )->get_status() === 401, 'Anonymous requests cannot preview draft announcements' );
wp_set_current_user( 1 );
$settings['announcement_template'] = "Site template {title}\n{excerpt}\n{link_label}\n{url}";
$jobs_before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ThreadTandem_Queue::table() ) );
update_option( 'threadtandem_settings', ThreadTandem_Settings::sanitize( $settings ) );
threadtandem_test_expect( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', ThreadTandem_Queue::table() ) ) === $jobs_before, 'Changing the site template never queues existing posts' );

foreach ( array( 'preview' => 'sendMessage', 'photo' => 'sendPhoto' ) as $format => $method ) {
	$settings['publication_format'] = $format;
	update_option( 'threadtandem_settings', $settings );
	$template = $format === 'photo' ? "Post template {title}\n" . str_repeat( '🚀', 270 ) . "\n{excerpt}\n{url}" : '';
	$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
	$request->set_body_params( array(
		'title' => 'Template test ' . $format, 'excerpt' => str_repeat( 'Plain text 🚀 ', 100 ),
		'status' => 'publish', 'featured_media' => $attachment,
		'meta' => array( '_threadtandem_announcement_template' => $template ),
	) );
	$response = rest_do_request( $request );
	threadtandem_test_expect( $response->get_status() === 201, 'The editor saves the template via REST for ' . $format );
	$id = $response->get_data()['id'];
	$rendered = $preview( $id )->get_data();
	threadtandem_test_run();
	$calls = threadtandem_test_methods( $method );
	$sent = end( $calls )['params'];
	$text = $sent[ $format === 'photo' ? 'caption' : 'text' ];
	threadtandem_test_expect( $rendered['format'] === $format && $rendered['text'] === $text
		&& strpos( $text, ( $template ? 'Post' : 'Site' ) . ' template Template test ' . $format ) === 0
		&& ( $format === 'photo' ? strpos( $text, $rendered['url'] ) !== false : $sent['entities'] === $rendered['entities'] )
		&& strlen( iconv( 'UTF-8', 'UTF-16LE', $text ) ) / 2 <= ( $format === 'photo' ? 1024 : 4096 )
		&& ! isset( $sent['parse_mode'] ), 'Preview and delivery match in ' . $format . ' mode with a full URL and bounded plain text' );
}

remove_filter( 'pre_http_request', 'threadtandem_test_http', 10 );
echo wp_json_encode( array( 'wordpress' => get_bloginfo( 'version' ), 'php' => PHP_VERSION, 'checks' => $threadtandem_test_checks ), JSON_PRETTY_PRINT ) . PHP_EOL;
WP_CLI::success( count( $threadtandem_test_checks ) . ' publication format checks passed.' );

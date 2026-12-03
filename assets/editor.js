( function ( wp ) {
	'use strict';

	var __ = wp.i18n.__;
	var config = window.threadtandemEditor || {};

	function previewAnnouncement( postId, data ) {
		return wp.apiFetch( { path: '/threadtandem/v1/announcement-preview/' + postId, method: 'POST', data: data } );
	}

	function previewFormat( result ) {
		return result.format === 'photo'
			? __( 'Photo with description', 'threadtandem-sync-for-telegram' )
			: __( 'Link with preview', 'threadtandem-sync-for-telegram' );
	}

	function previewText( result, link ) {
		var entity = result.entities && result.entities[ 0 ];
		if ( ! entity || entity.type !== 'text_link' ) { return [ result.text ]; }
		var end = entity.offset + entity.length;
		return [ result.text.slice( 0, entity.offset ), link( entity.url, result.text.slice( entity.offset, end ) ), result.text.slice( end ) ];
	}

	var classicButton = document.getElementById( 'threadtandem-preview-button' );
	if ( classicButton ) {
		classicButton.addEventListener( 'click', function () {
			var output = document.getElementById( 'threadtandem-announcement-preview' );
			var editor = window.tinymce && window.tinymce.get( 'content' );
			var excerpt = document.getElementById( 'excerpt' );
			var thumbnail = document.getElementById( '_thumbnail_id' );
			var permalink = document.querySelector( '#sample-permalink a' );
			classicButton.disabled = true;
			output.textContent = '';
			previewAnnouncement( document.getElementById( 'post_ID' ).value, {
				title: document.getElementById( 'title' ).value,
				excerpt: excerpt ? excerpt.value : '',
				content: editor && ! editor.isHidden() ? editor.getContent() : document.getElementById( 'content' ).value,
				template: document.getElementById( 'threadtandem-post-template' ).value,
				featured_media: thumbnail ? Math.max( 0, Number( thumbnail.value ) || 0 ) : undefined,
				permalink: permalink ? permalink.href : ''
			} ).then( function ( result ) {
				output.textContent = previewFormat( result ) + '\n\n';
				previewText( result, function ( url, label ) {
					var a = document.createElement( 'a' );
					a.href = url; a.textContent = label; a.target = '_blank'; a.rel = 'noopener noreferrer';
					return a;
				} ).forEach( function ( part ) { output.append( part ); } );
			}, function () {
				output.textContent = __( 'Could not load the announcement preview.', 'threadtandem-sync-for-telegram' );
			} ).finally( function () { classicButton.disabled = false; } );
		} );
		return;
	}

	// WordPress 6.6+ exposes document panels through wp.editor.
	var Panel = wp.editor && wp.editor.PluginDocumentSettingPanel;
	if ( ! Panel && wp.editPost ) {
		Panel = wp.editPost.PluginDocumentSettingPanel;
	}
	if ( ! Panel ) {
		return;
	}

	var el = wp.element.createElement;

	function ThreadTandemPanel() {
		var state = wp.data.useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			return {
				id: editor.getCurrentPostId(),
				postType: editor.getCurrentPostType(),
				meta: editor.getEditedPostAttribute( 'meta' ) || {},
				title: editor.getEditedPostAttribute( 'title' ) || '',
				excerpt: editor.getEditedPostAttribute( 'excerpt' ) || '',
				content: editor.getEditedPostContent(),
				thumbnail: Number( editor.getEditedPostAttribute( 'featured_media' ) ) || 0,
				permalink: editor.getPermalink() || ''
			};
		}, [] );
		var editPost = wp.data.useDispatch( 'core/editor' ).editPost;
		var previewState = wp.element.useState( null );
		var preview = previewState[0];
		var setPreview = previewState[1];

		if ( state.postType !== 'post' ) {
			return null;
		}
		var data = {
			title: state.title, excerpt: state.excerpt, content: state.content, permalink: state.permalink,
			featured_media: state.thumbnail, template: state.meta._threadtandem_announcement_template || ''
		};
		var key = JSON.stringify( [ state.id, data ] );
		var currentPreview = preview && preview.key === key ? preview : null;

		function loadPreview() {
			setPreview( { key: key, loading: true } );
			previewAnnouncement( state.id, data ).then( function ( result ) {
				setPreview( function ( pending ) {
					return pending && pending.key === key ? { key: key, result: result } : pending;
				} );
			}, function () {
				setPreview( function ( pending ) {
					return pending && pending.key === key ? { key: key, error: true } : pending;
				} );
			} );
		}

		return el(
			Panel,
			{ name: 'threadtandem-telegram', title: __( 'ThreadTandem · Telegram', 'threadtandem-sync-for-telegram' ) },
			el( wp.components.ToggleControl, {
				label: __( 'Publish to Telegram', 'threadtandem-sync-for-telegram' ),
				checked: state.meta._threadtandem_disabled !== '1',
				onChange: function ( enabled ) {
					editPost( { meta: Object.assign( {}, state.meta, { _threadtandem_disabled: enabled ? '0' : '1' } ) } );
				}
			} ),
			el( wp.components.TextareaControl, {
				label: __( 'Announcement template', 'threadtandem-sync-for-telegram' ),
				help: __( 'Leave blank to use the site template.', 'threadtandem-sync-for-telegram' ),
				placeholder: config.defaultTemplate,
				value: data.template,
				maxLength: 4096,
				onChange: function ( template ) {
					editPost( { meta: Object.assign( {}, state.meta, { _threadtandem_announcement_template: template } ) } );
				}
			} ),
			el( wp.components.Button, {
				variant: 'secondary',
				disabled: ! state.id || !! ( currentPreview && currentPreview.loading ),
				isBusy: !! ( currentPreview && currentPreview.loading ),
				onClick: loadPreview
			}, __( 'Preview announcement', 'threadtandem-sync-for-telegram' ) ),
			el( 'div', { 'aria-live': 'polite' },
				currentPreview && currentPreview.error && el( 'p', {}, __( 'Could not load the announcement preview.', 'threadtandem-sync-for-telegram' ) ),
				currentPreview && currentPreview.result && el( 'div', {},
					el( 'p', {}, previewFormat( currentPreview.result ) ),
					el( 'div', { style: { whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' } }, previewText( currentPreview.result, function ( url, label ) { return el( 'a', { key: 'article', href: url, target: '_blank', rel: 'noopener noreferrer' }, label ); } ) )
				)
			),
			! config.publishingEnabled && el( 'p', {}, __( 'Automatic publishing is disabled in ThreadTandem settings.', 'threadtandem-sync-for-telegram' ) ),
			config.publicationUrl ? el(
				'p',
				{},
				el( 'a', { href: config.publicationUrl, target: '_blank', rel: 'noopener noreferrer' }, __( 'Open publication', 'threadtandem-sync-for-telegram' ) )
			) : el( 'p', {}, __( 'No publication is linked yet.', 'threadtandem-sync-for-telegram' ) ),
			el( 'p', {}, __( 'Saving this post queues its changes in the background.', 'threadtandem-sync-for-telegram' ) )
		);
	}

	wp.plugins.registerPlugin( 'threadtandem', { render: ThreadTandemPanel } );
} )( window.wp );

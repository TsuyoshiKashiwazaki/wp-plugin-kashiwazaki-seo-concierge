/**
 * Kashiwazaki SEO Concierge — admin sandbox.
 */
( function () {
	'use strict';

	// Confirmation for irreversible actions. Bound here rather than written as an
	// inline on* attribute: a Content-Security-Policy without unsafe-inline drops
	// attribute handlers silently, which would delete history on the first click
	// with no prompt at all. Delegated from the document so forms rendered later
	// are covered too.
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form || ! form.getAttribute ) {
			return;
		}
		var message = form.getAttribute( 'data-ks-confirm' );
		if ( ! message ) {
			return;
		}
		if ( ! window.confirm( message ) ) {
			event.preventDefault();
		}
	} );

	// Everything below needs the localized config; the confirmation above must
	// not, or a failed localization would silently restore delete-without-confirm.
	if ( typeof window.ksConciergeAdmin === 'undefined' ) {
		return;
	}

	var cfg = window.ksConciergeAdmin;


	// AI tab: when the provider dropdown changes, repopulate that role's API base
	// URL and model fields with the newly selected provider's defaults, so stale
	// values from the previous provider are not left behind.
	( function () {
		var defs = cfg.providerDefaults;
		if ( ! defs ) {
			return;
		}
		[ 'embed', 'chat' ].forEach( function ( role ) {
			var sel = document.getElementById( 'ks_' + role + '_provider' );
			if ( ! sel ) {
				return;
			}
			sel.addEventListener( 'change', function () {
				var d = defs[ role ] && defs[ role ][ sel.value ];
				if ( ! d ) {
					return;
				}
				var baseField = document.getElementById( 'ks_' + role + '_api_base' );
				var modelField = document.getElementById( 'ks_' + ( 'embed' === role ? 'embeddings_model' : 'chat_model' ) );
				if ( baseField ) {
					// The default goes in the placeholder, not the value: an empty
					// field means "follow the provider default", so writing the URL
					// in would freeze today's default into the database and stop it
					// tracking future changes. Any URL the admin typed for the
					// previous provider is cleared, since it does not apply here.
					baseField.placeholder = d.base;
					baseField.value = '';
					// The "default when empty" hint under the field must follow too:
					// a custom endpoint has no default, so the hint is hidden there.
					var hint = document.querySelector( '[data-ks-default-for="' + role + '_api_base"]' );
					if ( hint ) {
						var code = hint.querySelector( 'code' );
						if ( code ) {
							code.textContent = d.base;
						}
						hint.hidden = ( '' === d.base );
					}
				}
				if ( modelField ) {
					// Assigned even when blank: a provider with no suggested model
					// must clear the box rather than leave the previous provider's
					// model name behind, which would be sent to the new endpoint.
					modelField.value = d.model;
				}
			} );
		} );
	} )();

	// AI tab: fetch the provider's current model catalogue on demand and offer
	// it as a select that fills the (still editable) model-name box. The
	// provider, base URL and key currently on the form are sent, so a provider
	// that is not saved yet can be set up without a round trip.
	( function () {
		var dimsByModel = {
			'text-embedding-3-small': 1536,
			'text-embedding-3-large': 3072,
			'text-embedding-ada-002': 1536
		};
		Array.prototype.forEach.call( document.querySelectorAll( '[data-ks-model-role]' ), function ( wrap ) {
			var role   = wrap.getAttribute( 'data-ks-model-role' );
			var input  = wrap.querySelector( 'input[type="text"]' );
			var btn    = wrap.querySelector( '.ks-model-fetch' );
			var sel    = wrap.querySelector( '.ks-model-select' );
			var status = wrap.querySelector( '.ks-model-status' );
			if ( ! input || ! btn || ! sel || ! status ) {
				return;
			}
			var provSel   = document.getElementById( 'ks_' + role + '_provider' );
			var idleLabel = btn.textContent; // Rendered by PHP, so already translated.
			function hostOf( url ) {
				try {
					return new URL( url ).host;
				} catch ( e ) {
					return url;
				}
			}
			// state: '' (plain), 'warn' (fetched, but with a caveat), 'error' (failed).
			function setStatus( text, state ) {
				status.textContent = text;
				status.classList.toggle( 'ks-error', 'error' === state );
				status.classList.toggle( 'ks-warn', 'warn' === state );
			}
			function clearList() {
				while ( sel.options.length > 1 ) {
					sel.remove( 1 );
				}
				sel.hidden = true;
				btn.textContent = idleLabel; // The label tracks whether a list is on screen.
			}
			function load( refresh ) {
				var baseEl  = document.getElementById( 'ks_' + role + '_api_base' );
				var keyEl   = document.getElementById( 'ks_' + role + '_api_key' );
				btn.disabled = true;
				setStatus( '取得中…', '' );
				var fd = new FormData();
				fd.append( 'action', 'ks_concierge_models' );
				fd.append( 'nonce', cfg.modelsNonce || '' );
				fd.append( 'role', role );
				if ( provSel ) { fd.append( 'provider', provSel.value ); }
				if ( baseEl )  { fd.append( 'api_base', baseEl.value ); }
				// Blank unless a new key was just typed; the server then uses the key
				// saved earlier for that provider, and only with that provider's base.
				if ( keyEl && keyEl.value ) { fd.append( 'api_key', keyEl.value ); }
				if ( refresh ) {
					fd.append( 'refresh', '1' );
				}
				fetch( cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( j ) {
						btn.disabled = false;
						if ( ! j || ! j.success ) {
							clearList();
							setStatus( ( j && j.data && j.data.message ) ? j.data.message : '取得に失敗しました。', 'error' );
							return;
						}
						var ids = ( j.data && j.data.models ) ? j.data.models : [];
						clearList();
						ids.forEach( function ( id ) {
							var o = document.createElement( 'option' );
							o.value = id;
							o.textContent = id;
							if ( id === input.value ) {
								o.selected = true;
							}
							sel.appendChild( o );
						} );
						if ( ! ids.length ) {
							setStatus( '使えるモデルが見つかりませんでした。', 'error' );
							return;
						}
						sel.hidden = false;
						btn.textContent = cfg.refetchLabel || idleLabel;
						var where = j.data.provider ? j.data.provider + ( j.data.base ? ' (' + hostOf( j.data.base ) + ')' : '' ) + ': ' : '';
						setStatus( where + ids.length + ' 件' + ( j.data.cached ? '（1時間以内の取得結果）' : '' ) + ( j.data.notice ? ' ' + j.data.notice : '' ), j.data.notice ? 'warn' : '' );
					} )
					.catch( function () {
						btn.disabled = false;
						clearList();
						setStatus( '通信に失敗しました。', 'error' );
					} );
			}
			btn.addEventListener( 'click', function () {
				load( ! sel.hidden );
			} );
			sel.addEventListener( 'change', function () {
				if ( ! sel.value ) {
					return;
				}
				input.value = sel.value;
				// Keep the embedding dimensions in step with a known OpenAI model so a
				// picked model cannot silently disagree with the stored vector size.
				if ( 'embed' === role && dimsByModel[ sel.value ] ) {
					var dimsEl = document.getElementById( 'ks_embeddings_dims' );
					if ( dimsEl ) {
						dimsEl.value = dimsByModel[ sel.value ];
					}
				}
			} );
			if ( provSel ) {
				provSel.addEventListener( 'change', function () {
					clearList();
					setStatus( 'サービスを変えました。「' + idleLabel + '」を押すと、このサービスのモデルを取り寄せます。', '' );
				} );
			}
		} );
	} )();

	// Chat reply icon: wire up the WordPress media library picker + URL preview.
	// NOTE: this must run BEFORE the sandbox early-return below, because the image
	// field lives on the Display tab where the sandbox elements do not exist.
	( function () {
		var imageFields = document.querySelectorAll( '[data-ks-image-field]' );
		Array.prototype.forEach.call( imageFields, function ( field ) {
			var urlInput  = field.querySelector( '.ks-image-field__url' );
			var preview   = field.querySelector( '.ks-image-field__preview' );
			var selectBtn = field.querySelector( '.ks-image-field__select' );
			var clearBtn  = field.querySelector( '.ks-image-field__clear' );
			var frame;
			if ( ! urlInput ) {
				return;
			}
			function sync() {
				var v = urlInput.value.replace( /^\s+|\s+$/g, '' );
				if ( v ) {
					preview.src = v;
					preview.style.display = '';
				} else {
					preview.removeAttribute( 'src' );
					preview.style.display = 'none';
				}
			}
			urlInput.addEventListener( 'input', sync );
			if ( selectBtn ) {
				selectBtn.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					if ( typeof window.wp === 'undefined' || ! window.wp.media ) {
						return;
					}
					if ( frame ) {
						frame.open();
						return;
					}
					frame = window.wp.media( {
						title: '回答アイコン画像を選択',
						library: { type: 'image' },
						button: { text: '選択' },
						multiple: false
					} );
					frame.on( 'select', function () {
						var att = frame.state().get( 'selection' ).first().toJSON();
						urlInput.value = att.url || '';
						sync();
					} );
					frame.open();
				} );
			}
			if ( clearBtn ) {
				clearBtn.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					urlInput.value = '';
					sync();
				} );
			}
		} );
	} )();

	var btn = document.getElementById( 'ks-sandbox-run' );
	var input = document.getElementById( 'ks-sandbox-q' );
	var result = document.getElementById( 'ks-sandbox-result' );

	if ( ! btn || ! input || ! result ) {
		return;
	}

	btn.addEventListener( 'click', function () {
		var q = ( input.value || '' ).trim();
		if ( ! q ) {
			return;
		}
		result.textContent = '…';
		var data = new FormData();
		data.append( 'action', 'ks_concierge_sandbox' );
		data.append( 'nonce', cfg.nonce );
		data.append( 'question', q );

		fetch( cfg.ajaxUrl, { method: 'POST', body: data } )
			.then( function ( res ) {
				return res.json();
			} )
			.then( function ( res ) {
				if ( ! res || ! res.success ) {
					result.textContent = ( res && res.data && res.data.message ) || 'Error';
					return;
				}
				render( res.data );
			} )
			.catch( function () {
				result.textContent = 'Error';
			} );
	} );

	function render( d ) {
		result.innerHTML = '';
		var ans = document.createElement( 'p' );
		ans.textContent = d.answer || '';
		result.appendChild( ans );

		if ( d.fallback ) {
			var fb = document.createElement( 'p' );
			fb.className = 'ks-sandbox-meta';
			fb.textContent = 'fallback: ' + ( d.source || '' );
			result.appendChild( fb );
		}

		( d.candidates || [] ).forEach( function ( c ) {
			var card = document.createElement( 'div' );
			card.className = 'ks-sandbox-card';
			var a = document.createElement( 'a' );
			a.href = c.url;
			a.target = '_blank';
			a.rel = 'noopener';
			a.textContent = c.title || c.url;
			card.appendChild( a );
			if ( c.reason ) {
				var r = document.createElement( 'div' );
				r.textContent = c.reason;
				card.appendChild( r );
			}
			var meta = document.createElement( 'div' );
			meta.className = 'ks-sandbox-meta';
			meta.textContent = ( typeof c.score === 'number' ? 'score ' + c.score.toFixed( 4 ) : '' ) + ( c.lastmod ? ' · ' + String( c.lastmod ).substring( 0, 10 ) : '' );
			card.appendChild( meta );
			result.appendChild( card );
		} );
	}

} )();

/* global BlogShare */
( function () {
	'use strict';

	var box = document.getElementById( 'blogshare-box' );
	if ( ! box || typeof BlogShare === 'undefined' ) {
		return;
	}

	var postId = box.getAttribute( 'data-post' );
	var generateBtn = document.getElementById( 'blogshare-generate' );
	var shareBtn = document.getElementById( 'blogshare-share' );
	var statusEl = document.getElementById( 'blogshare-status' );
	var spinner = box.querySelector( '.spinner' );
	var resultsEl = document.getElementById( 'blogshare-results' );
	var i18n = BlogShare.i18n;

	function checked() {
		return Array.prototype.slice.call( box.querySelectorAll( '.blogshare-account input:checked' ) );
	}

	function selectedNetworks() {
		var seen = {};
		checked().forEach( function ( input ) {
			seen[ input.getAttribute( 'data-network' ) ] = true;
		} );
		return Object.keys( seen );
	}

	function teaserBox( network ) {
		return box.querySelector( '.blogshare-teaser[data-network="' + network + '"]' );
	}

	function updateCount( network ) {
		var wrap = teaserBox( network );
		if ( ! wrap ) {
			return;
		}
		var text = wrap.querySelector( 'textarea' ).value;
		var max = BlogShare.networks[ network ] ? BlogShare.networks[ network ].max : 0;
		var count = wrap.querySelector( '.blogshare-count' );
		var len = Array.from( text ).length;
		count.textContent = len + ' / ' + max + ' ' + i18n.chars;
		count.classList.toggle( 'is-over', max && len > max );
	}

	// Show a teaser box for each selected network; enable Share when every one has text.
	function refresh() {
		var networks = selectedNetworks();
		box.querySelectorAll( '.blogshare-teaser' ).forEach( function ( wrap ) {
			var network = wrap.getAttribute( 'data-network' );
			wrap.hidden = networks.indexOf( network ) === -1;
			updateCount( network );
		} );
		var ready = networks.length > 0 && networks.every( function ( network ) {
			var wrap = teaserBox( network );
			return wrap && wrap.querySelector( 'textarea' ).value.trim() !== '';
		} );
		shareBtn.disabled = ! ready;
	}

	function busy( on, message ) {
		generateBtn.disabled = on;
		shareBtn.disabled = on;
		spinner.classList.toggle( 'is-active', on );
		statusEl.textContent = message || '';
		if ( ! on ) {
			refresh();
		}
	}

	function request( action, extra ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', BlogShare.nonce );
		body.append( 'post_id', postId );
		checked().forEach( function ( input ) {
			body.append( 'accounts[]', input.value );
		} );
		Object.keys( extra || {} ).forEach( function ( key ) {
			body.append( key, extra[ key ] );
		} );
		return fetch( BlogShare.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( json && json.data && json.data.message ? json.data.message : i18n.error );
				}
				return json.data;
			} );
	}

	box.addEventListener( 'change', function ( event ) {
		if ( event.target.matches( '.blogshare-account input' ) ) {
			refresh();
		}
	} );
	box.addEventListener( 'input', function ( event ) {
		if ( event.target.matches( '.blogshare-teaser textarea' ) ) {
			refresh();
		}
	} );

	generateBtn.addEventListener( 'click', function () {
		if ( ! checked().length ) {
			statusEl.textContent = i18n.pickAccount;
			return;
		}
		busy( true, i18n.generating );
		request( 'blogshare_generate' )
			.then( function ( data ) {
				Object.keys( data.teasers ).forEach( function ( network ) {
					var wrap = teaserBox( network );
					var item = data.teasers[ network ];
					var err = wrap.querySelector( '.blogshare-error' );
					if ( item.teaser ) {
						wrap.querySelector( 'textarea' ).value = item.teaser;
					}
					err.hidden = ! item.error;
					err.textContent = item.error || '';
				} );
				busy( false );
			} )
			.catch( function ( e ) {
				busy( false, e.message );
			} );
	} );

	shareBtn.addEventListener( 'click', function () {
		// eslint-disable-next-line no-alert -- simple confirmation before posting publicly.
		if ( ! window.confirm( i18n.confirm ) ) {
			return;
		}
		var extra = {};
		selectedNetworks().forEach( function ( network ) {
			extra[ 'teasers[' + network + ']' ] = teaserBox( network ).querySelector( 'textarea' ).value;
		} );
		busy( true, i18n.sharing );
		resultsEl.innerHTML = '';
		request( 'blogshare_share', extra )
			.then( function ( data ) {
				data.results.forEach( function ( r ) {
					var li = document.createElement( 'li' );
					li.className = r.success ? 'is-ok' : 'is-fail';
					li.appendChild( document.createTextNode( r.network + ' · ' + r.account + ': ' + ( r.success ? i18n.shared : i18n.failed + ' (' + r.error + ')' ) ) );
					if ( r.success && r.remote_url ) {
						var a = document.createElement( 'a' );
						a.href = r.remote_url;
						a.target = '_blank';
						a.rel = 'noopener';
						a.textContent = i18n.view;
						li.appendChild( document.createTextNode( ' ' ) );
						li.appendChild( a );
					}
					resultsEl.appendChild( li );
				} );
				busy( false );
			} )
			.catch( function ( e ) {
				busy( false, e.message );
			} );
	} );

	refresh();
}() );

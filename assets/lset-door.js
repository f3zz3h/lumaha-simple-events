/**
 * Door check-in page for volunteers: scan QR codes with the phone camera, or use the name list.
 *
 * Scanning uses the browser's BarcodeDetector where there is one (Chrome on Android) and the
 * bundled jsQR elsewhere (iPhones). Each good scan checks the ticket in straight away and shows a
 * full-screen green, amber or red result.
 */
( function () {
	'use strict';

	var cfg = window.lsetDoor;
	var t = cfg.i18n;
	var $ = function ( id ) {
		return document.getElementById( id );
	};

	var video = $( 'video' );
	var result = $( 'result' );
	var stream = null;
	var detector = null;
	var canvas = null;
	var busy = false; // A result is on screen or a request is running.
	var lastText = '';
	var lastAt = 0;
	var rows = [];
	var listLoaded = 0;

	function fmt( s ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return s.replace( /%(\d)\$[sd]|%[sd]/g, function ( m, n ) {
			return String( n ? args[ n - 1 ] : args[ i++ ] );
		} );
	}

	function el( tag, cls, text ) {
		var e = document.createElement( tag );
		if ( cls ) {
			e.className = cls;
		}
		if ( text !== undefined ) {
			e.textContent = text;
		}
		return e;
	}

	function post( data ) {
		var body = new URLSearchParams( data );
		return fetch( cfg.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'X-LSET-Door': cfg.csrf },
			body: body,
		} ).then( function ( r ) {
			return r.json().then( function ( j ) {
				if ( r.status === 403 && j.error === 'signed_out' ) {
					throw new Error( t.signedOut );
				}
				if ( j.count ) {
					$( 'count' ).textContent = fmt( t.count, j.count[ 0 ], j.count[ 1 ] );
				}
				return j;
			} );
		}, function () {
			throw new Error( t.offline );
		} );
	}

	/* ---------------------------------------------------------------
	 * Result screen
	 * ------------------------------------------------------------ */

	function beep( ok ) {
		try {
			if ( navigator.vibrate ) {
				navigator.vibrate( ok ? 80 : [ 200, 80, 200 ] );
			}
			var Ctx = window.AudioContext || window.webkitAudioContext;
			if ( ! Ctx ) {
				return;
			}
			beep.ctx = beep.ctx || new Ctx();
			var o = beep.ctx.createOscillator();
			var g = beep.ctx.createGain();
			o.frequency.value = ok ? 880 : 220;
			g.gain.value = 0.15;
			o.connect( g );
			g.connect( beep.ctx.destination );
			o.start();
			o.stop( beep.ctx.currentTime + ( ok ? 0.12 : 0.4 ) );
		} catch ( e ) {}
	}

	var hideTimer = null;
	function hide() {
		clearTimeout( hideTimer );
		result.className = '';
		result.textContent = '';
		busy = false;
	}

	/**
	 * @param {string} tone ok | warn | bad
	 * @param {string} big
	 * @param {Object|null} row
	 * @param {string[]} lines
	 * @param {Array} acts [label, fn, ghost?]
	 * @param {number} auto ms before it closes itself (0 = stay)
	 */
	function show( tone, big, row, lines, acts, auto ) {
		busy = true;
		result.textContent = '';
		result.className = 'show ' + tone;
		result.appendChild( el( 'p', 'big', big ) );
		if ( row ) {
			result.appendChild( el( 'p', 'who', row.name || t.noName ) );
			result.appendChild( el( 'p', 'sub', row.ticket ) );
			if ( row.by && row.by !== row.name ) {
				result.appendChild( el( 'p', 'sub', fmt( t.bookedBy, row.by ) ) );
			}
		}
		( lines || [] ).forEach( function ( l ) {
			if ( l ) {
				result.appendChild( el( 'p', 'sub', l ) );
			}
		} );
		var box = el( 'div', 'acts' );
		( acts || [] ).concat( [ [ t.next, hide ] ] ).forEach( function ( a ) {
			var b = el( 'button', 'btn' + ( a[ 2 ] ? ' btn--ghost' : '' ), a[ 0 ] );
			b.type = 'button';
			b.addEventListener( 'click', function ( ev ) {
				ev.stopPropagation();
				a[ 1 ]();
			} );
			box.appendChild( b );
		} );
		result.appendChild( box );
		beep( tone === 'ok' );
		clearTimeout( hideTimer );
		if ( auto ) {
			hideTimer = setTimeout( hide, auto );
		}
	}

	function showScan( j ) {
		var row = j.row || null;
		switch ( j.result ) {
			case 'in':
				show( 'ok', t.in, row, [], [ [ t.undo, function () {
					undo( row );
				}, true ] ], 2500 );
				break;
			case 'already':
				show( 'warn', t.already, row, [ fmt( t.alreadyAt, row.in ) ], [], 0 );
				break;
			case 'hold':
				show( 'warn', t.hold, row, [ t.holdText ], [ [ t.anyway, function () {
					scan( 'id:' + row.id, true );
				} ] ], 0 );
				break;
			case 'other':
				show( 'bad', t.other, row, [ fmt( t.otherText, j.event ) ], [], 0 );
				break;
			case 'bad':
				show( 'bad', t.bad, row, [ t.badText ], [], 0 );
				break;
			default:
				show( 'bad', t.unknown, null, [ j.code || '' ], [], 0 );
		}
		listLoaded = 0;
	}

	function scan( text, anyway ) {
		busy = true;
		var data = { op: 'scan', code: text };
		if ( anyway ) {
			// "Let in anyway" re-sends the ticket by id through the list call.
			data = { op: 'toggle', id: String( text ).slice( 3 ) };
		}
		post( data ).then( function ( j ) {
			if ( anyway ) {
				j = j.row ? { result: 'in', row: j.row } : { result: 'bad' };
			}
			showScan( j );
		} ).catch( function ( e ) {
			show( 'bad', e.message, null, [], [], 0 );
		} );
	}

	function undo( row ) {
		if ( ! window.confirm( fmt( t.undoAsk, row.name || t.noName ) ) ) {
			return;
		}
		post( { op: 'toggle', id: row.id, undo: 1 } ).then( function () {
			listLoaded = 0;
			hide();
			if ( ! $( 'pane-list' ).hidden ) {
				loadList();
			}
		} ).catch( function ( e ) {
			show( 'bad', e.message, null, [], [], 0 );
		} );
	}

	/* ---------------------------------------------------------------
	 * Camera
	 * ------------------------------------------------------------ */

	function loadJsQR() {
		return new Promise( function ( ok, fail ) {
			if ( window.jsQR ) {
				return ok();
			}
			var s = document.createElement( 'script' );
			s.src = cfg.jsqr;
			s.onload = ok;
			s.onerror = fail;
			document.head.appendChild( s );
		} );
	}

	function pickDecoder() {
		if ( 'BarcodeDetector' in window ) {
			return window.BarcodeDetector.getSupportedFormats().then( function ( f ) {
				if ( f.indexOf( 'qr_code' ) >= 0 ) {
					detector = new window.BarcodeDetector( { formats: [ 'qr_code' ] } );
				} else {
					return loadJsQR();
				}
			}, loadJsQR );
		}
		return loadJsQR();
	}

	function startCamera() {
		$( 'cam-err' ).hidden = true;
		Promise.all( [
			navigator.mediaDevices.getUserMedia( {
				video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
				audio: false,
			} ),
			pickDecoder(),
		] ).then( function ( res ) {
			stream = res[ 0 ];
			video.srcObject = stream;
			return video.play();
		} ).then( function () {
			$( 'cam-start' ).hidden = true;
			$( 'frame' ).hidden = false;
			tick();
		} ).catch( function () {
			$( 'cam-err' ).textContent = t.noCamera;
			$( 'cam-err' ).hidden = false;
		} );
	}

	function stopCamera() {
		if ( stream ) {
			stream.getTracks().forEach( function ( tr ) {
				tr.stop();
			} );
			stream = null;
		}
		$( 'cam-start' ).hidden = false;
		$( 'frame' ).hidden = true;
	}

	function found( text ) {
		var now = Date.now();
		// The same code is still in front of the camera after the result closes.
		if ( text === lastText && now - lastAt < 4000 ) {
			lastAt = now;
			return;
		}
		lastText = text;
		lastAt = now;
		scan( text, false );
	}

	function decodeFrame() {
		if ( detector ) {
			return detector.detect( video ).then( function ( codes ) {
				return codes.length ? codes[ 0 ].rawValue : '';
			} );
		}
		var w = video.videoWidth;
		var h = video.videoHeight;
		if ( ! w || ! h ) {
			return Promise.resolve( '' );
		}
		// The middle of the picture, scaled down: plenty for a phone held up to a ticket, and quick.
		var side = Math.min( w, h );
		var size = Math.min( side, 640 );
		canvas = canvas || document.createElement( 'canvas' );
		canvas.width = size;
		canvas.height = size;
		var ctx = canvas.getContext( '2d', { willReadFrequently: true } );
		ctx.drawImage( video, ( w - side ) / 2, ( h - side ) / 2, side, side, 0, 0, size, size );
		var img = ctx.getImageData( 0, 0, size, size );
		var code = window.jsQR( img.data, size, size, { inversionAttempts: 'dontInvert' } );
		return Promise.resolve( code ? code.data : '' );
	}

	function tick() {
		if ( ! stream ) {
			return;
		}
		if ( busy || document.hidden || video.readyState < 2 ) {
			setTimeout( tick, 200 );
			return;
		}
		decodeFrame().then( function ( text ) {
			if ( text ) {
				found( text );
			}
		} ).catch( function () {} ).then( function () {
			setTimeout( tick, detector ? 120 : 180 );
		} );
	}

	/* ---------------------------------------------------------------
	 * Name list
	 * ------------------------------------------------------------ */

	function norm( s ) {
		return String( s || '' ).toLowerCase().normalize( 'NFD' ).replace( /[̀-ͯ]/g, '' );
	}

	function renderList() {
		var q = norm( $( 'search' ).value ).trim();
		var ul = $( 'people' );
		ul.textContent = '';
		var shown = 0;
		rows.forEach( function ( r ) {
			if ( q && norm( r.name + ' ' + r.by + ' ' + r.ticket ).indexOf( q ) < 0 ) {
				return;
			}
			if ( shown++ > 300 ) {
				return;
			}
			var li = el( 'li', r.in ? 'done' : '' );
			var p = el( 'div', 'p' );
			p.appendChild( el( 'div', 'n', r.name || t.noName ) );
			var sub = r.ticket + ( r.by && r.by !== r.name ? ' · ' + fmt( t.bookedBy, r.by ) : '' ) + ( r.in ? ' · ' + r.in : '' );
			p.appendChild( el( 'div', 't', sub ) );
			if ( r.state === 'on-hold' ) {
				p.appendChild( el( 'div', 'hold', t.hold ) );
			}
			li.appendChild( p );
			var b = el( 'button', 'btn' + ( r.in ? ' btn--light' : '' ), r.in ? t.undo : t.checkIn );
			b.type = 'button';
			b.addEventListener( 'click', function () {
				if ( r.in ) {
					undo( r );
					return;
				}
				b.disabled = true;
				post( { op: 'toggle', id: r.id } ).then( function ( j ) {
					if ( j.row ) {
						Object.assign( r, j.row );
					}
					renderList();
				} ).catch( function ( e ) {
					b.disabled = false;
					window.alert( e.message );
				} );
			} );
			li.appendChild( b );
			ul.appendChild( li );
		} );
		if ( ! shown ) {
			ul.appendChild( el( 'li', '', t.none ) );
		}
	}

	function loadList() {
		return post( { op: 'list' } ).then( function ( j ) {
			var fresh = j.rows || [];
			listLoaded = Date.now();
			// Only redraw when something changed, so a tap during a refresh isn't lost.
			if ( JSON.stringify( fresh ) === JSON.stringify( rows ) && $( 'people' ).childNodes.length ) {
				return;
			}
			rows = fresh;
			renderList();
		} ).catch( function ( e ) {
			$( 'people' ).textContent = e.message;
		} );
	}

	/* ---------------------------------------------------------------
	 * Tabs and start-up
	 * ------------------------------------------------------------ */

	function tab( which ) {
		var list = which === 'list';
		$( 'tab-scan' ).setAttribute( 'aria-selected', String( ! list ) );
		$( 'tab-list' ).setAttribute( 'aria-selected', String( list ) );
		$( 'pane-scan' ).hidden = list;
		$( 'pane-list' ).hidden = ! list;
		if ( list ) {
			stopCamera();
			if ( Date.now() - listLoaded > 15000 ) {
				loadList();
			}
		}
	}

	$( 'tab-scan' ).addEventListener( 'click', function () {
		tab( 'scan' );
	} );
	$( 'tab-list' ).addEventListener( 'click', function () {
		tab( 'list' );
	} );
	$( 'start' ).addEventListener( 'click', startCamera );
	$( 'search' ).addEventListener( 'input', renderList );
	$( 'code-form' ).addEventListener( 'submit', function ( ev ) {
		ev.preventDefault();
		var v = $( 'code' ).value.trim();
		if ( v ) {
			$( 'code' ).value = '';
			$( 'code' ).blur();
			scan( v, false );
		}
	} );
	// Other volunteers check people in too: keep the list fresh while it's open.
	setInterval( function () {
		if ( ! $( 'pane-list' ).hidden && ! document.hidden && ! busy ) {
			loadList();
		}
	}, 20000 );

	if ( ! navigator.mediaDevices || ! navigator.mediaDevices.getUserMedia ) {
		$( 'cam-start' ).hidden = true;
		$( 'cam-err' ).textContent = t.noCamera;
		$( 'cam-err' ).hidden = false;
	}

	// Counts straight away (and the list, ready for searching).
	loadList();

	// Opened from a ticket link scanned with the phone's own camera app.
	if ( cfg.code ) {
		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', cfg.url );
		}
		scan( cfg.code, false );
	}
}() );

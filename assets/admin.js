/* Kapatagan Image Optimizer — admin screens. No dependencies. */
( function () {
	'use strict';

	var data = window.kimoData || {};
	var i18n = data.i18n || {};

	function q( sel, root ) {
		return ( root || document ).querySelector( sel );
	}

	function post( action, extra ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', data.nonce );
		Object.keys( extra || {} ).forEach( function ( k ) {
			body.append( k, extra[ k ] );
		} );
		return fetch( data.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function ( res ) {
			return res.json().then( function ( json ) {
				if ( ! res.ok || ! json || ! json.success ) {
					throw new Error( json && json.data && json.data.message ? json.data.message : 'request-failed' );
				}
				return json.data;
			} );
		} );
	}

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			setTimeout( resolve, ms );
		} );
	}

	function setText( key, text ) {
		document.querySelectorAll( '[data-kimo="' + key + '"]' ).forEach( function ( el ) {
			el.textContent = text;
		} );
	}

	/* ---------------- Library check (Overview) ---------------- */

	function updateInventory( d ) {
		setText( 'found', d.found );
		setText( 'pending', d.pending );
		setText( 'done', d.done );
		setText( 'missing', d.missing );
		var bar = q( '#kimo-inventory .kimo-progress-bar' );
		if ( bar ) {
			bar.style.width = Math.max( 0, Math.min( 100, parseInt( d.percent, 10 ) || 0 ) ) + '%';
		}
		if ( 'running' === d.status ) {
			setText( 'status-line', i18n.checking + ' ' + String( i18n.foundSoFar ).replace( '%s', d.found ) );
		}
		var ok = q( '[data-kimo="health-ok"]' );
		var stuck = q( '[data-kimo="health-stuck"]' );
		if ( ok && stuck ) {
			ok.hidden = 'stuck' === d.health;
			stuck.hidden = 'stuck' !== d.health;
		}
	}

	function runInventory() {
		var failures = 0;
		var pause = Math.max( 300, parseInt( data.pauseMs, 10 ) || 1000 );

		function step() {
			return post( 'kimo_inventory_step' ).then( function ( d ) {
				failures = 0;
				updateInventory( d );
				if ( 'running' === d.status ) {
					return wait( pause ).then( step );
				}
				setText( 'status-line', i18n.done );
				return wait( 800 ).then( function () {
					window.location.reload();
				} );
			} ).catch( function () {
				failures++;
				setText( 'status-line', i18n.retrying );
				// Back off: 10s, 20s, 40s… up to 2 minutes, then keep trying slowly.
				return wait( Math.min( 120000, 10000 * Math.pow( 2, failures - 1 ) ) ).then( step );
			} );
		}
		step();
	}

	/* ---------------- Speed test (Your server) ---------------- */

	function engineName( id ) {
		return ( data.engines && data.engines[ id ] ) || id;
	}

	function addBenchRow( tbody, r ) {
		var tr = document.createElement( 'tr' );
		var ok = ! r.error;
		var cells = [
			engineName( r.engine ),
			String( r.format ).toUpperCase(),
			ok ? Number( r.seconds ).toFixed( 2 ) + ' ' + i18n.seconds : '–',
			ok && null !== r.saving_pct ? r.saving_pct + '%' : '–',
			ok ? '' : i18n.failed
		];
		cells.forEach( function ( text, idx ) {
			var td = document.createElement( 'td' );
			td.textContent = text;
			if ( 4 === idx && ! ok ) {
				td.className = 'kimo-bad';
			}
			tr.appendChild( td );
		} );
		tbody.appendChild( tr );
	}

	function runBench( button ) {
		var status = q( '[data-kimo="bench-status"]' );
		var table = q( '[data-kimo="bench-table"]' );
		var tbody = table ? q( 'tbody', table ) : null;
		button.disabled = true;

		post( 'kimo_bench_start' ).then( function ( d ) {
			var tests = ( d && d.tests ) || [];
			if ( tbody ) {
				tbody.innerHTML = '';
				table.hidden = false;
			}
			var chain = Promise.resolve();
			tests.forEach( function ( t, idx ) {
				chain = chain.then( function () {
					if ( status ) {
						status.textContent = i18n.testing + ' ' + engineName( t.engine ) + ' → ' + String( t.format ).toUpperCase() + ' (' + ( idx + 1 ) + '/' + tests.length + ')…';
					}
					return post( 'kimo_bench_test', { engine: t.engine, format: t.format } ).then( function ( r ) {
						if ( tbody ) {
							addBenchRow( tbody, r );
						}
						return wait( 400 );
					} );
				} );
			} );
			return chain;
		} ).then( function () {
			return post( 'kimo_bench_finish' );
		} ).then( function () {
			// Tune picture quality, one format per request.
			var steps = data.calSteps || [];
			var chain = Promise.resolve();
			steps.forEach( function ( step ) {
				chain = chain.then( function () {
					if ( status ) {
						status.textContent = i18n.tuning + ' ' + String( step ).toUpperCase() + '…';
					}
					return post( 'kimo_cal_step', { step: step } );
				} );
			} );
			return chain.then( function () {
				return steps.length ? post( 'kimo_cal_finish' ) : null;
			} );
		} ).then( function () {
			if ( status ) {
				status.textContent = i18n.testDone;
			}
			window.location.reload();
		} ).catch( function () {
			if ( status ) {
				status.textContent = i18n.testFailed;
			}
			button.disabled = false;
		} );
	}

	/* ---------------- Buttons ---------------- */

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '[data-kimo-action]' ) : null;
		if ( ! btn ) {
			return;
		}
		var action = btn.getAttribute( 'data-kimo-action' );
		if ( 'restart' === action ) {
			if ( btn.getAttribute( 'data-kimo-confirm' ) && ! window.confirm( i18n.restart ) ) {
				return;
			}
			btn.disabled = true;
			post( 'kimo_inventory_restart' ).then( function () {
				window.location.reload();
			} ).catch( function () {
				btn.disabled = false;
			} );
		} else if ( 'bench' === action ) {
			runBench( btn );
		}
	} );

	if ( data.running && q( '#kimo-inventory' ) ) {
		runInventory();
	}

	/* ---------------- Upload queue (Overview) ---------------- */

	function runQueue() {
		var failures = 0;
		function step() {
			return post( 'kimo_queue_step' ).then( function ( d ) {
				failures = 0;
				setText( 'done', d.done );
				setText( 'saved', d.saved );
				if ( d.queued > 0 ) {
					setText( 'queue-line', i18n.queueWorking );
					return wait( Math.max( 300, parseInt( data.pauseMs, 10 ) || 1000 ) ).then( step );
				}
				setText( 'queue-line', i18n.queueDone );
				return null;
			} ).catch( function () {
				failures++;
				if ( failures > 6 ) {
					return null;
				}
				return wait( 10000 * failures ).then( step );
			} );
		}
		step();
	}

	if ( data.queued && q( '#kimo-queue' ) ) {
		runQueue();
	}

	/* ---------------- Optimize library ---------------- */

	var bulkBox = q( '#kimo-bulk' );
	var bulkLoop = false;

	function updateBulk( d ) {
		bulkBox.setAttribute( 'data-status', d.status );
		setText( 'bulk-line', d.line );
		setText( 'bulk-current', d.current || '' );
		var skip = q( '[data-kimo-bulk="skip"]', bulkBox );
		if ( skip ) {
			skip.hidden = ! d.current;
			skip.disabled = false;
		}
		setText( 'bulk-eta', d.eta );
		setText( 'bulk-done', d.done );
		setText( 'bulk-remaining', d.remaining );
		setText( 'bulk-saved', d.saved );
		var bar = q( '[data-kimo="bulk-bar"]' );
		if ( bar ) {
			bar.style.width = d.percent + '%';
		}
		var start = q( '[data-kimo-bulk="start"]', bulkBox );
		var pause = q( '[data-kimo-bulk="pause"]', bulkBox );
		start.disabled = 'running' === d.status || 'done' === d.status;
		pause.disabled = 'running' !== d.status;
		if ( 'paused' === d.status ) {
			start.textContent = start.getAttribute( 'data-resume' ) || start.textContent;
		}
	}

	function runBulk() {
		if ( bulkLoop ) {
			return;
		}
		bulkLoop = true;
		var failures = 0;
		function step() {
			if ( 'running' !== bulkBox.getAttribute( 'data-status' ) ) {
				bulkLoop = false;
				return;
			}
			post( 'kimo_bulk_step' ).then( function ( d ) {
				failures = 0;
				// The user paused while this step ran: show the paused state, not this late reply.
				if ( 'paused' === bulkBox.getAttribute( 'data-status' ) ) {
					bulkLoop = false;
					return post( 'kimo_bulk_pause' ).then( updateBulk );
				}
				updateBulk( d );
				if ( 'running' === d.status ) {
					return wait( Math.max( data.pauseMs || 1000, d.delayMs || 0 ) ).then( step );
				}
				bulkLoop = false;
			} ).catch( function () {
				failures++;
				setText( 'bulk-eta', i18n.retrying );
				wait( Math.min( 60000, 5000 * failures ) ).then( step );
			} );
		}
		step();
	}

	if ( bulkBox ) {
		var startBtn = q( '[data-kimo-bulk="start"]', bulkBox );
		startBtn.setAttribute( 'data-resume', i18n.resume );
		bulkBox.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '[data-kimo-bulk]' );
			if ( ! btn ) {
				return;
			}
			var what = btn.getAttribute( 'data-kimo-bulk' );
			btn.disabled = true;
			if ( 'skip' === what ) {
				post( 'kimo_bulk_skip' ).then( updateBulk ).catch( function () {
					btn.disabled = false;
				} );
				return;
			}
			if ( 'pause' === what ) {
				bulkBox.setAttribute( 'data-status', 'paused' );
			}
			post( 'start' === what ? 'kimo_bulk_start' : 'kimo_bulk_pause' ).then( function ( d ) {
				updateBulk( d );
				if ( 'running' === d.status ) {
					runBulk();
				}
			} ).catch( function () {
				btn.disabled = false;
			} );
		} );
		if ( 'running' === bulkBox.getAttribute( 'data-status' ) ) {
			runBulk();
		}
	}

	/* ---------------- Delete all backups (Overview) ---------------- */

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '[data-kimo-delete-backups]' ) : null;
		if ( ! btn || ! window.confirm( btn.getAttribute( 'data-confirm' ) ) ) {
			return;
		}
		btn.disabled = true;
		var total = 0;
		function step() {
			setText( 'backups-status', i18n.deletingBackups + ' ' + total );
			post( 'kimo_backups_delete' ).then( function ( d ) {
				total += d.deleted;
				setText( 'backups-left', d.left );
				if ( d.more ) {
					return wait( 300 ).then( step );
				}
				setText( 'backups-status', i18n.backupsDeleted );
			} ).catch( function () {
				setText( 'backups-status', i18n.retrying );
				wait( 5000 ).then( step );
			} );
		}
		step();
	} );

	/* ---------------- Restore all (Optimize library) ---------------- */

	var restoreBox = q( '#kimo-restore' );
	var restoreLoop = false;

	function updateRestore( d ) {
		restoreBox.setAttribute( 'data-status', d.status );
		setText( 'restore-line', d.line );
		var start = q( '[data-kimo-restore="start"]', restoreBox );
		var pause = q( '[data-kimo-restore="pause"]', restoreBox );
		start.disabled = 'running' === d.status || d.left < 1;
		pause.disabled = 'running' !== d.status;
		if ( 'paused' === d.status ) {
			start.textContent = i18n.resumeRestore;
		}
	}

	function runRestore() {
		if ( restoreLoop ) {
			return;
		}
		restoreLoop = true;
		function step() {
			if ( 'running' !== restoreBox.getAttribute( 'data-status' ) ) {
				restoreLoop = false;
				return;
			}
			post( 'kimo_restore_all', { do: 'step' } ).then( function ( d ) {
				if ( 'paused' === restoreBox.getAttribute( 'data-status' ) ) {
					restoreLoop = false;
					return;
				}
				updateRestore( d );
				if ( 'running' === d.status ) {
					return wait( 500 ).then( step );
				}
				restoreLoop = false;
				if ( 'done' === d.status ) {
					window.location.reload();
				}
			} ).catch( function () {
				wait( 5000 ).then( step );
			} );
		}
		step();
	}

	if ( restoreBox ) {
		restoreBox.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest( '[data-kimo-restore]' );
			if ( ! btn ) {
				return;
			}
			var what = btn.getAttribute( 'data-kimo-restore' );
			if ( 'start' === what && btn.getAttribute( 'data-confirm' ) && 'paused' !== restoreBox.getAttribute( 'data-status' ) && ! window.confirm( btn.getAttribute( 'data-confirm' ) ) ) {
				return;
			}
			btn.disabled = true;
			if ( 'pause' === what ) {
				restoreBox.setAttribute( 'data-status', 'paused' );
			}
			post( 'kimo_restore_all', { do: what } ).then( function ( d ) {
				if ( 'cancel' === what ) {
					window.location.reload();
					return;
				}
				updateRestore( d );
				if ( 'running' === d.status ) {
					runRestore();
				}
			} ).catch( function () {
				btn.disabled = false;
			} );
		} );
		if ( 'running' === restoreBox.getAttribute( 'data-status' ) ) {
			runRestore();
		}
	}

	/* ---------------- Page check (Overview) ---------------- */

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '[data-kimo-check]' ) : null;
		if ( ! btn ) {
			return;
		}
		var out = q( '[data-kimo="check-out"]' );
		var url = q( '#kimo-check-url' ).value;
		btn.disabled = true;
		out.textContent = i18n.checking2;
		post( 'kimo_check_page', { url: url } ).then( function ( d ) {
			out.textContent = '';
			d.lines.forEach( function ( line ) {
				var p = document.createElement( 'p' );
				p.textContent = line;
				out.appendChild( p );
			} );
		} ).catch( function ( err ) {
			out.textContent = err && err.message && 'request-failed' !== err.message ? err.message : i18n.checkFailed;
		} ).then( function () {
			btn.disabled = false;
		} );
	} );

	/* ---------------- Settings: confirm turning backups off ---------------- */

	document.addEventListener( 'change', function ( e ) {
		var el = e.target;
		if ( el && 'kimo-hours' === el.id ) {
			var range = q( '.kimo-hours-range' );
			if ( range ) {
				range.hidden = 'custom' !== el.value;
			}
		}
		if ( el && el.matches && el.matches( 'input[data-kimo-confirm-off]' ) && ! el.checked ) {
			if ( ! window.confirm( i18n.backupsOff ) ) {
				el.checked = true;
			}
		}
	} );
}() );

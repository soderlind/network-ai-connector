( () => {
	'use strict';

	document.querySelectorAll( 'details.nac-connector' ).forEach( ( connector ) => {
		const summary = connector.querySelector( 'summary' );
		const form = connector.querySelector( 'form' );
		if ( ! summary || ! form ) {
			console.error( 'Network AI Connector could not initialize a connector control.' );
			return;
		}

		const updateExpanded = () => {
			summary.setAttribute( 'aria-expanded', String( connector.open ) );
			if ( ! connector.open ) {
				form.reset();
			}
		};

		summary.setAttribute( 'role', 'button' );
		connector.addEventListener( 'toggle', updateExpanded );
		updateExpanded();
		connector.classList.add( 'nac-connector--enhanced' );
	} );

	// Fills in the form with values from the provider. Nothing is saved until the form is submitted.
	document.querySelectorAll( '.nac-connector__detect' ).forEach( ( detect ) => {
		const form = detect.closest( 'form' );
		const button = detect.querySelector( 'button' );
		const status = detect.querySelector( '[role="status"]' );
		const label = button.textContent;
		let request = null;

		const setBusy = ( busy ) => {
			button.textContent = busy ? button.dataset.busyLabel : label;
			button.setAttribute( 'aria-disabled', String( busy ) );
		};
		const showStatus = ( message, isError ) => {
			status.textContent = message;
			status.classList.toggle( 'is-error', isError );
		};
		const fill = ( configuration ) => {
			Object.entries( configuration ).forEach( ( [ name, value ] ) => {
				if ( Array.isArray( value ) ) {
					form.querySelectorAll( `[name="configuration[${ name }][]"]` ).forEach( ( input ) => {
						input.checked = value.includes( input.value );
					} );
					return;
				}
				const input = form.elements.namedItem( `configuration[${ name }]` );
				if ( input ) {
					input.value = value;
				}
			} );
		};

		button.addEventListener( 'click', async () => {
			if ( request || ! form.reportValidity() ) {
				return;
			}
			const current = new AbortController();
			request = current;
			setBusy( true );
			showStatus( '', false );
			const body = new FormData( form );
			body.set( 'operation', 'detect' );
			try {
				const response = await fetch( form.action, { method: 'POST', body, credentials: 'same-origin', signal: current.signal } );
				const { success, data } = await response.json();
				if ( request !== current ) {
					return;
				}
				if ( success ) {
					fill( data.configuration );
				}
				showStatus( data.message, ! success );
			} catch ( error ) {
				if ( request === current ) {
					showStatus( detect.dataset.error, true );
				}
			} finally {
				if ( request === current ) {
					request = null;
					setBusy( false );
				}
			}
		} );

		const stop = ( message ) => {
			request?.abort();
			request = null;
			setBusy( false );
			showStatus( message, false );
		};
		// The answer belongs to the values that were sent, so it must not overwrite newer ones.
		form.addEventListener( 'input', () => {
			if ( request ) {
				stop( detect.dataset.changed );
			}
		} );
		form.addEventListener( 'reset', () => stop( '' ) );
		detect.hidden = false;
	} );

	document.querySelectorAll( '.nac-connector__plugin-form' ).forEach( ( form ) => {
		form.addEventListener( 'submit', ( event ) => {
			const button = form.querySelector( 'button[type="submit"]' );
			if ( form.dataset.busy ) {
				event.preventDefault();
				return;
			}
			form.dataset.busy = 'true';
			if ( button ) {
				button.textContent = button.dataset.busyLabel || button.textContent;
				button.setAttribute( 'aria-disabled', 'true' );
				button.classList.add( 'is-busy' );
			}
		} );
	} );
} )();

/* The Parcels box on the order screen: every button sends one small request and shows the box it gets back. */
( function () {
	const box = document.querySelector( '.parceleta-box' );
	if ( ! box ) {
		return;
	}
	const settings = window.parceletaOrder;

	async function send( button ) {
		const part = button.closest( '.parceleta-parcel, .parceleta-add' );
		const body = new FormData();
		body.set( 'action', 'parceleta_order' );
		body.set( '_ajax_nonce', settings.nonce );
		body.set( 'order', settings.order );
		body.set( 'do', button.dataset.do );
		body.set( 'row', part.dataset.row || '' );
		if ( button.dataset.do === 'add' || button.dataset.do === 'carrier' ) {
			part.querySelectorAll( '[data-field]' ).forEach( ( input ) => body.set( input.dataset.field, input.value ) );
		}
		box.setAttribute( 'aria-busy', 'true' );
		box.querySelectorAll( 'button' ).forEach( ( b ) => ( b.disabled = true ) );
		try {
			const answer = await ( await fetch( settings.url, { method: 'POST', body, credentials: 'same-origin' } ) ).json();
			if ( ! answer.success ) {
				throw new Error();
			}
			box.innerHTML = answer.data;
		} catch {
			window.alert( settings.failed );
			box.querySelectorAll( 'button' ).forEach( ( b ) => ( b.disabled = false ) );
		}
		box.removeAttribute( 'aria-busy' );
	}

	box.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button[data-do]' );
		if ( button ) {
			void send( button );
		}
	} );
	// Enter would save the whole order.
	box.addEventListener( 'keydown', ( event ) => {
		if ( event.key === 'Enter' && event.target.matches( 'input' ) ) {
			event.preventDefault();
			void send( event.target.closest( '.parceleta-add, details' ).querySelector( 'button' ) );
		}
	} );
} )();

( () => {
	'use strict';

	const SDK = 'https://js.paystack.co/v2/inline.js';

	class PaystackWidget {

		#sdk = null;

        /**
         * 
         * @param {Object} config 
         * @param {CheckoutSession} checkout 
         */
		async open( config, checkout ) {
			await this.#load(); // A rejection reaches checkout.errored().

			new window.PaystackPop().resumeTransaction( config.access_code, {
				onSuccess: ( tx ) => checkout.succeeded( { transaction_id: String( tx.transaction ) } ),
				onCancel: () => checkout.dismissed(),
				onError: ( error ) => checkout.errored( error ),
			} );
		}

		#load() {
			if ( 'function' === typeof window.PaystackPop ) {
				return Promise.resolve();
			}

			this.#sdk ??= new Promise( ( resolve, reject ) => {
				const script   = document.createElement( 'script' );
				script.src     = SDK;
				script.onload  = () => resolve();
				script.onerror = () => {
					this.#sdk = null;
					script.remove();
					reject( new Error( 'Paystack could not be loaded.' ) );
				};
				document.head.appendChild( script );
			} );

			return this.#sdk;
		}
	}

	window.smliserCheckout?.register( 'paystack', PaystackWidget );
} )();
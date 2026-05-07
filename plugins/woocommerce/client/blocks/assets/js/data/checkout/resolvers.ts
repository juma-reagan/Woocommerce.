/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { dispatch } from '@wordpress/data';
import type { CartResponse, CheckoutResponseSuccess } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import { isEditor } from '../utils/is-editor';
import { STORE_KEY } from './constants';
import { CART_STORE_KEY } from '../cart';
import type { CheckoutDispatchFromMap } from './index';

const previewCheckoutData: CheckoutResponseSuccess = {
	order_id: 1,
	customer_id: 0,
	billing_address: {} as CheckoutResponseSuccess[ 'billing_address' ],
	shipping_address: {} as CheckoutResponseSuccess[ 'shipping_address' ],
	customer_note: '',
	extensions: {},
	order_key: '',
	payment_method: '',
	payment_result: {
		payment_details: {},
		payment_status: 'success',
		redirect_url: '',
	},
	status: 'draft',
};

/**
 * Resolver for checkout data. Skipped when state is already hydrated.
 */
export const getCheckoutData =
	() =>
	async ( {
		dispatch: checkoutDispatch,
		select,
	}: {
		dispatch: CheckoutDispatchFromMap;
		select: ( key: typeof STORE_KEY ) => {
			getOrderId: () => number;
		};
	} ) => {
		if ( isEditor() ) {
			checkoutDispatch.receiveCheckoutData( previewCheckoutData );
			return;
		}

		if ( select( STORE_KEY ).getOrderId() > 0 ) {
			return;
		}

		if ( ! document.cookie.includes( 'woocommerce_cart_hash' ) ) {
			return;
		}

		try {
			const response = await apiFetch<
				CheckoutResponseSuccess & {
					__experimentalCart?: CartResponse;
				}
			>( {
				path: '/wc/store/v1/checkout?__experimental_calc_totals=true',
				method: 'GET',
				cache: 'no-store',
			} );

			if ( response ) {
				checkoutDispatch.receiveCheckoutData( response );

				if ( response.__experimentalCart ) {
					dispatch( CART_STORE_KEY ).receiveCartContents(
						response.__experimentalCart
					);
				}
			}
		} catch ( error ) {
			// eslint-disable-next-line no-console
			console.log( 'Checkout data fetch failed:', error );
		}
	};

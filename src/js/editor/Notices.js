/**
 * Accessible sidebar notices.
 */

import { Notice } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';

export function Notices( {
	error,
	success,
	onDismissError,
	onDismissSuccess,
} ) {
	const notice = useRef();

	useEffect( () => {
		if ( ( error || success ) && notice.current ) {
			notice.current.focus();
		}
	}, [ error, success ] );

	if ( ! error && ! success ) {
		return null;
	}

	const status = error ? 'error' : 'success';
	const message = error?.message || success;

	return (
		<div
			ref={ notice }
			tabIndex="-1"
			role={ error ? 'alert' : 'status' }
			aria-live={ error ? 'assertive' : 'polite' }
		>
			<Notice
				status={ status }
				isDismissible
				onRemove={ error ? onDismissError : onDismissSuccess }
			>
				{ message }
			</Notice>
		</div>
	);
}

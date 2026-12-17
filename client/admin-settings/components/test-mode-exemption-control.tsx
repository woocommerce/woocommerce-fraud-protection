import { CheckboxControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { help } from '@wordpress/icons';
import { Stack } from '@wordpress/ui';

import { InfoPopover } from '../../components/info-popover';

type TestModeExemptionControlProps = {
	checked: boolean;
	// Whether automatic blocking is turned on in the form. The exemption only
	// applies to automatic blocking, so it can't be changed while that is off.
	automaticProtection: boolean;
	disabled: boolean;
	onChange: ( value: boolean ) => void;
};

// The help text opens from a "?" button next to the checkbox, like the help tips
// of the standard WooCommerce settings. The button stays enabled while the
// checkbox is disabled, so it can explain why.
export function TestModeExemptionControl( {
	checked,
	automaticProtection,
	disabled,
	onChange,
}: TestModeExemptionControlProps ) {
	return (
		<Stack
			className="wc-fraud-protection-settings__test-mode-control"
			direction="row"
			align="center"
			gap="xs"
		>
			<CheckboxControl
				__nextHasNoMarginBottom
				id="test-mode-exemption-checkbox"
				// Nothing is blocked automatically while automatic blocking is
				// off, so show the exemption unchecked then, but keep its value.
				checked={ automaticProtection && checked }
				disabled={ disabled || ! automaticProtection }
				onChange={ onChange }
				label={ __(
					"Don't block payments automatically in test mode",
					'woocommerce-fraud-protection'
				) }
			/>
			<InfoPopover
				icon={ help }
				iconSize={ 20 }
				side="top"
				className="wc-fraud-protection-settings__help-tip"
				popupClassName="wc-fraud-protection-settings__help-tip-popover"
				ariaLabel={ __(
					'Help for not blocking payments in test mode',
					'woocommerce-fraud-protection'
				) }
				title={ __(
					"Don't block payments automatically in test mode",
					'woocommerce-fraud-protection'
				) }
			>
				<p>
					{ __(
						'Flagged payment attempts made while the payment method is in test mode are allowed, so you can run automated checkout tests. Block rules still apply. Works with WooPayments, Stripe, PayPal Payments, Square, and other payment methods that report test mode.',
						'woocommerce-fraud-protection'
					) }
				</p>
				{ ! automaticProtection && (
					<p>
						{ __(
							'Turn on automatic blocking to change this setting.',
							'woocommerce-fraud-protection'
						) }
					</p>
				) }
			</InfoPopover>
		</Stack>
	);
}

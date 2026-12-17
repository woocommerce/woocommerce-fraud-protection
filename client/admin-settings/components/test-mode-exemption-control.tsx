import { CheckboxControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { help, Icon } from '@wordpress/icons';
import { Popover, Stack } from '@wordpress/ui';

type TestModeExemptionControlProps = {
	checked: boolean;
	// Whether automatic blocking is turned on in the form. The exemption only
	// applies to automatic blocking, so it can't be changed while that is off.
	automaticProtection: boolean;
	disabled: boolean;
	onChange: ( value: boolean ) => void;
};

// The help text opens from a "?" button next to the checkbox, like the help tips
// of the standard WooCommerce settings. It's a Popover, not a Tooltip, so the
// text is reachable by keyboard, touch, and screen readers too. The button stays
// enabled while the checkbox is disabled, so it can explain why.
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
			<Popover.Root>
				<Popover.Trigger
					openOnHover
					render={
						<button
							type="button"
							className="wc-fraud-protection-settings__help-tip"
							aria-label={ __(
								'Help for not blocking payments in test mode',
								'woocommerce-fraud-protection'
							) }
						>
							<Icon
								icon={ help }
								size={ 20 }
								fill="currentColor"
								aria-hidden="true"
							/>
						</button>
					}
				/>
				<Popover.Popup
					className="wc-fraud-protection-settings__help-tip-popover"
					positioner={
						<Popover.Positioner side="top" sideOffset={ 8 } />
					}
				>
					<Popover.Title className="screen-reader-text">
						{ __(
							"Don't block payments automatically in test mode",
							'woocommerce-fraud-protection'
						) }
					</Popover.Title>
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
				</Popover.Popup>
			</Popover.Root>
		</Stack>
	);
}

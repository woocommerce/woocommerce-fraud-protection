import type { ReactNode } from 'react';

import { InfoPopover } from '../components/info-popover';

type OutcomeInfoProps = {
	ariaLabel: string;
	title: string;
	children: ReactNode;
};

// The info button that explains a payment attempt's outcome.
export function OutcomeInfo( props: OutcomeInfoProps ) {
	return (
		<InfoPopover
			{ ...props }
			className="wc-fraud-protection-checkout-attempts__outcome-info"
			popupClassName="wc-fraud-protection-checkout-attempts__outcome-popover"
		/>
	);
}

import type { ReactNode } from 'react';
import { Popover } from '@wordpress/ui';
import { Icon, info } from '@wordpress/icons';

import './info-popover.scss';

type InfoPopoverProps = {
	// Accessible name of the icon button that opens the popover.
	ariaLabel: string;
	// Name of the popover, for screen readers.
	title: string;
	children: ReactNode;
	icon?: JSX.Element;
	iconSize?: number;
	side?: 'top' | 'bottom';
	// Extra classes for page-specific styles of the button and the popover.
	className?: string;
	popupClassName?: string;
};

// An icon button that shows an explanation on hover, focus, or click.
//
// This is a Popover, not a Tooltip: its content, including any link, is
// reachable by keyboard, touch, and screen readers, which a tooltip's is not.
export function InfoPopover( {
	ariaLabel,
	title,
	children,
	icon = info,
	iconSize = 24,
	side = 'bottom',
	className = '',
	popupClassName = '',
}: InfoPopoverProps ) {
	return (
		<Popover.Root>
			<Popover.Trigger
				openOnHover
				render={
					<button
						type="button"
						className={ `wc-fraud-protection-info-popover__trigger ${ className }`.trim() }
						aria-label={ ariaLabel }
					>
						<Icon
							icon={ icon }
							size={ iconSize }
							fill="currentColor"
							aria-hidden="true"
						/>
					</button>
				}
			/>
			<Popover.Popup
				className={ `wc-fraud-protection-info-popover ${ popupClassName }`.trim() }
				positioner={
					<Popover.Positioner side={ side } sideOffset={ 8 } />
				}
			>
				<Popover.Title className="screen-reader-text">
					{ title }
				</Popover.Title>
				{ children }
			</Popover.Popup>
		</Popover.Root>
	);
}

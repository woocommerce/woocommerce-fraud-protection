import '@testing-library/jest-dom';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router-dom';

import apiFetch from '@wordpress/api-fetch';
import {
	createReduxStore,
	createRegistry,
	RegistryProvider,
} from '@wordpress/data';

import { FraudProtectionSettingsPage } from '../../client/admin-settings/settings-page';
import {
	type Performance,
	settingsStore,
} from '../../client/admin-settings/data/store';
import { rulesStore } from '../../client/admin-settings/data/rules-store';

const mockCreateSuccessNotice = jest.fn();
const mockSettingsHistory = { block: jest.fn( () => jest.fn() ) };
function mockGetNewPath( query: { page: string; tab: string }, path: string ) {
	const route = new URLSearchParams( query );
	if ( path !== '/' ) {
		route.set( 'path', path );
	}

	return `/wp-admin/admin.php?${ route.toString() }`;
}
const noticesStore = createReduxStore( 'core/notices', {
	reducer: ( state = null ) => state,
	actions: {
		createSuccessNotice: (
			content: string,
			options: { type: 'snackbar' }
		) => {
			mockCreateSuccessNotice( content, options );
			return { type: 'CREATE_SUCCESS_NOTICE' };
		},
	},
} );

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

jest.mock( '@wordpress/notices', () => ( {
	store: { name: 'core/notices' },
} ) );

jest.mock( '@woocommerce/navigation', () => ( {
	getHistory: () => mockSettingsHistory,
	getNewPath: mockGetNewPath,
} ) );

const mockedApiFetch = apiFetch as jest.MockedFunction< typeof apiFetch >;
const settingsFetchCount = () =>
	mockedApiFetch.mock.calls.filter(
		( [ options ] ) =>
			( options as { path?: string } )?.path ===
			'/wc-admin/fraud-protection/settings'
	).length;

const zeroPerformance: Performance = {
	flagged_by_fraud_prevention: 0,
	blocked_automatically: 0,
	allowed_by_rules: 0,
	blocked_by_rules: 0,
};

const settingsResponse = (
	automaticProtection: boolean,
	performance: Performance = zeroPerformance,
	optedOut = false,
	testModeExemption = false
) => ( {
	automatic_protection: automaticProtection,
	automatic_protection_opted_out: optedOut,
	automatic_protection_enabled_at: automaticProtection
		? '2026-04-20T00:00:00'
		: null,
	test_mode_exemption: testModeExemption,
	performance,
} );

const AUTOMATIC_BLOCKING_LABEL = 'Block flagged payment attempts automatically';
const TEST_MODE_EXEMPTION_LABEL =
	"Don't block payments automatically in test mode";

const performanceWithFlagged = ( flaggedByFraudPrevention: number ) => ( {
	...zeroPerformance,
	flagged_by_fraud_prevention: flaggedByFraudPrevention,
} );

// Waits for the visible copy, because an earlier test's live region can already
// hold the same text.
const findVisibleText = async ( text: string ) => {
	let visibleMatches: HTMLElement[] = [];
	await waitFor( () => {
		visibleMatches = screen
			.getAllByText( text, { exact: true } )
			.filter( ( element ) => ! element.hasAttribute( 'aria-live' ) );
		expect( visibleMatches ).toHaveLength( 1 );
	} );

	return visibleMatches[ 0 ];
};

// Records the router location after each navigation the page triggers, so a
// test can assert whether an action led away from the settings page.
const lastLocation = jest.fn();
function LocationSpy() {
	lastLocation( useLocation() );
	return null;
}
const currentLocation = () => lastLocation.mock.lastCall?.[ 0 ];
const expectRulesRoute = () => {
	const location = currentLocation();
	expect( location.pathname ).toBe( '/wp-admin/admin.php' );
	expect( location.search ).toBe(
		'?page=wc-settings&tab=woocommerce_fraud_protection&path=%2Frules'
	);
};

const renderSettings = () => {
	const registry = createRegistry();
	registry.register( settingsStore );
	registry.register( rulesStore );
	registry.register( noticesStore );

	return render(
		<MemoryRouter>
			<RegistryProvider value={ registry }>
				<FraudProtectionSettingsPage />
				<LocationSpy />
			</RegistryProvider>
		</MemoryRouter>
	);
};

describe( 'FraudProtectionSettingsPage', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
		mockCreateSuccessNotice.mockReset();
		mockSettingsHistory.block.mockClear();
		window.history.replaceState( {}, '', '/' );
	} );

	it( 'shows the Rules card controls without a rule count', async () => {
		mockedApiFetch.mockResolvedValueOnce( settingsResponse( false ) );
		renderSettings();

		const rulesCard = (
			await screen.findByRole( 'heading', { name: 'Custom rules' } )
		).closest( 'section' );
		const performanceCard = screen
			.getByRole( 'heading', { name: 'Payment activity' } )
			.closest( 'section' );
		expect( rulesCard ).not.toBeNull();
		expect( performanceCard ).not.toBeNull();
		expect( rulesCard?.nextElementSibling ).toBe( performanceCard );
		const rules = within( rulesCard as HTMLElement );

		expect(
			rules.getByText( /Always allow or block payment activity/ )
		).toHaveTextContent(
			"Always allow or block payment activity from specific IP or email addresses. Custom rules override automatic blocking, and still apply when it's off. If a payment attempt matches both an allow and a block rule, it's allowed. Learn when to use custom rules"
		);
		expect(
			rules.getByRole( 'link', {
				name: 'Learn when to use custom rules',
			} )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/fraud-protection/'
		);
		expect(
			rules.getByRole( 'button', { name: 'Create rule' } )
		).toBeVisible();
		expect(
			rules.getByRole( 'link', { name: 'View rules' } )
		).toBeVisible();
		expect( rules.queryByText( /^\d+ rules?$/ ) ).not.toBeInTheDocument();
	} );

	it( 'creates a rule from the Rules card and moves to the rules page', async () => {
		mockedApiFetch
			.mockResolvedValueOnce( settingsResponse( false ) )
			.mockResolvedValueOnce( {
				id: 18,
				action: 'allow',
				type: 'email',
				value: 'card@example.com',
				created_at: '2026-09-15T12:00:00Z',
				updated_at: null,
			} );
		renderSettings();

		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Create rule' } )
		);
		const drawer = await screen.findByRole( 'dialog', {
			name: 'Create rule',
		} );
		// The drawer opens here, on the settings page.
		expect( currentLocation().pathname ).toBe( '/' );
		await userEvent.type(
			within( drawer ).getByLabelText( 'Value' ),
			'card@example.com'
		);
		await userEvent.click(
			within( drawer ).getByRole( 'button', { name: 'Create rule' } )
		);

		await waitFor( () =>
			expect(
				screen.queryByRole( 'dialog', { name: 'Create rule' } )
			).not.toBeInTheDocument()
		);
		expect( mockedApiFetch ).toHaveBeenNthCalledWith( 2, {
			path: '/wc-admin/fraud-protection/rules',
			method: 'POST',
			data: {
				action: 'allow',
				type: 'email',
				value: 'card@example.com',
				origin: 'rules',
			},
		} );
		expect( mockCreateSuccessNotice ).toHaveBeenCalledWith(
			'Rule created.',
			{ type: 'snackbar' }
		);
		// The saved rule leads to the rules list, where it now appears.
		expectRulesRoute();
	} );

	it( 'stays on the settings page when rule creation is cancelled or fails', async () => {
		mockedApiFetch
			.mockResolvedValueOnce( settingsResponse( false ) )
			.mockRejectedValueOnce( { message: 'The exact create error.' } );
		renderSettings();

		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Create rule' } )
		);
		let drawer = await screen.findByRole( 'dialog', {
			name: 'Create rule',
		} );
		await userEvent.click(
			within( drawer ).getByRole( 'button', { name: 'Close' } )
		);
		await waitFor( () =>
			expect(
				screen.queryByRole( 'dialog', { name: 'Create rule' } )
			).not.toBeInTheDocument()
		);
		expect( currentLocation().pathname ).toBe( '/' );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Create rule' } )
		);
		drawer = await screen.findByRole( 'dialog', { name: 'Create rule' } );
		await userEvent.type(
			within( drawer ).getByLabelText( 'Value' ),
			'failed@example.com'
		);
		await userEvent.click(
			within( drawer ).getByRole( 'button', { name: 'Create rule' } )
		);

		expect(
			await within( drawer ).findByText( 'The exact create error.' )
		).toBeInTheDocument();
		expect( drawer ).toBeInTheDocument();
		expect( currentLocation().pathname ).toBe( '/' );
	} );

	it( 'edits an existing duplicate rule from the Rules card and then moves to the rules page', async () => {
		const duplicate = {
			id: 17,
			action: 'allow',
			type: 'email',
			value: 'duplicate@example.com',
			created_at: '2026-09-15T12:00:00Z',
			updated_at: null,
		};
		mockedApiFetch
			.mockResolvedValueOnce( settingsResponse( false ) )
			.mockRejectedValueOnce( {
				code: 'woocommerce_fraud_protection_duplicate_rule',
				message:
					'You already have a rule that allows this email address.',
				data: { rule_id: duplicate.id },
			} )
			.mockResolvedValueOnce( duplicate )
			.mockResolvedValueOnce( { ...duplicate, action: 'block' } );
		renderSettings();

		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Create rule' } )
		);
		let drawer = await screen.findByRole( 'dialog', {
			name: 'Create rule',
		} );
		await userEvent.type(
			within( drawer ).getByLabelText( 'Value' ),
			duplicate.value
		);
		await userEvent.click(
			within( drawer ).getByRole( 'button', { name: 'Create rule' } )
		);
		await userEvent.click(
			await within( drawer ).findByRole( 'button', {
				name: 'View rule',
			} )
		);

		// The existing rule opens for editing here, still on the settings page.
		drawer = await screen.findByRole( 'dialog', { name: 'Edit rule' } );
		expect( within( drawer ).getByLabelText( 'Value' ) ).toHaveValue(
			duplicate.value
		);
		expect( currentLocation().pathname ).toBe( '/' );

		await userEvent.selectOptions(
			within( drawer ).getByLabelText( 'Action' ),
			'block'
		);
		await userEvent.click(
			within( drawer ).getByRole( 'button', { name: 'Save changes' } )
		);

		await waitFor( () =>
			expect(
				screen.queryByRole( 'dialog', { name: 'Edit rule' } )
			).not.toBeInTheDocument()
		);
		expect( mockCreateSuccessNotice ).toHaveBeenCalledWith(
			'Rule updated.',
			{ type: 'snackbar' }
		);
		expectRulesRoute();
	} );

	it( 'disables controls, ignores Save, and renders the disabled value while loading', async () => {
		let resolveLoad: (
			response: ReturnType< typeof settingsResponse >
		) => void = () => {};
		mockedApiFetch.mockReturnValueOnce(
			new Promise< ReturnType< typeof settingsResponse > >(
				( resolve ) => {
					resolveLoad = resolve;
				}
			)
		);
		renderSettings();

		const save = screen.getByRole( 'button', { name: 'Save' } );
		const performanceCard = screen
			.getByRole( 'heading', { name: 'Payment activity' } )
			.closest( 'section' );
		expect( screen.queryByRole( 'checkbox' ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'presentation' ) ).toBeInTheDocument();
		expect( screen.getAllByRole( 'status' ) ).toHaveLength( 2 );
		expect(
			screen.getByText( 'Loading automatic blocking setting.' )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Loading payment activity results.' )
		).toBeInTheDocument();
		expect( performanceCard?.querySelector( 'dl' ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
		expect(
			performanceCard?.querySelectorAll(
				'.wc-fraud-protection-settings__performance-skeleton'
			)
		).toHaveLength( 4 );
		expect(
			performanceCard?.querySelector(
				'.wc-fraud-protection-settings__performance-caution-icon'
			)
		).not.toBeInTheDocument();
		expect( save ).toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			screen.getByRole( 'heading', { name: 'Automatic blocking' } )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				"Fraud prevention analyzes payment activity on your store for automated or malicious behavior. Automatic blocking stops payment attempts flagged as suspicious before they go through. If you turn this off, flagged activity will still be recorded, but payments won't be blocked."
			)
		).toBeInTheDocument();
		await waitFor( () => {
			expect( mockedApiFetch ).toHaveBeenCalledWith( {
				path: '/wc-admin/fraud-protection/settings',
			} );
		} );
		// Save is disabled while loading, so this click must not start a save request.
		await userEvent.click( save );
		expect( settingsFetchCount() ).toBe( 1 );

		await act( async () => {
			resolveLoad( settingsResponse( false ) );
		} );
		const checkbox = await screen.findByRole( 'checkbox', {
			name: AUTOMATIC_BLOCKING_LABEL,
		} );
		expect( checkbox ).not.toBeChecked();
		expect( checkbox ).toBeEnabled();
		expect( screen.queryByRole( 'presentation' ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
		expect( screen.getAllByText( '0' ) ).toHaveLength( 4 );
		expect(
			performanceCard?.querySelector(
				'.wc-fraud-protection-settings__performance-caution-icon'
			)
		).not.toBeInTheDocument();
	} );

	it( 'loads the enabled value', async () => {
		mockedApiFetch.mockResolvedValueOnce( settingsResponse( true ) );
		renderSettings();

		await waitFor( () => {
			const checkbox = screen.getByRole( 'checkbox', {
				name: 'Block flagged payment attempts automatically',
			} );
			expect( checkbox ).toBeChecked();
			expect( checkbox ).toBeEnabled();
		} );
		expect(
			screen.getByRole( 'button', { name: 'Save' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect( settingsFetchCount() ).toBe( 1 );
	} );

	it( 'loads the test mode exemption', async () => {
		mockedApiFetch.mockResolvedValueOnce(
			settingsResponse( true, zeroPerformance, false, true )
		);
		renderSettings();

		const testMode = await screen.findByRole( 'checkbox', {
			name: TEST_MODE_EXEMPTION_LABEL,
		} );
		expect( testMode ).toBeChecked();
		expect( testMode ).toBeEnabled();
	} );

	it( 'disables the test mode exemption while automatic blocking is off', async () => {
		mockedApiFetch.mockResolvedValueOnce( settingsResponse( false ) );
		renderSettings();

		const automaticBlocking = await screen.findByRole( 'checkbox', {
			name: AUTOMATIC_BLOCKING_LABEL,
		} );
		const testMode = screen.getByRole( 'checkbox', {
			name: TEST_MODE_EXEMPTION_LABEL,
		} );
		await waitFor( () => expect( automaticBlocking ).toBeEnabled() );
		expect( testMode ).toBeDisabled();

		await userEvent.click( automaticBlocking );

		expect( testMode ).toBeEnabled();
	} );

	it( 'shows a stored test mode exemption unchecked while automatic blocking is unchecked in the form', async () => {
		mockedApiFetch.mockResolvedValueOnce(
			settingsResponse( true, zeroPerformance, false, true )
		);
		renderSettings();

		const automaticBlocking = await screen.findByRole( 'checkbox', {
			name: AUTOMATIC_BLOCKING_LABEL,
		} );
		const testMode = screen.getByRole( 'checkbox', {
			name: TEST_MODE_EXEMPTION_LABEL,
		} );
		expect( testMode ).toBeChecked();

		await userEvent.click( automaticBlocking );
		expect( testMode ).not.toBeChecked();
		expect( testMode ).toBeDisabled();

		await userEvent.click( automaticBlocking );
		expect( testMode ).toBeChecked();
	} );

	it( 'saves only automatic blocking when it is turned off, keeping the stored test mode exemption', async () => {
		mockedApiFetch
			.mockResolvedValueOnce(
				settingsResponse( true, zeroPerformance, false, true )
			)
			.mockResolvedValueOnce( {
				automatic_protection: false,
				automatic_protection_opted_out: false,
				automatic_protection_enabled_at: null,
				test_mode_exemption: true,
			} );
		renderSettings();

		const automaticBlocking = await screen.findByRole( 'checkbox', {
			name: AUTOMATIC_BLOCKING_LABEL,
		} );
		const testMode = screen.getByRole( 'checkbox', {
			name: TEST_MODE_EXEMPTION_LABEL,
		} );
		await userEvent.click( automaticBlocking );
		await userEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );

		await waitFor( () => {
			expect( mockedApiFetch ).toHaveBeenLastCalledWith( {
				path: '/wc-admin/fraud-protection/settings',
				method: 'POST',
				data: { automatic_protection: false },
			} );
		} );
		await waitFor( () => expect( testMode ).not.toBeChecked() );

		await userEvent.click( automaticBlocking );
		expect( testMode ).toBeChecked();
	} );

	it( 'shows the stored values when a save fails after storing part of the change', async () => {
		mockedApiFetch
			.mockResolvedValueOnce( settingsResponse( false ) )
			.mockRejectedValueOnce( {
				code: 'woocommerce_fraud_protection_setting_not_saved',
				message: 'The test mode setting could not be saved.',
				data: {
					status: 500,
					settings: {
						automatic_protection: true,
						automatic_protection_opted_out: false,
						automatic_protection_enabled_at: '2026-04-20T00:00:00',
						test_mode_exemption: false,
					},
				},
			} );
		renderSettings();

		const automaticBlocking = await screen.findByRole( 'checkbox', {
			name: AUTOMATIC_BLOCKING_LABEL,
		} );
		const testMode = screen.getByRole( 'checkbox', {
			name: TEST_MODE_EXEMPTION_LABEL,
		} );
		await waitFor( () => expect( automaticBlocking ).toBeEnabled() );
		await userEvent.click( automaticBlocking );
		await userEvent.click( testMode );
		const save = screen.getByRole( 'button', { name: 'Save' } );
		await userEvent.click( save );

		expect(
			await findVisibleText(
				'The automatic blocking setting could not be saved. The test mode setting could not be saved.'
			)
		).toBeVisible();
		expect( automaticBlocking ).toBeChecked();
		expect( testMode ).not.toBeChecked();
		expect( save ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'saves both settings when both changed', async () => {
		mockedApiFetch
			.mockResolvedValueOnce( settingsResponse( false ) )
			.mockResolvedValueOnce( {
				automatic_protection: true,
				automatic_protection_opted_out: false,
				automatic_protection_enabled_at: '2026-04-20T00:00:00',
				test_mode_exemption: true,
			} );
		renderSettings();

		const automaticBlocking = await screen.findByRole( 'checkbox', {
			name: AUTOMATIC_BLOCKING_LABEL,
		} );
		await waitFor( () => expect( automaticBlocking ).toBeEnabled() );
		await userEvent.click( automaticBlocking );
		await userEvent.click(
			screen.getByRole( 'checkbox', { name: TEST_MODE_EXEMPTION_LABEL } )
		);
		await userEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );

		await waitFor( () => {
			expect( mockedApiFetch ).toHaveBeenLastCalledWith( {
				path: '/wc-admin/fraud-protection/settings',
				method: 'POST',
				data: {
					automatic_protection: true,
					test_mode_exemption: true,
				},
			} );
		} );
	} );

	it( 'explains the test mode exemption in a help popover instead of on the page', async () => {
		mockedApiFetch.mockResolvedValueOnce( settingsResponse( false ) );
		renderSettings();

		await screen.findByRole( 'checkbox', {
			name: TEST_MODE_EXEMPTION_LABEL,
		} );
		const helpText = /so you can run automated checkout tests/;
		const disabledHint =
			'Turn on automatic blocking to change this setting.';
		expect( screen.queryByText( helpText ) ).not.toBeInTheDocument();

		const helpTip = screen.getByRole( 'button', {
			name: 'Help for not blocking payments in test mode',
		} );
		expect( helpTip ).toBeEnabled();
		helpTip.focus();
		await userEvent.keyboard( '{Enter}' );

		expect( await screen.findByText( helpText ) ).toBeInTheDocument();
		expect( screen.getByText( disabledHint ) ).toBeInTheDocument();

		await userEvent.keyboard( '{Escape}' );
		await userEvent.click(
			screen.getByRole( 'checkbox', { name: AUTOMATIC_BLOCKING_LABEL } )
		);
		helpTip.focus();
		await userEvent.keyboard( '{Enter}' );

		expect( await screen.findByText( helpText ) ).toBeInTheDocument();
		expect( screen.queryByText( disabledHint ) ).not.toBeInTheDocument();
	} );

	it( 'saves only a changed test mode exemption', async () => {
		mockedApiFetch
			.mockResolvedValueOnce( settingsResponse( true ) )
			.mockResolvedValueOnce( {
				automatic_protection: true,
				automatic_protection_opted_out: false,
				automatic_protection_enabled_at: '2026-04-20T00:00:00',
				test_mode_exemption: true,
			} );
		renderSettings();

		const testMode = await screen.findByRole( 'checkbox', {
			name: TEST_MODE_EXEMPTION_LABEL,
		} );
		const save = screen.getByRole( 'button', { name: 'Save' } );
		expect( save ).toHaveAttribute( 'aria-disabled', 'true' );

		await userEvent.click( testMode );
		expect( save ).not.toHaveAttribute( 'aria-disabled', 'true' );
		await userEvent.click( save );

		await waitFor( () => {
			expect( mockedApiFetch ).toHaveBeenLastCalledWith( {
				path: '/wc-admin/fraud-protection/settings',
				method: 'POST',
				data: { test_mode_exemption: true },
			} );
		} );
		await waitFor( () => {
			expect( mockCreateSuccessNotice ).toHaveBeenCalledWith(
				'Settings saved.',
				{ type: 'snackbar' }
			);
		} );
		expect( testMode ).toBeChecked();
		expect( save ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'shows all four performance outcomes when automatic fraud prevention is disabled', async () => {
		mockedApiFetch.mockResolvedValueOnce(
			settingsResponse( false, {
				flagged_by_fraud_prevention: 12,
				blocked_automatically: 3,
				allowed_by_rules: 4,
				blocked_by_rules: 5,
			} )
		);
		renderSettings();

		const performanceCard = screen
			.getByRole( 'heading', { name: 'Payment activity' } )
			.closest( 'section' );
		await screen.findByText( '12' );
		expect( performanceCard ).not.toBeNull();
		const performance = within( performanceCard as HTMLElement );

		expect( performanceCard ).toHaveTextContent(
			'See how much activity fraud prevention has flagged, blocked, or allowed on your store.'
		);
		expect( performanceCard ).toHaveTextContent( 'Last 30 days' );
		expect(
			performance
				.getAllByRole( 'term' )
				.map( ( element ) => element.textContent )
		).toEqual( [
			'Flagged by fraud prevention',
			'Blocked automatically',
			'Allowed by rules',
			'Blocked by rules',
		] );
		expect(
			performance
				.getAllByRole( 'definition' )
				.map( ( element ) => element.textContent )
		).toEqual( [ '12', '3', '4', '5' ] );
		expect(
			performanceCard?.querySelector(
				'svg.wc-fraud-protection-settings__performance-caution-icon'
			)
		).toBeInTheDocument();
		expect(
			performance.getByRole( 'link', {
				name: 'View all payment activity',
			} )
		).toHaveAttribute(
			'href',
			'/wp-admin/admin.php?page=wc-settings&tab=woocommerce_fraud_protection&path=%2Fcheckout-attempts'
		);
	} );

	it( 'hides flagged checkout attempts when automatic fraud prevention is enabled', async () => {
		mockedApiFetch.mockResolvedValueOnce(
			settingsResponse( true, {
				flagged_by_fraud_prevention: 12,
				blocked_automatically: 3,
				allowed_by_rules: 4,
				blocked_by_rules: 5,
			} )
		);
		renderSettings();

		const performanceCard = screen
			.getByRole( 'heading', { name: 'Payment activity' } )
			.closest( 'section' );
		await screen.findByText( '3' );
		expect( performanceCard ).not.toBeNull();
		const performance = within( performanceCard as HTMLElement );

		expect(
			performance
				.getAllByRole( 'term' )
				.map( ( element ) => element.textContent )
		).toEqual( [
			'Blocked automatically',
			'Allowed by rules',
			'Blocked by rules',
		] );
		expect(
			performance
				.getAllByRole( 'definition' )
				.map( ( element ) => element.textContent )
		).toEqual( [ '3', '4', '5' ] );
		expect(
			performanceCard?.querySelector(
				'.wc-fraud-protection-settings__performance-caution-icon'
			)
		).not.toBeInTheDocument();
	} );

	it( 'shows an error and keeps controls disabled when loading fails', async () => {
		mockedApiFetch.mockRejectedValueOnce(
			new Error( 'Check your connection and try again.' )
		);
		renderSettings();

		expect(
			await findVisibleText(
				'The fraud prevention settings could not be loaded. Check your connection and try again.'
			)
		).toBeVisible();
		expect(
			screen.getByRole( 'checkbox', { name: AUTOMATIC_BLOCKING_LABEL } )
		).toBeDisabled();
		expect(
			screen.getByRole( 'checkbox', { name: TEST_MODE_EXEMPTION_LABEL } )
		).toBeDisabled();
		const save = screen.getByRole( 'button', { name: 'Save' } );
		expect( save ).toHaveAttribute( 'aria-disabled', 'true' );
		const performanceCard = screen
			.getByRole( 'heading', { name: 'Payment activity' } )
			.closest( 'section' );
		expect( performanceCard ).not.toBeNull();
		const definitions = within(
			performanceCard as HTMLElement
		).getAllByRole( 'definition' );
		expect( definitions ).toHaveLength( 4 );
		expect( definitions.map( ( value ) => value.textContent ) ).toEqual( [
			'—',
			'—',
			'—',
			'—',
		] );

		// Clicking the disabled button must not retry the failed request.
		await userEvent.click( save );
		expect( settingsFetchCount() ).toBe( 1 );
	} );

	it( 'saves a changed Boolean and queues the success Snackbar', async () => {
		mockedApiFetch
			.mockResolvedValueOnce(
				settingsResponse( false, {
					flagged_by_fraud_prevention: 12,
					blocked_automatically: 3,
					allowed_by_rules: 4,
					blocked_by_rules: 5,
				} )
			)
			.mockResolvedValueOnce( {
				automatic_protection: true,
				automatic_protection_opted_out: false,
			} );
		renderSettings();

		const checkbox = await screen.findByRole( 'checkbox', {
			name: AUTOMATIC_BLOCKING_LABEL,
		} );
		await waitFor( () => expect( checkbox ).toBeEnabled() );
		await userEvent.click( checkbox );
		const performanceCard = screen
			.getByRole( 'heading', { name: 'Payment activity' } )
			.closest( 'section' ) as HTMLElement;
		expect(
			within( performanceCard ).getByText( 'Flagged by fraud prevention' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: '12 times' } )
		).toBeInTheDocument();
		await userEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );

		await waitFor( () => {
			expect( mockedApiFetch ).toHaveBeenLastCalledWith( {
				path: '/wc-admin/fraud-protection/settings',
				method: 'POST',
				data: { automatic_protection: true },
			} );
		} );
		await waitFor( () => {
			expect( mockCreateSuccessNotice ).toHaveBeenCalledWith(
				'Automatic blocking is active. Flagged payment attempts will now be blocked.',
				{
					type: 'snackbar',
				}
			);
		} );
		expect( screen.queryByText( '12' ) ).not.toBeInTheDocument();
		expect( screen.getByText( '3' ) ).toBeInTheDocument();
		expect( screen.getByText( '4' ) ).toBeInTheDocument();
		expect( screen.getByText( '5' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'link', { name: '12 times' } )
		).not.toBeInTheDocument();
	} );

	it( 'keeps the controls disabled while a changed value is saving', async () => {
		let resolveSave: ( response: {
			automatic_protection: boolean;
			automatic_protection_opted_out: boolean;
		} ) => void = () => {};
		const pendingSave = new Promise< {
			automatic_protection: boolean;
			automatic_protection_opted_out: boolean;
		} >( ( resolve ) => {
			resolveSave = resolve;
		} );
		mockedApiFetch
			.mockResolvedValueOnce( settingsResponse( false ) )
			.mockReturnValueOnce( pendingSave );
		renderSettings();

		const checkbox = await screen.findByRole( 'checkbox', {
			name: AUTOMATIC_BLOCKING_LABEL,
		} );
		await waitFor( () => expect( checkbox ).toBeEnabled() );
		await userEvent.click( checkbox );
		const save = screen.getByRole( 'button', { name: 'Save' } );
		await userEvent.click( save );

		await waitFor( () => {
			expect( save ).toHaveAttribute( 'aria-disabled', 'true' );
			expect( checkbox ).toBeDisabled();
		} );

		resolveSave( {
			automatic_protection: true,
			automatic_protection_opted_out: false,
		} );
		await waitFor( () => {
			expect( mockCreateSuccessNotice ).toHaveBeenCalled();
		} );
	} );

	it( 'shows an inline Notice when saving fails', async () => {
		mockedApiFetch
			.mockResolvedValueOnce(
				settingsResponse( true, performanceWithFlagged( 12 ) )
			)
			.mockRejectedValueOnce( new Error( 'Try again later.' ) )
			.mockResolvedValueOnce( {
				automatic_protection: false,
				automatic_protection_opted_out: false,
			} );
		renderSettings();

		const checkbox = await screen.findByRole( 'checkbox', {
			name: AUTOMATIC_BLOCKING_LABEL,
		} );
		await waitFor( () => expect( checkbox ).toBeEnabled() );
		await userEvent.click( checkbox );
		const performanceCard = screen
			.getByRole( 'heading', { name: 'Payment activity' } )
			.closest( 'section' ) as HTMLElement;
		expect(
			within( performanceCard ).queryByText(
				'Flagged by fraud prevention'
			)
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'link', { name: '12 times' } )
		).not.toBeInTheDocument();
		const save = screen.getByRole( 'button', { name: 'Save' } );
		await userEvent.click( save );

		expect(
			await findVisibleText(
				'The automatic blocking setting could not be saved. Try again later.'
			)
		).toBeVisible();
		expect( checkbox ).toBeEnabled();
		expect( save ).not.toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			within( performanceCard ).queryByText(
				'Flagged by fraud prevention'
			)
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'link', { name: '12 times' } )
		).not.toBeInTheDocument();
		await userEvent.click( save );

		await waitFor( () => {
			expect( mockedApiFetch ).toHaveBeenCalledTimes( 3 );
			expect( mockedApiFetch ).toHaveBeenLastCalledWith( {
				path: '/wc-admin/fraud-protection/settings',
				method: 'POST',
				data: { automatic_protection: false },
			} );
		} );
		await waitFor( () => {
			expect( mockCreateSuccessNotice ).toHaveBeenCalledWith(
				'Settings saved.',
				{
					type: 'snackbar',
				}
			);
		} );
		expect(
			within( performanceCard ).getByText( 'Flagged by fraud prevention' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: '12 times' } )
		).toBeInTheDocument();
		expect(
			screen
				.queryAllByText(
					'The automatic blocking setting could not be saved. Try again later.',
					{ exact: true }
				)
				.filter( ( element ) => ! element.hasAttribute( 'aria-live' ) )
		).toHaveLength( 0 );
	} );

	it.each< [ number, string, string ] >( [
		[
			1,
			'once',
			'In the last 30 days, fraud prevention flagged suspicious activity once on your store. To help prevent fraudulent payments, we recommend turning on automatic blocking.',
		],
		[
			12,
			'12 times',
			'In the last 30 days, fraud prevention flagged suspicious activity 12 times on your store. To help prevent fraudulent payments, we recommend turning on automatic blocking.',
		],
	] )( 'links the %s flagged attempt count', async ( count, label, copy ) => {
		mockedApiFetch.mockResolvedValueOnce(
			settingsResponse( false, performanceWithFlagged( count ) )
		);
		renderSettings();

		const countLink = await screen.findByRole( 'link', {
			name: label,
		} );
		expect( countLink ).toHaveAttribute(
			'href',
			'/wp-admin/admin.php?page=wc-settings&tab=woocommerce_fraud_protection&path=%2Fcheckout-attempts'
		);
		expect( countLink.parentElement ).toHaveTextContent( copy );
	} );

	it.each( [ false, true ] )(
		'offers no opt-out, Learn more, or dismiss action on the off notice when opted-out is %s',
		async ( optedOut ) => {
			mockedApiFetch.mockResolvedValueOnce(
				settingsResponse(
					false,
					performanceWithFlagged( 12 ),
					optedOut
				)
			);
			renderSettings();

			expect(
				await screen.findByRole( 'link', {
					name: '12 times',
				} )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'button', {
					name: 'Opt out of automatic blocking',
				} )
			).not.toBeInTheDocument();
			expect(
				screen.queryByRole( 'link', { name: 'Learn more' } )
			).not.toBeInTheDocument();
			expect(
				screen.queryByRole( 'button', {
					name: 'Dismiss automatic fraud prevention notice',
				} )
			).not.toBeInTheDocument();
		}
	);

	it.each( [ false, true ] )(
		'shows count-free copy when opted-out is %s and no attempts were flagged',
		async ( optedOut ) => {
			const copy =
				'To help prevent fraudulent payments, we recommend turning on automatic blocking.';
			mockedApiFetch.mockResolvedValueOnce(
				settingsResponse( false, zeroPerformance, optedOut )
			);
			renderSettings();

			expect( await findVisibleText( copy ) ).toBeVisible();
			expect(
				screen.queryByRole( 'link', { name: '0 times' } )
			).not.toBeInTheDocument();
		}
	);
} );

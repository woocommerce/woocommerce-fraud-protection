import apiFetch from '@wordpress/api-fetch';
import { createReduxStore, register } from '@wordpress/data';

import { SETTINGS_PATH } from '../../rest-api';

export type Settings = {
	automatic_protection: boolean;
	automatic_protection_opted_out: boolean;
	// GMT datetime (RFC3339 without offset) protection was last turned on, or
	// null when off.
	automatic_protection_enabled_at: string | null;
	// Whether automatic blocking skips payments made while the payment method
	// is in test mode.
	test_mode_exemption: boolean;
};

// The settings that the settings endpoint accepts.
type EditableSettings = Pick<
	Settings,
	'automatic_protection' | 'test_mode_exemption'
>;

export type Performance = {
	flagged_by_fraud_prevention: number;
	blocked_automatically: number;
	allowed_by_rules: number;
	blocked_by_rules: number;
};

type SettingsResponse = Settings & {
	performance: Performance;
};

export type SettingsError = {
	message: string | null;
	operation: 'load' | 'save';
} | null;

type State = {
	current: Settings | null;
	error: SettingsError;
	isSaving: boolean;
	performance: Performance | null;
	saved: Settings | null;
};

type Action =
	| { type: 'DISCARD_CHANGES' }
	| { type: 'RECEIVE_SETTINGS'; settings: Settings }
	| { type: 'RECEIVE_SETTINGS_RESPONSE'; response: SettingsResponse }
	| { type: 'SET_AUTOMATIC_PROTECTION'; value: boolean }
	| { type: 'SET_TEST_MODE_EXEMPTION'; value: boolean }
	| { type: 'SET_ERROR'; error: SettingsError }
	| { type: 'SET_IS_SAVING'; isSaving: boolean };

const DEFAULT_STATE: State = {
	current: null,
	error: null,
	isSaving: false,
	performance: null,
	saved: null,
};

const getApiErrorMessage = ( error: unknown ): string | null => {
	if (
		typeof error !== 'object' ||
		error === null ||
		! ( 'message' in error ) ||
		typeof error.message !== 'string'
	) {
		return null;
	}

	const message = error.message.trim();
	return message === '' ? null : message;
};

const getStoredSettingsFromError = ( error: unknown ): Settings | null => {
	if (
		typeof error !== 'object' ||
		error === null ||
		! ( 'data' in error )
	) {
		return null;
	}

	const data = error.data;
	if (
		typeof data !== 'object' ||
		data === null ||
		! ( 'settings' in data )
	) {
		return null;
	}

	const settings = data.settings;
	if (
		typeof settings !== 'object' ||
		settings === null ||
		typeof ( settings as Settings ).automatic_protection !== 'boolean' ||
		typeof ( settings as Settings ).test_mode_exemption !== 'boolean'
	) {
		return null;
	}

	return settings as Settings;
};

const reducer = ( state = DEFAULT_STATE, action: Action ): State => {
	switch ( action.type ) {
		case 'DISCARD_CHANGES':
			return {
				...state,
				current: state.saved,
				error: null,
			};
		case 'RECEIVE_SETTINGS':
			return {
				...state,
				current: action.settings,
				error: null,
				saved: action.settings,
			};
		case 'RECEIVE_SETTINGS_RESPONSE': {
			const settings = {
				automatic_protection: action.response.automatic_protection,
				automatic_protection_opted_out:
					action.response.automatic_protection_opted_out,
				automatic_protection_enabled_at:
					action.response.automatic_protection_enabled_at,
				test_mode_exemption: action.response.test_mode_exemption,
			};

			return {
				...state,
				current: settings,
				error: null,
				performance: action.response.performance,
				saved: settings,
			};
		}
		case 'SET_AUTOMATIC_PROTECTION':
			return {
				...state,
				current: state.current
					? {
							...state.current,
							automatic_protection: action.value,
					  }
					: null,
				error: null,
			};
		case 'SET_TEST_MODE_EXEMPTION':
			return {
				...state,
				current: state.current
					? {
							...state.current,
							test_mode_exemption: action.value,
					  }
					: null,
				error: null,
			};
		case 'SET_ERROR':
			return { ...state, error: action.error };
		case 'SET_IS_SAVING':
			return { ...state, isSaving: action.isSaving };
		default:
			return state;
	}
};

const actions = {
	discardChanges(): Action {
		return { type: 'DISCARD_CHANGES' };
	},
	receiveSettings( settings: Settings ): Action {
		return { type: 'RECEIVE_SETTINGS', settings };
	},
	receiveSettingsResponse( response: SettingsResponse ): Action {
		return { type: 'RECEIVE_SETTINGS_RESPONSE', response };
	},
	setAutomaticProtection( value: boolean ): Action {
		return { type: 'SET_AUTOMATIC_PROTECTION', value };
	},
	setTestModeExemption( value: boolean ): Action {
		return { type: 'SET_TEST_MODE_EXEMPTION', value };
	},
	setError( error: SettingsError ): Action {
		return { type: 'SET_ERROR', error };
	},
	setIsSaving( isSaving: boolean ): Action {
		return { type: 'SET_IS_SAVING', isSaving };
	},
	// Save the editable settings. With no argument it saves the store's changed
	// values (the settings page's dirty edit); with `overrides` it saves the given
	// automatic blocking value directly, which lets other surfaces — such as the
	// checkout attempts list's enable drawer — turn automatic blocking on and
	// update the shared store from the response, so every view stays in sync
	// without a reload.
	saveSettings:
		( overrides?: Pick< EditableSettings, 'automatic_protection' > ) =>
		async ( { dispatch, select }: StoreCallback ) => {
			if ( select.isSaving() ) {
				return false;
			}

			let data: Partial< EditableSettings >;
			if ( typeof overrides?.automatic_protection === 'boolean' ) {
				data = { automatic_protection: overrides.automatic_protection };
			} else {
				const settings = select.getSettings();
				const saved = select.getSavedSettings();
				if ( ! settings || ! saved || ! select.isDirty() ) {
					return false;
				}
				// Send only the changed settings: saving automatic blocking again
				// would turn its default into an explicit choice.
				data = {};
				if (
					settings.automatic_protection !== saved.automatic_protection
				) {
					data.automatic_protection = settings.automatic_protection;
				}
				if (
					settings.test_mode_exemption !== saved.test_mode_exemption
				) {
					data.test_mode_exemption = settings.test_mode_exemption;
				}
			}

			dispatch.setIsSaving( true );
			dispatch.setError( null );

			try {
				const response = await apiFetch< Settings >( {
					path: SETTINGS_PATH,
					method: 'POST',
					data,
				} );
				dispatch.receiveSettings( response );
				return true;
			} catch ( error ) {
				// When only some settings could be saved, the error carries the
				// stored values: show those, so the form doesn't claim that the
				// saved ones are still unsaved.
				const storedSettings = getStoredSettingsFromError( error );
				if ( storedSettings ) {
					dispatch.receiveSettings( storedSettings );
				}
				dispatch.setError( {
					message: getApiErrorMessage( error ),
					operation: 'save',
				} );
				return false;
			} finally {
				dispatch.setIsSaving( false );
			}
		},
};

const selectors = {
	getSettings( state: State ): Settings | null {
		return state.current;
	},
	getSavedSettings( state: State ): Settings | null {
		return state.saved;
	},
	getError( state: State ): SettingsError {
		return state.error;
	},
	getPerformance( state: State ): Performance | null {
		return state.performance;
	},
	isSaving( state: State ): boolean {
		return state.isSaving;
	},
	isDirty( state: State ): boolean {
		return (
			state.saved !== null &&
			state.current !== null &&
			( state.saved.automatic_protection !==
				state.current.automatic_protection ||
				state.saved.test_mode_exemption !==
					state.current.test_mode_exemption )
		);
	},
};

type StoreSelectors = {
	getSettings: () => Settings | null;
	getSavedSettings: () => Settings | null;
	getError: () => SettingsError;
	getPerformance: () => Performance | null;
	isSaving: () => boolean;
	isDirty: () => boolean;
};

type StoreActions = {
	discardChanges: () => void;
	receiveSettings: ( settings: Settings ) => void;
	receiveSettingsResponse: ( response: SettingsResponse ) => void;
	setAutomaticProtection: ( value: boolean ) => void;
	setTestModeExemption: ( value: boolean ) => void;
	setError: ( error: SettingsError ) => void;
	setIsSaving: ( isSaving: boolean ) => void;
};

type StoreCallback = {
	dispatch: StoreActions;
	select: StoreSelectors;
};

const resolvers = {
	getSettings:
		() =>
		async ( { dispatch }: StoreCallback ) => {
			try {
				const response = await apiFetch< SettingsResponse >( {
					path: SETTINGS_PATH,
				} );
				dispatch.receiveSettingsResponse( response );
			} catch ( error ) {
				dispatch.setError( {
					message: getApiErrorMessage( error ),
					operation: 'load',
				} );
			}
		},
};

export const settingsStore = createReduxStore( 'wc-fraud-protection/settings', {
	reducer,
	actions,
	selectors,
	resolvers,
} );

register( settingsStore );

<?php
/**
 * SessionTrigger enum file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\FraudProtectionPlugin\Schemas;

defined( 'ABSPATH' ) || exit;

/**
 * Mechanism that produced a recorded fraud-protection decision.
 *
 * Stored as the backing string in the `trigger_type` column of the sessions
 * table (the column is not named `trigger` because that is a MySQL reserved
 * word).
 */
enum SessionTrigger: string {

	/** The decision came from the Blackbox verify API. */
	case Blackbox = 'blackbox';

	/**
	 * Verification failed to produce a verdict (transport error, unparseable
	 * response, unknown decision value) and the plugin failed open: the
	 * recorded allow decision is synthetic, not a Blackbox verdict.
	 */
	case VerifyError = 'verify_error';

	/** The verify request received a confirmed rejection response. */
	case RequestRejected = 'request_rejected';

	/**
	 * A merchant allow rule decided the outcome, taking precedence over the
	 * recorded Blackbox decision.
	 */
	case AllowRule = 'allow_rule';

	/**
	 * A merchant block rule decided the outcome, taking precedence over the
	 * recorded Blackbox decision.
	 */
	case BlockRule = 'block_rule';

	/**
	 * A block decision was not enforced because the payment was made in the
	 * gateway's test mode and the merchant turned on the test mode exemption.
	 */
	case TestMode = 'test_mode';
}

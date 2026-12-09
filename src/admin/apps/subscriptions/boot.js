/**
 * The subscriptions screen's page global (`wpufSubscriptions`), read in one
 * place; a live getter.
 *
 * @since 5.0.0
 */

/** @return {Object} `wpufSubscriptions`. */
export const subscriptionsData = () => window.wpufSubscriptions || {};

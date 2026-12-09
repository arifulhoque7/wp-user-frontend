<?php
/**
 * The onboarding wizard's own state: picked features, progress, completion, plugin errors, the activation redirect
 *
 * @package WP_User_Frontend
 * @since 5.0.0
 */

namespace WeDevs\Wpuf\Platform\Onboarding;

use WeDevs\Wpuf\Platform\Stores\Stores;

/**
 * Every option and transient the wizard keeps for itself, behind named methods.
 *
 * @since 5.0.0
 */
class State {

    /**
     * Option: the steps done and the last step seen.
     *
     * @since 5.0.0
     */
    const PROGRESS_OPTION = 'wpuf_onboarding_progress';

    /**
     * Option: the features the admin picked (null until answered).
     *
     * @since 5.0.0
     */
    const FEATURES_OPTION = 'wpuf_onboarding_features';

    /**
     * Option: plugin install errors of the last run.
     *
     * @since 5.0.0
     */
    const PLUGIN_ERRORS_OPTION = 'wpuf_onboarding_plugin_errors';

    /**
     * Option: the wizard was completed.
     *
     * @since 5.0.0
     */
    const COMPLETED_OPTION = 'wpuf_onboarding_completed';

    /**
     * Option the legacy setup wizard reads to know setup is done.
     *
     * @since 5.0.0
     */
    const LEGACY_WIZARD_OPTION = 'wpuf_setup_wizard';

    /**
     * Transients set on activation for the one-time redirect (new and legacy wizard).
     *
     * @since 5.0.0
     */
    const REDIRECT_TRANSIENT        = 'wpuf_onboarding_redirect';
    const LEGACY_REDIRECT_TRANSIENT = 'wpuf_activation_redirect';

    /**
     * The picked features, or null when the admin never answered.
     *
     * @since 5.0.0
     *
     * @return array|null
     */
    public function features() {
        $saved = Stores::settings()->wp_option( self::FEATURES_OPTION, null );

        return null === $saved ? null : (array) $saved;
    }

    /**
     * Save the picked features.
     *
     * @since 5.0.0
     *
     * @param array $picked Feature ids
     *
     * @return void
     */
    public function set_features( array $picked ) {
        Stores::settings()->set_wp_option( self::FEATURES_OPTION, $picked );
    }

    /**
     * Whether the wizard was completed.
     *
     * @since 5.0.0
     *
     * @return bool
     */
    public function is_completed() {
        return (bool) Stores::settings()->wp_option( self::COMPLETED_OPTION );
    }

    /**
     * Record completion (the legacy wizard's flag too).
     *
     * @since 5.0.0
     *
     * @return void
     */
    public function mark_completed() {
        Stores::settings()->set_wp_option( self::COMPLETED_OPTION, 1 );
        Stores::settings()->set_wp_option( self::LEGACY_WIZARD_OPTION, 1 );
    }

    /**
     * Steps done and the last step seen.
     *
     * @since 5.0.0
     *
     * @return array { @type string[] $completed @type string $last_step }
     */
    public function progress() {
        $progress = Stores::settings()->wp_option(
            self::PROGRESS_OPTION,
            [
                'completed' => [],
                'last_step' => '',
            ]
        );

        return is_array( $progress ) ? $progress : [ 'completed' => [], 'last_step' => '' ];
    }

    /**
     * Save the progress.
     *
     * @since 5.0.0
     *
     * @param array $progress As progress() returns it
     *
     * @return void
     */
    public function set_progress( array $progress ) {
        Stores::settings()->set_wp_option( self::PROGRESS_OPTION, $progress );
    }

    /**
     * Forget progress and completion (Restart).
     *
     * @since 5.0.0
     *
     * @return void
     */
    public function reset() {
        Stores::settings()->delete_wp_option( self::PROGRESS_OPTION );
        Stores::settings()->delete_wp_option( self::COMPLETED_OPTION );
    }

    /**
     * Plugin install errors of the last run, keyed by plugin slug.
     *
     * @since 5.0.0
     *
     * @return array
     */
    public function plugin_errors() {
        $errors = Stores::settings()->wp_option( self::PLUGIN_ERRORS_OPTION, [] );

        return is_array( $errors ) ? $errors : [];
    }

    /**
     * Save or clear the plugin install errors.
     *
     * @since 5.0.0
     *
     * @param array $errors Empty clears them
     *
     * @return void
     */
    public function set_plugin_errors( array $errors ) {
        if ( $errors ) {
            Stores::settings()->set_wp_option( self::PLUGIN_ERRORS_OPTION, $errors );
        } else {
            Stores::settings()->delete_wp_option( self::PLUGIN_ERRORS_OPTION );
        }
    }

    /**
     * Whether the activation redirect is pending.
     *
     * @since 5.0.0
     *
     * @return bool
     */
    public function has_redirect() {
        return (bool) get_transient( self::REDIRECT_TRANSIENT );
    }

    /**
     * Use up the one-time activation redirect (the legacy wizard's too, so the two never fight).
     *
     * @since 5.0.0
     *
     * @return void
     */
    public function consume_redirect() {
        delete_transient( self::REDIRECT_TRANSIENT );
        delete_transient( self::LEGACY_REDIRECT_TRANSIENT );
    }
}

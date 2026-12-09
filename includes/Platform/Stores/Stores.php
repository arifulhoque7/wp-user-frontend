<?php
/**
 * Store access for legacy entry points
 *
 * @package WP_User_Frontend
 * @since 5.0.0
 */

namespace WeDevs\Wpuf\Platform\Stores;

use WeDevs\Wpuf\Platform\Providers\StoreServiceProvider;

/**
 * The stores from the platform container, also before the platform boots
 * (plugin activation runs the installer without `plugins_loaded`).
 *
 * @since 5.0.0
 */
class Stores {

    /**
     * Form store
     *
     * @since 5.0.0
     *
     * @return FormStore
     */
    public static function forms() {
        return self::get( FormStore::class );
    }

    /**
     * Field store
     *
     * @since 5.0.0
     *
     * @return FieldStore
     */
    public static function fields() {
        return self::get( FieldStore::class );
    }

    /**
     * Subscription pack store
     *
     * @since 5.0.0
     *
     * @return SubscriptionStore
     */
    public static function subscriptions() {
        return self::get( SubscriptionStore::class );
    }

    /**
     * The transaction store.
     *
     * @since 5.0.0
     *
     * @return TransactionStore
     */
    public static function transactions() {
        return self::get( TransactionStore::class );
    }

    /**
     * The subscriber store (the `wpuf_subscribers` table).
     *
     * @since 5.0.0
     *
     * @return SubscriberStore
     */
    public static function subscribers() {
        return self::get( SubscriberStore::class );
    }

    /**
     * The user pack store (user meta).
     *
     * @since 5.0.0
     *
     * @return UserPackStore
     */
    public static function user_packs() {
        return self::get( UserPackStore::class );
    }

    /**
     * The submission store (the plugin's meta on submitted posts).
     *
     * @since 5.0.0
     *
     * @return SubmissionStore
     */
    public static function submissions() {
        return self::get( SubmissionStore::class );
    }

    /**
     * The user store (profile and photo meta).
     *
     * @since 5.0.0
     *
     * @return UserStore
     */
    public static function users() {
        return self::get( UserStore::class );
    }

    /**
     * User directory store
     *
     * @since 5.0.0
     *
     * @return UserDirectoryStore
     */
    public static function user_directories() {
        return self::get( UserDirectoryStore::class );
    }

    /**
     * Settings store
     *
     * @since 5.0.0
     *
     * @return SettingsStore
     */
    public static function settings() {
        return self::get( SettingsStore::class );
    }

    /**
     * Post store (pages holding the plugin's shortcodes, other post types).
     *
     * @since 5.0.0
     *
     * @return PostStore
     */
    public static function posts() {
        return self::get( PostStore::class );
    }

    /**
     * Resolve a store, registering the stores first when the boot has not run yet.
     *
     * @param string $id Service id
     *
     * @return object
     */
    private static function get( $id ) {
        $container = wpuf()->platform();

        if ( ! $container->has( $id ) ) {
            ( new StoreServiceProvider( $container ) )->register();
        }

        return $container->get( $id );
    }
}

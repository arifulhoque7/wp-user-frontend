<?php
/**
 * App renderer contract
 *
 * @package WP_User_Frontend
 * @since 5.0.0
 */

namespace WeDevs\Wpuf\Platform\Contracts;

/**
 * How a frontend part (post form, registration, profile, account, login)
 * is printed: as a React mount or by its classic templates. Pro and add-ons
 * resolve it from the container by this interface
 * (`wpuf()->platform()->get( App_Renderer::class )`).
 *
 * @since 5.0.0
 */
interface App_Renderer {

    /**
     * Whether the part renders as a React mount on this request.
     *
     * @since 5.0.0
     *
     * @param string $part Part (forms, registration, profile, account, login)
     *
     * @return bool
     */
    public function mounts( $part );

    /**
     * Run a mount build: hooks that print during it know a mount is built.
     *
     * @since 5.0.0
     *
     * @param string   $part  Part
     * @param callable $build Produces the markup
     *
     * @return mixed What $build returned
     */
    public function build( $part, callable $build );

    /**
     * Whether a mount build is running.
     *
     * @since 5.0.0
     *
     * @return bool
     */
    public function building();

    /**
     * The mount markup of a form schema, its assets enqueued.
     *
     * @since 5.0.0
     *
     * @param array  $schema The form schema (Form_Schema_Provider::build())
     * @param string $part   Part
     *
     * @return string
     */
    public function form_markup( array $schema, $part );

    /**
     * A notice in place of a part that cannot show, in the frontend notice look.
     *
     * @since 5.0.0
     *
     * @param string $message Message (HTML allowed in post content)
     *
     * @return string
     */
    public function notice( $message );

    /**
     * Enqueue a frontend app's script and style.
     *
     * @since 5.0.0
     *
     * @param string $app App (forms, account, login)
     *
     * @return void
     */
    public function enqueue( $app );
}

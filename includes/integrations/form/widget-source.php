<?php
namespace Bricks\Integrations\Form;

if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

/**
 * Saved widget ownership for component forms rendered outside a post's content.
 *
 * @since 2.4.6
 */
class Widget_Source {
	/**
	 * Widget currently rendering through its registered sidebar callback.
	 *
	 * @var string
	 */
	private static $rendered_id = '';

	/**
	 * Readable post/template surrounding the widget, or zero for a standalone archive.
	 *
	 * @var int
	 */
	private static $rendered_post_id = 0;

	/**
	 * Render component widgets with their saved source after widget visibility filters.
	 *
	 * Content filters cannot bracket legacy shortcode execution or nested block
	 * rendering. Use WordPress's display override hook and let core skip the second
	 * render. The registered callback remains available to widget integrations.
	 *
	 * @param array|false $instance Filtered widget instance settings.
	 * @param \WP_Widget  $widget Widget being displayed.
	 * @param array       $args Sidebar display arguments.
	 * @return array|false
	 */
	public static function render( $instance, $widget, $args ) {
		$id = $widget->id;
		if (
			$instance === false || is_admin() || is_preview() || is_customize_preview() || $widget->is_preview() || bricks_is_builder() || bricks_is_builder_call() || bricks_is_rest_call() ||
			( is_singular() && ( ! is_post_publicly_viewable( get_queried_object() ) || post_password_required() ) )
		) {
			return $instance;
		}

		$content = self::get_content( $id );
		if ( $content === null || ( strpos( $content, '[bricks_component' ) === false && strpos( $content, '<!-- wp:bricks-components/' ) === false && strpos( $content, '<!-- wp:bricks-component-ids/' ) === false ) ) {
			return $instance;
		}

		$previous               = self::$rendered_id;
		$previous_post          = self::$rendered_post_id;
		$context                = \Bricks\Frontend::get_render_context();
		self::$rendered_id      = $id;
		self::$rendered_post_id = ! empty( \Bricks\Frontend::$render_context_stack ) ? absint( $context['source_post_id'] ?? 0 ) : ( is_singular() ? get_queried_object_id() : 0 );
		try {
			$widget->widget( $args, $instance );
		} finally {
			self::$rendered_id      = $previous;
			self::$rendered_post_id = $previous_post;
		}

		return false;
	}

	/**
	 * Get the widget owning the current render, independently of the global post.
	 *
	 * @return string
	 */
	public static function get_rendered_id() {
		return self::$rendered_id;
	}

	/**
	 * Keep the source captured before a Text widget clears the global post.
	 *
	 * @return int
	 */
	public static function get_rendered_post_id() {
		return self::$rendered_post_id;
	}

	/**
	 * Read current saved content only from a widget assigned to a registered sidebar.
	 *
	 * Do not run display filters or render widgets during submission. Inactive,
	 * deleted and unregistered widgets must not authorize cached form markup.
	 *
	 * @param string $id Registered widget ID.
	 * @return string|null Saved content, or null for an unavailable source.
	 */
	public static function get_content( $id ) {
		global $wp_registered_widgets, $wp_registered_sidebars;

		if ( ! is_string( $id ) || ! preg_match( '/^(text|block|custom_html)-([0-9]+)$/D', $id, $matches ) ) {
			return null;
		}

		$keys = [
			'text'        => 'text',
			'block'       => 'content',
			'custom_html' => 'content'
		];
		if ( empty( $wp_registered_widgets[ $id ] ) ) {
			return null;
		}

		$active = false;
		foreach ( wp_get_sidebars_widgets() as $sidebar => $widgets ) {
			if ( isset( $wp_registered_sidebars[ $sidebar ] ) && $sidebar !== 'wp_inactive_widgets' && in_array( $id, (array) $widgets, true ) ) {
				$active = true;
				break;
			}
		}
		if ( ! $active ) {
			return null;
		}

		$settings = get_option( 'widget_' . $matches[1], [] );
		$content  = $settings[ (int) $matches[2] ][ $keys[ $matches[1] ] ] ?? null;
		return is_string( $content ) ? $content : null;
	}

	/**
	 * Bind proof to the exact saved widget and rendered form/component identities.
	 *
	 * Current content is included so changing or removing the shortcode revokes
	 * previous proof without expiring otherwise valid cached public forms.
	 *
	 * @param string $id Widget ID.
	 * @param string $form_id Rendered form ID.
	 * @param string $component_id Rendered component identity.
	 * @param int    $post_id Surrounding source post/template, or zero for an archive.
	 * @return string
	 */
	public static function get_signature( $id, $form_id, $component_id, $post_id = 0 ) {
		$content = self::get_content( $id );
		$source  = $post_id ? Init::get_source_signature( $post_id, $form_id, $component_id ) : '';
		if ( $content === null || ( $post_id && ! $source ) ) {
			return '';
		}

		return wp_hash( 'bricks-form-widget|' . wp_json_encode( [ $id, $form_id, $component_id, $post_id, $source, hash( 'sha256', $content ) ] ), 'nonce' );
	}
}

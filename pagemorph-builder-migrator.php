<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Main plugin file must match the plugin slug.
/**
 * Plugin Name:       PageMorph Builder Migrator
 * Plugin URI:        https://wordpress.org/plugins/pagemorph-builder-migrator/
 * Description:       Securely pulls Elementor layouts from a staging site into an existing live page via the REST API. Detects and cleans up the page's previous builder (WPBakery, Divi, or Beaver Builder), purges legacy shortcodes, sideloads media, and preserves RankMath SEO metadata completely untouched.
 * Version:           1.0.3
 * Author:            Alkesh Miyani
 * Author URI:        https://miyanialkesh7.com
 * Text Domain:       pagemorph-builder-migrator
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Tested up to:      7.2
 * Requires PHP:      7.4
 * Requires Plugins:  elementor
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package PageMorph_Builder_Migrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

define( 'PAGEMORPH_VERSION', '1.0.3' );

/**
 * Pulls an Elementor layout from a staging site into a post on this site.
 *
 * The flow is: an editor fills in the sidebar meta box, the AJAX handler fetches
 * the post from the staging REST API, imports its images, and then overwrites
 * the local layout. RankMath metadata is never touched.
 */
class PageMorph_Builder_Migrator {

	/**
	 * Registry of the legacy page builders this plugin knows how to detect and clean up
	 * on the live post before the new Elementor layout is applied.
	 *
	 * Each entry lists the postmeta keys that mark a page as built with that builder
	 * (used for auto-detection and for cleanup) plus a human-readable label for the UI.
	 *
	 * @return array[] Builder definitions, keyed by builder slug.
	 */
	private function pagemorph_get_supported_builders() {
		return array(
			'wpbakery'       => array(
				'label'             => __( 'WPBakery Page Builder', 'pagemorph-builder-migrator' ),
				'detect_meta_keys'  => array( '_wpb_vc_js_status' ),
				'cleanup_meta_keys' => array( '_wpb_vc_js_status', 'vc_teaser' ),
			),
			'divi'           => array(
				'label'             => __( 'Divi Builder', 'pagemorph-builder-migrator' ),
				'detect_meta_keys'  => array( '_et_pb_use_builder' ),
				'cleanup_meta_keys' => array( '_et_pb_use_builder', '_et_pb_old_content', '_et_builder_version', '_et_pb_page_layout' ),
			),
			'beaver-builder' => array(
				'label'             => __( 'Beaver Builder', 'pagemorph-builder-migrator' ),
				'detect_meta_keys'  => array( '_fl_builder_enabled' ),
				'cleanup_meta_keys' => array( '_fl_builder_enabled', '_fl_builder_data', '_fl_builder_draft', '_fl_builder_data_settings' ),
			),
			'none'           => array(
				'label'             => __( 'None / Classic Editor (skip cleanup)', 'pagemorph-builder-migrator' ),
				'detect_meta_keys'  => array(),
				'cleanup_meta_keys' => array(),
			),
		);
	}

	/**
	 * Guess which legacy builder built the live post, based on its postmeta.
	 * Falls back to 'none' when no known builder marker is present.
	 *
	 * @param int $post_id Post ID.
	 * @return string Builder slug.
	 */
	private function pagemorph_detect_source_builder( $post_id ) {
		foreach ( $this->pagemorph_get_supported_builders() as $builder_key => $builder ) {
			foreach ( $builder['detect_meta_keys'] as $meta_key ) {
				if ( '' !== (string) get_post_meta( $post_id, $meta_key, true ) ) {
					return $builder_key;
				}
			}
		}

		return 'none';
	}

	/**
	 * Hook the meta box, its script and the AJAX handler into WordPress.
	 */
	public function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'pagemorph_register_sync_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'pagemorph_enqueue_admin_assets' ) );
		add_action( 'wp_ajax_pagemorph_pull_content', array( $this, 'pagemorph_ajax_handle_pull_content' ) );
	}

	/**
	 * Check whether the current user is trusted enough to run a sync.
	 *
	 * A sync writes raw Elementor data (which may contain any HTML or JavaScript)
	 * and adds files to the Media Library, so both capabilities are required.
	 * Per-post edit permission is checked separately.
	 *
	 * @return bool True if the user may sync layouts.
	 */
	private function pagemorph_current_user_can_sync() {
		return current_user_can( 'unfiltered_html' ) && current_user_can( 'upload_files' );
	}

	/**
	 * Get the post types that Elementor is enabled for.
	 *
	 * @return string[] Post type names.
	 */
	private function pagemorph_get_supported_post_types() {
		$supported_post_types = get_option( 'elementor_cpt_support', array( 'post', 'page' ) );

		return is_array( $supported_post_types ) ? $supported_post_types : array( 'post', 'page' );
	}

	/**
	 * Register the Sidebar Meta Box on supported post types.
	 */
	public function pagemorph_register_sync_meta_box() {
		if ( ! $this->pagemorph_current_user_can_sync() ) {
			return;
		}

		foreach ( $this->pagemorph_get_supported_post_types() as $post_type ) {
			add_meta_box(
				'pagemorph_pull_box',
				__( 'Staging Layout Sync', 'pagemorph-builder-migrator' ),
				array( $this, 'pagemorph_render_meta_box_html' ),
				$post_type,
				'side',
				'high'
			);
		}
	}

	/**
	 * Render the sidebar form that collects the staging site details.
	 */
	public function pagemorph_render_meta_box_html() {
		wp_nonce_field( 'pagemorph_pull_nonce_action', 'pagemorph_pull_nonce' );
		?>
		<div class="pagemorph-meta-box-wrapper">
			<p style="color: #d63638; font-weight: bold; font-size: 12px; border-left: 3px solid #d63638; padding-left: 5px;">
				<?php esc_html_e( 'Ideal for moving from WPBakery, Divi, or Beaver Builder to Elementor without losing RankMath data.', 'pagemorph-builder-migrator' ); ?>
			</p>
			<p>
				<label
					for="pagemorph_staging_url"><strong><?php esc_html_e( 'Staging Site URL:', 'pagemorph-builder-migrator' ); ?></strong></label>
				<input type="url" id="pagemorph_staging_url" class="large-text" placeholder="https://example.com" value="" />
			</p>
			<p>
				<label
					for="pagemorph_app_username"><strong><?php esc_html_e( 'Staging Admin Username:', 'pagemorph-builder-migrator' ); ?></strong></label>
				<input type="text" id="pagemorph_app_username" class="large-text" placeholder="admin" value="" />
			</p>
			<p>
				<label
					for="pagemorph_app_password"><strong><?php esc_html_e( 'Staging Application Password:', 'pagemorph-builder-migrator' ); ?></strong></label>
				<input type="password" id="pagemorph_app_password" class="large-text"
					placeholder="xxxx xxxx xxxx xxxx" value="" />
				<span
					class="description"><?php esc_html_e( 'Generated via Staging Profile > Application Passwords.', 'pagemorph-builder-migrator' ); ?></span>
			</p>
			<p>
				<label
					for="pagemorph_staging_post_id"><strong><?php esc_html_e( 'Staging Post ID (Elementor):', 'pagemorph-builder-migrator' ); ?></strong></label>
				<input type="number" id="pagemorph_staging_post_id" class="all-options" min="1" placeholder="45" value="" />
			</p>
			<p>
				<label
					for="pagemorph_source_builder"><strong><?php esc_html_e( 'Live Page Builder to Clean Up:', 'pagemorph-builder-migrator' ); ?></strong></label>
				<select id="pagemorph_source_builder" class="large-text">
					<option value="auto"><?php esc_html_e( 'Auto-detect', 'pagemorph-builder-migrator' ); ?></option>
					<?php foreach ( $this->pagemorph_get_supported_builders() as $builder_key => $builder ) : ?>
						<option value="<?php echo esc_attr( $builder_key ); ?>"><?php echo esc_html( $builder['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<span
					class="description"><?php esc_html_e( 'Which legacy builder data to remove from this live page before applying the new Elementor layout.', 'pagemorph-builder-migrator' ); ?></span>
			</p>
			<hr />
			<button type="button" id="pagemorph_pull_btn" class="button button-primary button-large"
				style="width:100%; text-align:center;">
				<?php esc_html_e( 'Migrate Layout & Clear Legacy Builder Data', 'pagemorph-builder-migrator' ); ?>
			</button>
			<div id="pagemorph_status_message" style="margin-top:10px; font-weight:bold;"></div>
		</div>
		<?php
	}

	/**
	 * Enqueue admin assets for the sync interface.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function pagemorph_enqueue_admin_assets( $hook ) {
		if ( 'post.php' !== $hook && 'post-new.php' !== $hook ) {
			return;
		}

		global $post;
		if ( ! $post || ! $this->pagemorph_current_user_can_sync() ) {
			return;
		}

		if ( ! in_array( $post->post_type, $this->pagemorph_get_supported_post_types(), true ) ) {
			return;
		}

		wp_enqueue_script(
			'pagemorph-admin-sync',
			plugins_url( 'assets/js/admin-sync.js', __FILE__ ),
			array( 'jquery', 'wp-util' ),
			PAGEMORPH_VERSION,
			true
		);

		wp_localize_script(
			'pagemorph-admin-sync',
			'pageMorphSyncData',
			array(
				'postId' => absint( $post->ID ),
				'i18n'   => array(
					'fillFields'    => __( 'Please fill out all staging credentials and the Post ID.', 'pagemorph-builder-migrator' ),
					'confirmPrompt' => __( 'Warning: This will overwrite your live layout, erase the selected legacy builder\'s settings for this post, and apply the Elementor design. RankMath SEO metadata is safely preserved. Proceed?', 'pagemorph-builder-migrator' ),
					'purging'       => __( 'Clearing Legacy Builder Data & Overwriting...', 'pagemorph-builder-migrator' ),
					'connecting'    => __( 'Connecting to staging site API...', 'pagemorph-builder-migrator' ),
					'migrateBtn'    => __( 'Migrate Layout & Clear Legacy Builder Data', 'pagemorph-builder-migrator' ),
					/* translators: %s: Error message details. */
					'errorMessage'  => __( 'Error: %s', 'pagemorph-builder-migrator' ),
					'unknownError'  => __( 'An unknown execution error occurred.', 'pagemorph-builder-migrator' ),
				),
			)
		);
	}

	/**
	 * Handle the AJAX request: fetch the staging layout and apply it to a local post.
	 *
	 * Always ends the request with a JSON success or error response.
	 */
	public function pagemorph_ajax_handle_pull_content() {
		check_ajax_referer( 'pagemorph_pull_nonce_action', '_ajax_nonce' );

		$local_id = absint( wp_unslash( $_POST['local_id'] ?? 0 ) );
		if ( ! $local_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing parameters.', 'pagemorph-builder-migrator' ) ) );
		}

		$post_type        = get_post_type( $local_id );
		$post_type_object = get_post_type_object( $post_type );
		if ( ! $post_type_object ) {
			wp_send_json_error( array( 'message' => __( 'Invalid post type.', 'pagemorph-builder-migrator' ) ) );
		}

		$edit_capability = $post_type_object->cap->edit_post;
		if ( ! $this->pagemorph_current_user_can_sync() || ! current_user_can( $edit_capability, $local_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions to perform this action.', 'pagemorph-builder-migrator' ) ) );
		}

		$staging_url  = esc_url_raw( wp_unslash( $_POST['staging_url'] ?? '' ) );
		$username     = sanitize_text_field( wp_unslash( $_POST['app_username'] ?? '' ) );
		$app_password = sanitize_text_field( wp_unslash( $_POST['app_password'] ?? '' ) );
		$staging_id   = absint( wp_unslash( $_POST['staging_id'] ?? 0 ) );

		$supported_builders = $this->pagemorph_get_supported_builders();
		$requested_builder  = sanitize_key( wp_unslash( $_POST['source_builder'] ?? 'auto' ) );
		if ( 'auto' !== $requested_builder && ! isset( $supported_builders[ $requested_builder ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unrecognized source builder selection.', 'pagemorph-builder-migrator' ) ) );
		}

		if ( ! $staging_url || ! $username || ! $app_password || ! $staging_id || ! $local_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing parameters.', 'pagemorph-builder-migrator' ) ) );
		}

		if ( ! wp_http_validate_url( $staging_url ) ) {
			wp_send_json_error( array( 'message' => __( 'The staging site URL is not a valid, reachable HTTP(S) address.', 'pagemorph-builder-migrator' ) ) );
		}

		// The staging post may live under a different REST route, so build a list to try in order.
		$rest_base = ! empty( $post_type_object->rest_base ) ? $post_type_object->rest_base : $post_type;

		$rest_bases_to_try = array( $rest_base );
		if ( 'pages' !== $rest_base ) {
			$rest_bases_to_try[] = 'pages';
		}
		if ( 'posts' !== $rest_base ) {
			$rest_bases_to_try[] = 'posts';
		}

		// Also try any other registered public post types' rest bases.
		$public_post_types = get_post_types( array( 'public' => true ), 'objects' );
		if ( is_array( $public_post_types ) ) {
			foreach ( $public_post_types as $pt ) {
				$pb = ! empty( $pt->rest_base ) ? $pt->rest_base : $pt->name;
				if ( ! in_array( $pb, $rest_bases_to_try, true ) ) {
					$rest_bases_to_try[] = $pb;
				}
			}
		}

		$args = array(
			'headers' => array(
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by HTTP Basic authentication.
				'Authorization' => 'Basic ' . base64_encode( $username . ':' . $app_password ),
			),
			'timeout' => 45,
		);

		$response           = null;
		$status_code        = 404;
		$last_error_message = '';

		foreach ( $rest_bases_to_try as $try_base ) {
			$api_url = trailingslashit( $staging_url ) . 'wp-json/wp/v2/' . $try_base . '/' . $staging_id . '?_fields=meta,content&context=edit';
			// The safe variant also validates every redirect, so the staging server cannot bounce us to an internal address.
			$response = wp_safe_remote_get( $api_url, $args );

			if ( is_wp_error( $response ) ) {
				$last_error_message = $response->get_error_message();
				continue;
			}

			$status_code = wp_remote_retrieve_response_code( $response );
			if ( 200 === $status_code ) {
				break;
			}
		}

		if ( is_wp_error( $response ) && 200 !== $status_code ) {
			/* translators: %s: Staging API error message details. */
			wp_send_json_error( array( 'message' => sprintf( __( 'Staging API request failed: %s', 'pagemorph-builder-migrator' ), '' !== $last_error_message ? $last_error_message : $response->get_error_message() ) ) );
		}

		if ( 200 !== $status_code ) {
			/* translators: %d: HTTP status code. */
			wp_send_json_error( array( 'message' => sprintf( __( 'Staging API returned status code %d. Verify your credentials and Page/Post ID.', 'pagemorph-builder-migrator' ), $status_code ) ) );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || ! isset( $data['meta']['_elementor_data'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Failed to fetch valid meta records from staging.', 'pagemorph-builder-migrator' ) ) );
		}

		$meta_payload   = $data['meta'];
		$elementor_data = $meta_payload['_elementor_data'] ?? '';

		if ( empty( $elementor_data ) ) {
			wp_send_json_error( array( 'message' => __( 'Target staging page does not contain any Elementor Layout data.', 'pagemorph-builder-migrator' ) ) );
		}

		// Process image sideloading and update URLs inside the layout JSON string.
		$updated_elementor_data = $this->pagemorph_sideload_layout_media( $elementor_data, $staging_url );

		// Create an automated local revision backup before modification for data safety.
		wp_save_post_revision( $local_id );

		// 1. Remove the previous page builder's meta keys from the live post.
		// Leaves rank_math_ fields (and every other builder's data) completely untouched.
		$source_builder = ( 'auto' === $requested_builder )
			? $this->pagemorph_detect_source_builder( $local_id )
			: $requested_builder;

		if ( isset( $supported_builders[ $source_builder ] ) ) {
			foreach ( $supported_builders[ $source_builder ]['cleanup_meta_keys'] as $meta_key ) {
				delete_post_meta( $local_id, $meta_key );
			}
		}

		// 2. Store the Elementor layout. update_post_meta() unslashes, so slash the JSON first.
		update_post_meta( $local_id, '_elementor_data', wp_slash( $updated_elementor_data ) );
		update_post_meta( $local_id, '_elementor_edit_mode', 'builder' );

		// Map page layout setting template if specified (e.g. Elementor Full Width or Elementor Canvas).
		if ( isset( $meta_payload['_wp_page_template'] ) && ! empty( $meta_payload['_wp_page_template'] ) ) {
			update_post_meta( $local_id, '_wp_page_template', sanitize_text_field( $meta_payload['_wp_page_template'] ) );
		} else {
			// Fall back to Elementor's full width template.
			update_post_meta( $local_id, '_wp_page_template', 'elementor_header_footer' );
		}

		// 3. Replace the old builder's shortcodes and markup in the post content.
		// RankMath's rank_math_ meta fields are left completely untouched.
		$staging_content = $data['content']['raw'] ?? $data['content']['rendered'] ?? '';
		wp_update_post(
			// wp_update_post() unslashes its input, so slash it to keep backslashes in the content.
			wp_slash(
				array(
					'ID'           => $local_id,
					'post_content' => $staging_content,
				)
			)
		);

		// Drop the cached CSS and markup of the previous layout.
		$this->pagemorph_reset_elementor_cache( $local_id );

		wp_send_json_success( array( 'message' => __( 'Success! Legacy builder data cleared, new Elementor layout synced, and RankMath safely preserved. Reloading...', 'pagemorph-builder-migrator' ) ) );
	}

	/**
	 * Delete Elementor's cached CSS and markup for a post.
	 *
	 * Elementor rebuilds both from the new layout data on the next page view.
	 *
	 * @param int $post_id Post ID.
	 */
	private function pagemorph_reset_elementor_cache( $post_id ) {
		if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			\Elementor\Core\Files\CSS\Post::create( $post_id )->delete();
		} else {
			delete_post_meta( $post_id, '_elementor_css' );
		}

		delete_post_meta( $post_id, '_elementor_element_cache' );
	}

	/**
	 * Allow the SVG mime type. Only hooked while layout images are being imported.
	 *
	 * @param array $mimes Allowed mime types, keyed by extension.
	 * @return array Filtered mime types.
	 */
	public function pagemorph_allow_svg_mime( $mimes ) {
		$mimes['svg'] = 'image/svg+xml';

		return $mimes;
	}

	/**
	 * Let media_sideload_image() accept .svg URLs.
	 *
	 * @param string[] $extensions Allowed file extensions.
	 * @return string[] Filtered extensions.
	 */
	public function pagemorph_allow_svg_extension( $extensions ) {
		$extensions[] = 'svg';

		return $extensions;
	}

	/**
	 * Report the correct type for SVG files, which WordPress cannot detect itself.
	 *
	 * @param array      $data     Detected 'ext', 'type' and 'proper_filename'.
	 * @param string     $file     Full path to the file.
	 * @param string     $filename Name of the file.
	 * @param array|null $mimes    Allowed mime types.
	 * @return array Filtered file data.
	 */
	public function pagemorph_fix_svg_filetype( $data, $file, $filename, $mimes ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Filter signature.
		$filetype = wp_check_filetype( $filename, $mimes );
		if ( 'svg' === $filetype['ext'] ) {
			$data['ext']  = 'svg';
			$data['type'] = 'image/svg+xml';
		}

		return $data;
	}

	/**
	 * Reject an imported SVG that could run scripts.
	 *
	 * @param array $file Sideloaded file data, including 'name' and 'tmp_name'.
	 * @return array The file data, with 'error' set if the file is rejected.
	 */
	public function pagemorph_block_unsafe_svg( $file ) {
		if ( 'svg' === strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) && ! $this->pagemorph_is_safe_svg( $file['tmp_name'] ) ) {
			$file['error'] = __( 'This SVG file was skipped because it contains potentially unsafe code.', 'pagemorph-builder-migrator' );
		}

		return $file;
	}

	/**
	 * Inspect an SVG file for anything that can execute code.
	 *
	 * The file is rejected, never rewritten. Anything that cannot be parsed is
	 * treated as unsafe.
	 *
	 * @param string $file_path Path to the downloaded SVG file.
	 * @return bool True if no executable content was found.
	 */
	private function pagemorph_is_safe_svg( $file_path ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temporary file.
		$markup = file_get_contents( $file_path );
		if ( false === $markup || '' === trim( $markup ) ) {
			return false;
		}

		$previous = libxml_use_internal_errors( true );
		$document = new DOMDocument();
		$loaded   = $document->loadXML( $markup, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOM property names.
		if ( ! $loaded || ! $document->documentElement || 'svg' !== $document->documentElement->localName ) {
			return false;
		}

		// Custom entities and processing instructions (such as XSLT stylesheets) can hide scripts.
		$xpath = new DOMXPath( $document );
		if ( ( $document->doctype && $document->doctype->internalSubset ) || $xpath->query( '//processing-instruction()' )->length ) {
			return false;
		}

		$blocked_elements = array( 'script', 'foreignobject', 'iframe', 'embed', 'object', 'handler', 'listener' );

		foreach ( $document->getElementsByTagName( '*' ) as $element ) {
			if ( in_array( strtolower( $element->localName ), $blocked_elements, true ) || 'http://www.w3.org/1999/xhtml' === $element->namespaceURI ) {
				return false;
			}

			foreach ( $element->attributes as $attribute ) {
				$name = strtolower( $attribute->localName );
				// Browsers ignore whitespace and control characters inside URL schemes.
				$value = strtolower( preg_replace( '/[\x00-\x20]+/', '', $attribute->value ) );

				// Event handlers such as onload or onclick.
				if ( 0 === strpos( $name, 'on' ) ) {
					return false;
				}

				if ( false !== strpos( $value, 'javascript:' ) || false !== strpos( $value, 'vbscript:' ) ) {
					return false;
				}

				// Animations that rewrite a link target.
				if ( 'attributename' === $name && 'href' === substr( $value, -4 ) ) {
					return false;
				}

				// Embedded data is only allowed for raster images.
				if ( 'href' === $name && 0 === strpos( $value, 'data:' ) && ! preg_match( '#^data:image/(?:png|jpe?g|gif|webp)[;,]#', $value ) ) {
					return false;
				}
			}
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return true;
	}

	/**
	 * Import the staging images used by a layout and point the layout at the local copies.
	 *
	 * @param string $elementor_json_string Elementor layout data as JSON.
	 * @param string $staging_url           Staging site URL.
	 * @return string Layout JSON with local image URLs and attachment IDs.
	 */
	private function pagemorph_sideload_layout_media( $elementor_json_string, $staging_url ) {
		$elementor_data = json_decode( $elementor_json_string, true );
		if ( ! is_array( $elementor_data ) ) {
			return $elementor_json_string;
		}

		$staging_domain = wp_parse_url( $staging_url, PHP_URL_HOST );

		// Collect all staging image URLs by walking the decoded structure (handles escaped slashes correctly).
		$staging_urls = array();
		$this->pagemorph_collect_staging_urls( $elementor_data, $staging_domain, $staging_urls );

		if ( empty( $staging_urls ) ) {
			return $elementor_json_string;
		}

		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$url_remap = array();
		$id_remap  = array();

		// Temporarily allow SVG files, and vet each one, while importing the layout images.
		add_filter( 'upload_mimes', array( $this, 'pagemorph_allow_svg_mime' ) );
		add_filter( 'image_sideload_extensions', array( $this, 'pagemorph_allow_svg_extension' ) );
		add_filter( 'wp_check_filetype_and_ext', array( $this, 'pagemorph_fix_svg_filetype' ), 10, 4 );
		add_filter( 'wp_handle_sideload_prefilter', array( $this, 'pagemorph_block_unsafe_svg' ) );

		foreach ( array_unique( $staging_urls ) as $remote_url ) {
			$filename            = basename( wp_parse_url( $remote_url, PHP_URL_PATH ) );
			$local_attachment_id = $this->pagemorph_get_attachment_id_by_filename( $filename );

			if ( ! $local_attachment_id ) {
				$local_attachment_id = media_sideload_image( $remote_url, 0, null, 'id' );
			}

			if ( ! is_wp_error( $local_attachment_id ) && $local_attachment_id ) {
				$url_remap[ $remote_url ] = wp_get_attachment_url( $local_attachment_id );
				$id_remap[ $remote_url ]  = (int) $local_attachment_id;
			}
		}

		// Remove the temporary filters to restore the standard upload rules.
		remove_filter( 'upload_mimes', array( $this, 'pagemorph_allow_svg_mime' ) );
		remove_filter( 'image_sideload_extensions', array( $this, 'pagemorph_allow_svg_extension' ) );
		remove_filter( 'wp_check_filetype_and_ext', array( $this, 'pagemorph_fix_svg_filetype' ), 10 );
		remove_filter( 'wp_handle_sideload_prefilter', array( $this, 'pagemorph_block_unsafe_svg' ) );

		if ( empty( $url_remap ) ) {
			return $elementor_json_string;
		}

		$this->pagemorph_replace_media_recursive( $elementor_data, $url_remap, $id_remap );

		return wp_json_encode( $elementor_data );
	}

	/**
	 * Recursively collect all staging-domain image URLs from the decoded Elementor data array.
	 *
	 * @param mixed    $data           Decoded Elementor data, or a part of it.
	 * @param string   $staging_domain Host name of the staging site.
	 * @param string[] $urls           Found URLs are appended here.
	 */
	private function pagemorph_collect_staging_urls( $data, $staging_domain, &$urls ) {
		if ( ! is_array( $data ) ) {
			return;
		}
		foreach ( $data as $value ) {
			if ( is_array( $value ) ) {
				$this->pagemorph_collect_staging_urls( $value, $staging_domain, $urls );
			} elseif ( is_string( $value ) && strpos( $value, $staging_domain ) !== false ) {
				// The host must be followed by an optional port and a slash, so that
				// look-alike hosts such as staging.example.com.attacker.test do not match.
				preg_match_all(
					'#https?://' . preg_quote( $staging_domain, '#' ) . '(?::\d+)?/[^\s"\')\\\\]*\.(?:jpg|jpeg|png|gif|svg|webp)#i',
					$value,
					$matches
				);
				if ( ! empty( $matches[0] ) ) {
					$urls = array_merge( $urls, $matches[0] );
				}
			}
		}
	}

	/**
	 * Recursively replace staging URLs and attachment IDs in the decoded Elementor data array.
	 *
	 * Handles three cases:
	 *  - Elementor media objects: arrays with a 'url' key (background_image, image, etc.)
	 *    → updates both 'url' and 'id' so Elementor does not regenerate the old URL from the stale ID.
	 *  - Exact-URL string values.
	 *  - URLs embedded inside CSS strings (e.g. custom CSS fields).
	 *
	 * @param mixed $data      Decoded Elementor data, modified in place.
	 * @param array $url_remap Local URLs keyed by staging URL.
	 * @param array $id_remap  Local attachment IDs keyed by staging URL.
	 */
	private function pagemorph_replace_media_recursive( &$data, $url_remap, $id_remap ) {
		if ( ! is_array( $data ) ) {
			return;
		}
		foreach ( $data as $key => &$value ) {
			if ( is_array( $value ) ) {
				// Update Elementor media object in-place, then recurse for any nested structure.
				if ( isset( $value['url'] ) && is_string( $value['url'] ) && isset( $url_remap[ $value['url'] ] ) ) {
					$old_url      = $value['url'];
					$value['url'] = $url_remap[ $old_url ];
					if ( array_key_exists( 'id', $value ) && isset( $id_remap[ $old_url ] ) ) {
						$value['id'] = $id_remap[ $old_url ];
					}
				}
				$this->pagemorph_replace_media_recursive( $value, $url_remap, $id_remap );
			} elseif ( is_string( $value ) ) {
				if ( isset( $url_remap[ $value ] ) ) {
					$value = $url_remap[ $value ];
				} else {
					// Replace URLs embedded inside CSS strings or other compound values.
					foreach ( $url_remap as $old_url => $new_url ) {
						if ( strpos( $value, $old_url ) !== false ) {
							$value = str_replace( $old_url, $new_url, $value );
						}
					}
				}
			}
		}
	}

	/**
	 * Find an existing attachment with exactly this file name, in any upload folder.
	 *
	 * @param string $filename File name including extension.
	 * @return int|false Attachment ID, or false if there is none.
	 */
	private function pagemorph_get_attachment_id_by_filename( $filename ) {
		$filename = sanitize_file_name( $filename );

		$args = array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One-row lookup during a manual, user-triggered sync.
			'meta_query'             => array(
				array(
					'key'     => '_wp_attached_file',
					// Anchored so that "logo.png" does not match "old-logo.png".
					'value'   => '(^|/)' . preg_quote( $filename, '/' ) . '$',
					'compare' => 'REGEXP',
				),
			),
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		$attachments = get_posts( $args );

		if ( ! empty( $attachments ) ) {
			return intval( $attachments[0] );
		}

		return false;
	}
}

new PageMorph_Builder_Migrator();

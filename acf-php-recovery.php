<?php
/*
  Plugin Name: ACF PHP Importer Tool
  Description: Helps you to import acf settings from PHP files
  Author: Rajilesh Panoli
  Version: 1.0.0
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'ACF_PHP_Importer_Tool' ) ) {
	final class ACF_PHP_Importer_Tool {
		/**
		 * Singleton instance.
		 *
		 * @var self
		 */
		private static $instance;

		/**
		 * Collected success notices.
		 *
		 * @var string[]
		 */
		private $messages = array();

		/**
		 * Collected error notices.
		 *
		 * @var string[]
		 */
		private $errors = array();

		/**
		 * Parser helper instance.
		 *
		 * @var ACF_PHP_Importer_Parser
		 */
		private $parser;

		/**
		 * Returns singleton instance.
		 *
		 * @return self
		 */
		public static function instance() {
			if ( ! isset( self::$instance ) ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		private function __construct() {
			add_action( 'plugins_loaded', array( $this, 'boot' ) );
		}

		/**
		 * Ensures ACF APIs are ready before registering UI.
		 */
		public function boot() {
			if ( ! function_exists( 'acf_import_field_group' ) ) {
				add_action( 'admin_notices', array( $this, 'render_missing_acf_notice' ) );
				return;
			}

			$this->parser = new ACF_PHP_Importer_Parser();

			add_action( 'admin_menu', array( $this, 'register_management_page' ) );
		}

		/**
		 * Outputs admin notice when ACF is unavailable.
		 */
		public function render_missing_acf_notice() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			echo '<div class="notice notice-error"><p>' . esc_html__( 'ACF PHP Importer Tool requires Advanced Custom Fields Pro to be active.', 'acf' ) . '</p></div>';
		}

		/**
		 * Registers the Tools > ACF PHP Importer page.
		 */
		public function register_management_page() {
			add_management_page(
				__( 'ACF PHP Importer', 'acf' ),
				__( 'ACF PHP Importer', 'acf' ),
				'manage_options',
				'acf-php-importer',
				array( $this, 'render_admin_page' )
			);
		}

		/**
		 * Renders importer page and handles submissions.
		 */
		public function render_admin_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			if ( isset( $_POST['acf_php_importer_nonce'] ) ) {
				$this->handle_import_request();
			}

			echo '<div class="wrap">';
			echo '<h1>' . esc_html__( 'ACF PHP Importer Tool', 'acf' ) . '</h1>';

			foreach ( $this->messages as $message ) {
				echo '<div class="notice notice-success"><p>' . esc_html( $message ) . '</p></div>';
			}

			foreach ( $this->errors as $error ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
			}

			echo '<p>' . esc_html__( 'Paste the PHP export from ACF or upload one or more .php export files to rebuild field groups, post types, and taxonomies inside ACF.', 'acf' ) . '</p>';

			echo '<form method="post" enctype="multipart/form-data">';
			wp_nonce_field( 'acf_php_importer_action', 'acf_php_importer_nonce' );

			echo '<table class="form-table" role="presentation"><tbody>';
			echo '<tr><th scope="row">' . esc_html__( 'PHP export files', 'acf' ) . '</th><td>';
			echo '<input type="file" name="acf_php_file[]" accept=".php" multiple="multiple" />';
			echo '<p class="description">' . esc_html__( 'Upload the PHP files generated via ACF → Tools → Export → Generate PHP.', 'acf' ) . '</p>';
			echo '</td></tr>';

			echo '<tr><th scope="row">' . esc_html__( 'PHP export code', 'acf' ) . '</th><td>';
			echo '<textarea name="acf_php_code" rows="18" class="large-text code" spellcheck="false"></textarea>';
			echo '<p class="description">' . esc_html__( 'Or paste the generated PHP directly here.', 'acf' ) . '</p>';
			echo '</td></tr>';
			echo '</tbody></table>';

			echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Import Settings', 'acf' ) . '</button></p>';
			echo '</form>';

			echo '<p><em>' . esc_html__( 'The importer will update existing items when keys match, otherwise new items are created.', 'acf' ) . '</em></p>';

			echo '</div>';
		}

		/**
		 * Handles uploaded and pasted PHP definitions.
		 */
		private function handle_import_request() {
			if ( ! isset( $_POST['acf_php_importer_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['acf_php_importer_nonce'] ) ), 'acf_php_importer_action' ) ) {
				$this->errors[] = __( 'Security check failed. Please try again.', 'acf' );
				return;
			}

			$payloads = $this->collect_payloads();

			if ( empty( $payloads ) ) {
				$this->errors[] = __( 'Provide at least one PHP export file or code snippet.', 'acf' );
				return;
			}

			$aggregated = array(
				'field_groups'      => array(),
				'post_types'        => array(),
				'taxonomies'        => array(),
				'enter_title_here'  => array(),
			);

			foreach ( $payloads as $payload ) {
				$parsed = $this->parser->parse( $payload );

				foreach ( $parsed['field_groups'] as $group ) {
					$key = isset( $group['key'] ) ? $group['key'] : ''; // Preserve keyed lookups for dedupe.

					if ( $key ) {
						$aggregated['field_groups'][ $key ] = $group;
					} else {
						$aggregated['field_groups'][] = $group;
					}
				}

				foreach ( $parsed['post_types'] as $post_type ) {
					if ( empty( $post_type['name'] ) ) {
						continue;
					}

					$aggregated['post_types'][ $post_type['name'] ] = $post_type;
				}

				foreach ( $parsed['taxonomies'] as $taxonomy ) {
					if ( empty( $taxonomy['name'] ) ) {
						continue;
					}

					$aggregated['taxonomies'][ $taxonomy['name'] ] = $taxonomy;
				}

				if ( ! empty( $parsed['enter_title_here'] ) ) {
					$aggregated['enter_title_here'] = array_merge( $aggregated['enter_title_here'], $parsed['enter_title_here'] );
				}
			}

			if ( empty( $aggregated['field_groups'] ) && empty( $aggregated['post_types'] ) && empty( $aggregated['taxonomies'] ) ) {
				$this->errors[] = __( 'No supported ACF definitions were detected in the supplied PHP.', 'acf' );
				return;
			}

			$errors             = array();
			$field_group_counts = $this->import_field_groups( array_values( $aggregated['field_groups'] ), $errors );
			$post_type_counts   = $this->import_post_types( array_values( $aggregated['post_types'] ), $aggregated['enter_title_here'], $errors );
			$taxonomy_counts    = $this->import_taxonomies( array_values( $aggregated['taxonomies'] ), $errors );

			if ( $field_group_counts['created'] || $field_group_counts['updated'] ) {
				$this->messages[] = sprintf(
					/* translators: 1: created count, 2: updated count */
					__( 'Field groups imported: %1$d created, %2$d updated.', 'acf' ),
					$field_group_counts['created'],
					$field_group_counts['updated']
				);
			}

			if ( $post_type_counts['created'] || $post_type_counts['updated'] ) {
				$this->messages[] = sprintf(
					__( 'Post types imported: %1$d created, %2$d updated.', 'acf' ),
					$post_type_counts['created'],
					$post_type_counts['updated']
				);
			}

			if ( $taxonomy_counts['created'] || $taxonomy_counts['updated'] ) {
				$this->messages[] = sprintf(
					__( 'Taxonomies imported: %1$d created, %2$d updated.', 'acf' ),
					$taxonomy_counts['created'],
					$taxonomy_counts['updated']
				);
			}

			if ( empty( $this->messages ) ) {
				$this->messages[] = __( 'Nothing new to import. Definitions already match existing ACF items.', 'acf' );
			}

			if ( ! empty( $errors ) ) {
				$this->errors = array_merge( $this->errors, $errors );
			}
		}

		/**
		 * Reads uploaded files and pasted code.
		 *
		 * @return string[]
		 */
		private function collect_payloads() {
			$payloads = array();

			if ( ! empty( $_FILES['acf_php_file'] ) ) {
				$files = $_FILES['acf_php_file'];

				if ( is_array( $files['tmp_name'] ) ) {
					foreach ( $files['tmp_name'] as $index => $tmp_name ) {
						if ( ! isset( $files['error'][ $index ] ) || UPLOAD_ERR_OK !== $files['error'][ $index ] ) {
							continue;
						}

						$contents = file_get_contents( $tmp_name );

						if ( false !== $contents ) {
							$payloads[] = $contents;
						}
					}
				} elseif ( isset( $files['tmp_name'] ) && UPLOAD_ERR_OK === $files['error'] ) {
					$contents = file_get_contents( $files['tmp_name'] );

					if ( false !== $contents ) {
						$payloads[] = $contents;
					}
				}
			}

			if ( ! empty( $_POST['acf_php_code'] ) ) {
				$code = trim( wp_unslash( $_POST['acf_php_code'] ) );

				if ( '' !== $code ) {
					$payloads[] = $code;
				}
			}

			return array_values(
				array_filter(
					$payloads,
					static function( $value ) {
						return '' !== trim( (string) $value );
					}
				)
			);
		}

		/**
		 * Imports field groups via ACF importer.
		 *
		 * @param array $field_groups Field group arrays.
		 * @param array $errors       Reference for error messages.
		 * @return array Created/updated counts.
		 */
		private function import_field_groups( array $field_groups, array &$errors ) {
			$counts = array(
				'created' => 0,
				'updated' => 0,
			);

			if ( empty( $field_groups ) ) {
				return $counts;
			}

			foreach ( $field_groups as $field_group ) {
				if ( empty( $field_group['title'] ) ) {
					$errors[] = __( 'Skipped a field group without a title.', 'acf' );
					continue;
				}

				if ( empty( $field_group['key'] ) ) {
					$errors[] = sprintf(
						__( 'Skipped field group "%s" because it has no key.', 'acf' ),
						$field_group['title']
					);
					continue;
				}

				try {
					$field_group = acf_prepare_field_group_for_import( $field_group );
					$existing    = acf_get_field_group( $field_group['key'] );

					if ( $existing && isset( $existing['ID'] ) ) {
						$field_group['ID'] = $existing['ID'];
					}

					acf_import_field_group( $field_group );

					if ( ! empty( $existing ) ) {
						$counts['updated']++;
					} else {
						$counts['created']++;
					}
				} catch ( Exception $exception ) {
					$errors[] = sprintf(
						__( 'Field group "%1$s" failed to import: %2$s', 'acf' ),
						$field_group['title'],
						$exception->getMessage()
					);
				}
			}

			return $counts;
		}

		/**
		 * Imports post types using the provided definitions.
		 *
		 * @param array $post_types       Parsed post type definitions.
		 * @param array $enter_title_here Mapping of post type => placeholder text.
		 * @param array $errors           Reference for error messages.
		 * @return array Created/updated counts.
		 */
		private function import_post_types( array $post_types, array $enter_title_here, array &$errors ) {
			$counts = array(
				'created' => 0,
				'updated' => 0,
			);

			if ( empty( $post_types ) ) {
				return $counts;
			}

			$post_type_instance = acf_get_instance( 'ACF_Post_Type' );

			if ( ! $post_type_instance ) {
				$errors[] = __( 'Unable to access the ACF post type manager. Ensure ACF Pro 6.1+ is active.', 'acf' );
				return $counts;
			}

			$existing_by_key = array();

			foreach ( acf_get_acf_post_types() as $existing_post_type ) {
				$existing_by_key[ $existing_post_type['post_type'] ] = $existing_post_type;
			}

			foreach ( $post_types as $definition ) {
				$raw_name = isset( $definition['name'] ) ? $definition['name'] : '';
				$name     = sanitize_key( $raw_name );

				if ( '' === $name ) {
					$errors[] = __( 'Encountered a post type without a valid key, skipping.', 'acf' );
					continue;
				}

				$enter_title_text = isset( $enter_title_here[ $name ] ) ? $enter_title_here[ $name ] : null;

				$converted = $this->convert_post_type_definition( $name, isset( $definition['settings'] ) ? $definition['settings'] : array(), $enter_title_text );

				if ( is_wp_error( $converted ) ) {
					$errors[] = $converted->get_error_message();
					continue;
				}

				$converted['import_source'] = 'php_export';
				$converted['import_date']   = time();

				if ( isset( $existing_by_key[ $converted['post_type'] ] ) ) {
					$existing             = $existing_by_key[ $converted['post_type'] ];
					$converted['ID']       = $existing['ID'];
					$converted['key']      = $existing['key'];
					$counts['updated']++;
				} else {
					if ( empty( $converted['key'] ) ) {
						$converted['key'] = $this->build_internal_key( 'post_type', $converted['post_type'] );
					}

					$counts['created']++;
				}

				acf_import_post_type( $converted );
			}

			return $counts;
		}

		/**
		 * Imports taxonomies defined in the PHP export.
		 *
		 * @param array $taxonomies Parsed taxonomy definitions.
		 * @param array $errors     Reference for error messages.
		 * @return array Created/updated counts.
		 */
		private function import_taxonomies( array $taxonomies, array &$errors ) {
			$counts = array(
				'created' => 0,
				'updated' => 0,
			);

			if ( empty( $taxonomies ) ) {
				return $counts;
			}

			$taxonomy_instance = acf_get_instance( 'ACF_Taxonomy' );

			if ( ! $taxonomy_instance ) {
				$errors[] = __( 'Unable to access the ACF taxonomy manager. Ensure ACF Pro 6.1+ is active.', 'acf' );
				return $counts;
			}

			$existing_by_key = array();

			foreach ( acf_get_acf_taxonomies() as $existing_taxonomy ) {
				$existing_by_key[ $existing_taxonomy['taxonomy'] ] = $existing_taxonomy;
			}

			foreach ( $taxonomies as $definition ) {
				$raw_name = isset( $definition['name'] ) ? $definition['name'] : '';
				$name     = sanitize_key( $raw_name );

				if ( '' === $name ) {
					$errors[] = __( 'Encountered a taxonomy without a valid key, skipping.', 'acf' );
					continue;
				}

				$object_type = isset( $definition['object_type'] ) ? $definition['object_type'] : array();
				$settings    = isset( $definition['settings'] ) ? $definition['settings'] : array();

				$converted = $this->convert_taxonomy_definition( $name, $object_type, $settings );

				if ( is_wp_error( $converted ) ) {
					$errors[] = $converted->get_error_message();
					continue;
				}

				$converted['import_source'] = 'php_export';
				$converted['import_date']   = time();

				if ( isset( $existing_by_key[ $converted['taxonomy'] ] ) ) {
					$existing             = $existing_by_key[ $converted['taxonomy'] ];
					$converted['ID']       = $existing['ID'];
					$converted['key']      = $existing['key'];
					$counts['updated']++;
				} else {
					if ( empty( $converted['key'] ) ) {
						$converted['key'] = $this->build_internal_key( 'taxonomy', $converted['taxonomy'] );
					}

					$counts['created']++;
				}

				acf_import_taxonomy( $converted );
			}

			return $counts;
		}

		/**
		 * Converts register_post_type arguments to an ACF internal array.
		 *
		 * @param string      $name             Post type key.
		 * @param array       $args             register_post_type arguments.
		 * @param string|null $enter_title_text Optional enter title text.
		 * @return array|WP_Error
		 */
		private function convert_post_type_definition( $name, array $args, $enter_title_text = null ) {
			$post_type_instance = acf_get_instance( 'ACF_Post_Type' );

			if ( ! $post_type_instance ) {
				return new WP_Error( 'acf_post_type_missing', __( 'ACF Post Type manager not available.', 'acf' ) );
			}

			$defaults = $post_type_instance->get_settings_array();
			$post_type = sanitize_key( $name );

			if ( '' === $post_type ) {
				return new WP_Error( 'acf_invalid_post_type', __( 'Invalid post type key supplied.', 'acf' ) );
			}

			$data = $defaults;

			$data['post_type'] = $post_type;
			$data['key']       = isset( $args['acf_key'] ) ? (string) $args['acf_key'] : $data['key'];

			if ( isset( $args['labels'] ) && is_array( $args['labels'] ) ) {
				$data['labels'] = array_merge( $data['labels'], $this->stringify_array( $args['labels'] ) );
			}

			$title_source = isset( $data['labels']['name'] ) && '' !== $data['labels']['name'] ? $data['labels']['name'] : '';

			if ( '' === $title_source && isset( $args['label'] ) ) {
				$title_source = (string) $args['label'];
			}

			if ( '' === $title_source && isset( $data['labels']['singular_name'] ) ) {
				$title_source = $data['labels']['singular_name'];
			}

			if ( '' === $title_source ) {
				$title_source = ucwords( str_replace( array( '-', '_' ), ' ', $post_type ) );
			}

			$data['title'] = $title_source;

			if ( isset( $args['description'] ) ) {
				$data['description'] = (string) $args['description'];
			}

			$boolean_keys = array( 'public', 'hierarchical', 'exclude_from_search', 'publicly_queryable', 'show_ui', 'show_in_admin_bar', 'show_in_nav_menus', 'show_in_rest', 'can_export', 'delete_with_user' );

			foreach ( $boolean_keys as $boolean_key ) {
				if ( array_key_exists( $boolean_key, $args ) ) {
					$data[ $boolean_key ] = (bool) $args[ $boolean_key ];
				}
			}

			if ( array_key_exists( 'show_in_menu', $args ) ) {
				if ( is_string( $args['show_in_menu'] ) && '' !== $args['show_in_menu'] ) {
					$data['show_in_menu']     = true;
					$data['admin_menu_parent'] = (string) $args['show_in_menu'];
				} else {
					$data['show_in_menu']     = (bool) $args['show_in_menu'];
					$data['admin_menu_parent'] = '';
				}
			}

			if ( isset( $args['menu_position'] ) ) {
				$data['menu_position'] = is_numeric( $args['menu_position'] ) ? (int) $args['menu_position'] : null;
			}

			if ( isset( $args['menu_icon'] ) ) {
				$data['menu_icon'] = (string) $args['menu_icon'];
			}

			if ( isset( $args['supports'] ) ) {
				if ( false === $args['supports'] ) {
					$data['supports'] = array();
				} else {
					$supports       = is_array( $args['supports'] ) ? $args['supports'] : array( $args['supports'] );
					$data['supports'] = array_values( array_unique( array_filter( array_map( 'strval', $supports ) ) ) );
				}
			}

			if ( isset( $args['taxonomies'] ) ) {
				$taxonomies = is_array( $args['taxonomies'] ) ? $args['taxonomies'] : array( $args['taxonomies'] );
				$data['taxonomies'] = array_values( array_filter( array_map( 'sanitize_key', $taxonomies ) ) );
			}

			if ( isset( $args['has_archive'] ) ) {
				if ( is_string( $args['has_archive'] ) ) {
					$data['has_archive']      = true;
					$data['has_archive_slug'] = sanitize_title( $args['has_archive'] );
				} else {
					$data['has_archive'] = (bool) $args['has_archive'];
				}
			}

			$data['rewrite'] = $defaults['rewrite'];

			if ( array_key_exists( 'rewrite', $args ) ) {
				if ( false === $args['rewrite'] ) {
					$data['rewrite']['permalink_rewrite'] = 'no_permalink';
					$data['rewrite']['slug']              = '';
					$data['rewrite']['with_front']        = true;
					$data['rewrite']['feeds']             = false;
					$data['rewrite']['pages']             = true;
				} elseif ( is_array( $args['rewrite'] ) ) {
					$rewrite_args = $args['rewrite'];
					$custom_slug  = '';

					if ( isset( $rewrite_args['slug'] ) && '' !== $rewrite_args['slug'] && $rewrite_args['slug'] !== $post_type ) {
						$custom_slug = (string) $rewrite_args['slug'];
					}

					$data['rewrite']['permalink_rewrite'] = $custom_slug ? 'custom_permalink' : 'post_type_key';
					$data['rewrite']['slug']              = $custom_slug;

					if ( isset( $rewrite_args['with_front'] ) ) {
						$data['rewrite']['with_front'] = (bool) $rewrite_args['with_front'];
					}

					if ( isset( $rewrite_args['feeds'] ) ) {
						$data['rewrite']['feeds'] = (bool) $rewrite_args['feeds'];
					}

					if ( isset( $rewrite_args['pages'] ) ) {
						$data['rewrite']['pages'] = (bool) $rewrite_args['pages'];
					}
				}
			}

			$data['query_var'] = $defaults['query_var'];

			if ( array_key_exists( 'query_var', $args ) ) {
				if ( false === $args['query_var'] ) {
					$data['query_var'] = 'none';
				} elseif ( is_string( $args['query_var'] ) && '' !== $args['query_var'] && $args['query_var'] !== $post_type ) {
					$data['query_var']      = 'custom_query_var';
					$data['query_var_name'] = (string) $args['query_var'];
				}
			}

			if ( isset( $args['rest_base'] ) ) {
				$data['rest_base'] = (string) $args['rest_base'];
			}

			if ( isset( $args['rest_namespace'] ) ) {
				$data['rest_namespace'] = (string) $args['rest_namespace'];
			}

			if ( isset( $args['rest_controller_class'] ) ) {
				$data['rest_controller_class'] = (string) $args['rest_controller_class'];
			}

			if ( isset( $args['register_meta_box_cb'] ) ) {
				$data['register_meta_box_cb'] = (string) $args['register_meta_box_cb'];
			}

			if ( isset( $args['capability_type'] ) ) {
				$capability_type = $args['capability_type'];

				if ( is_array( $capability_type ) ) {
					$data['rename_capabilities']       = true;
					$data['singular_capability_name'] = isset( $capability_type[0] ) ? (string) $capability_type[0] : '';
					$data['plural_capability_name']   = isset( $capability_type[1] ) ? (string) $capability_type[1] : '';
				} elseif ( is_string( $capability_type ) && 'post' !== $capability_type ) {
					$data['rename_capabilities']       = true;
					$data['singular_capability_name'] = (string) $capability_type;
					$data['plural_capability_name']   = $capability_type . 's';
				}
			}

			if ( isset( $args['map_meta_cap'] ) && $args['map_meta_cap'] ) {
				$data['rename_capabilities'] = true;
			}

			$data = $this->merge_graphql_settings( $data, $args );

			if ( $enter_title_text ) {
				$data['enter_title_here'] = (string) $enter_title_text;
			}

			$data['advanced_configuration'] = true;

			return $data;
		}

		/**
		 * Converts register_taxonomy arguments to an ACF internal array.
		 *
		 * @param string       $name        Taxonomy key.
		 * @param array|string $object_type Object type(s).
		 * @param array        $args        register_taxonomy arguments.
		 * @return array|WP_Error
		 */
		private function convert_taxonomy_definition( $name, $object_type, array $args ) {
			$taxonomy_instance = acf_get_instance( 'ACF_Taxonomy' );

			if ( ! $taxonomy_instance ) {
				return new WP_Error( 'acf_taxonomy_missing', __( 'ACF Taxonomy manager not available.', 'acf' ) );
			}

			$defaults = $taxonomy_instance->get_settings_array();
			$taxonomy = sanitize_key( $name );

			if ( '' === $taxonomy ) {
				return new WP_Error( 'acf_invalid_taxonomy', __( 'Invalid taxonomy key supplied.', 'acf' ) );
			}

			$objects = is_array( $object_type ) ? $object_type : array( $object_type );
			$objects = array_values( array_filter( array_map( 'sanitize_key', $objects ) ) );

			$data = $defaults;

			$data['taxonomy']    = $taxonomy;
			$data['object_type'] = $objects;
			$data['key']         = isset( $args['acf_key'] ) ? (string) $args['acf_key'] : $data['key'];

			if ( isset( $args['labels'] ) && is_array( $args['labels'] ) ) {
				$data['labels'] = array_merge( $data['labels'], $this->stringify_array( $args['labels'] ) );
			}

			$title_source = isset( $data['labels']['name'] ) && '' !== $data['labels']['name'] ? $data['labels']['name'] : '';

			if ( '' === $title_source && isset( $data['labels']['singular_name'] ) ) {
				$title_source = $data['labels']['singular_name'];
			}

			if ( '' === $title_source ) {
				$title_source = ucwords( str_replace( array( '-', '_' ), ' ', $taxonomy ) );
			}

			$data['title'] = $title_source;

			if ( isset( $args['description'] ) ) {
				$data['description'] = (string) $args['description'];
			}

			$boolean_keys = array( 'public', 'publicly_queryable', 'hierarchical', 'show_ui', 'show_in_menu', 'show_in_nav_menus', 'show_in_rest', 'show_tagcloud', 'show_in_quick_edit', 'show_admin_column', 'sort' );

			foreach ( $boolean_keys as $boolean_key ) {
				if ( array_key_exists( $boolean_key, $args ) ) {
					$data[ $boolean_key ] = (bool) $args[ $boolean_key ];
				}
			}

			if ( isset( $args['rest_base'] ) ) {
				$data['rest_base'] = (string) $args['rest_base'];
			}

			if ( isset( $args['rest_namespace'] ) ) {
				$data['rest_namespace'] = (string) $args['rest_namespace'];
			}

			if ( isset( $args['rest_controller_class'] ) ) {
				$data['rest_controller_class'] = (string) $args['rest_controller_class'];
			}

			if ( isset( $args['capabilities'] ) && is_array( $args['capabilities'] ) ) {
				foreach ( $args['capabilities'] as $cap_key => $cap_value ) {
					$data['capabilities'][ $cap_key ] = (string) $cap_value;
				}
			}

			$data['rewrite'] = $defaults['rewrite'];

			if ( array_key_exists( 'rewrite', $args ) ) {
				if ( false === $args['rewrite'] ) {
					$data['rewrite']['permalink_rewrite']    = 'no_permalink';
					$data['rewrite']['slug']                 = '';
					$data['rewrite']['with_front']           = true;
					$data['rewrite']['rewrite_hierarchical'] = false;
				} elseif ( is_array( $args['rewrite'] ) ) {
					$rewrite_args = $args['rewrite'];
					$custom_slug  = '';

					if ( isset( $rewrite_args['slug'] ) && '' !== $rewrite_args['slug'] && $rewrite_args['slug'] !== $taxonomy ) {
						$custom_slug = (string) $rewrite_args['slug'];
					}

					$data['rewrite']['permalink_rewrite'] = $custom_slug ? 'custom_permalink' : 'taxonomy_key';
					$data['rewrite']['slug']              = $custom_slug;

					if ( isset( $rewrite_args['with_front'] ) ) {
						$data['rewrite']['with_front'] = (bool) $rewrite_args['with_front'];
					}

					if ( isset( $rewrite_args['hierarchical'] ) ) {
						$data['rewrite']['rewrite_hierarchical'] = (bool) $rewrite_args['hierarchical'];
					}
				}
			}

			$data['query_var'] = $defaults['query_var'];

			if ( array_key_exists( 'query_var', $args ) ) {
				if ( false === $args['query_var'] ) {
					$data['query_var'] = 'none';
				} elseif ( is_string( $args['query_var'] ) && '' !== $args['query_var'] && $args['query_var'] !== $taxonomy ) {
					$data['query_var']      = 'custom_query_var';
					$data['query_var_name'] = (string) $args['query_var'];
				}
			}

			if ( isset( $args['default_term'] ) ) {
				$default_term = $args['default_term'];

				if ( is_array( $default_term ) ) {
					$data['default_term']['default_term_enabled']     = true;
					$data['default_term']['default_term_name']        = isset( $default_term['name'] ) ? (string) $default_term['name'] : '';
					$data['default_term']['default_term_slug']        = isset( $default_term['slug'] ) ? (string) $default_term['slug'] : '';
					$data['default_term']['default_term_description'] = isset( $default_term['description'] ) ? (string) $default_term['description'] : '';
				} elseif ( is_string( $default_term ) && '' !== $default_term ) {
					$data['default_term']['default_term_enabled'] = true;
					$data['default_term']['default_term_name']    = $default_term;
				}
			}

			if ( isset( $args['meta_box_cb'] ) ) {
				if ( false === $args['meta_box_cb'] ) {
					$data['meta_box']    = 'disabled';
					$data['meta_box_cb'] = '';
				} elseif ( is_string( $args['meta_box_cb'] ) && '' !== $args['meta_box_cb'] ) {
					$data['meta_box']    = 'custom';
					$data['meta_box_cb'] = (string) $args['meta_box_cb'];

					if ( isset( $args['meta_box_sanitize_cb'] ) ) {
						$data['meta_box_sanitize_cb'] = (string) $args['meta_box_sanitize_cb'];
					}
				}
			}

			$data = $this->merge_graphql_settings( $data, $args );

			$data['advanced_configuration'] = true;

			return $data;
		}

		/**
		 * Builds a unique ACF internal key for the provided identifier.
		 *
		 * @param string $prefix     Prefix (post_type|taxonomy).
		 * @param string $identifier Identifier to hash.
		 * @return string
		 */
		private function build_internal_key( $prefix, $identifier ) {
			$slug = function_exists( 'acf_slugify' ) ? acf_slugify( $identifier, '_' ) : sanitize_key( $identifier );

			if ( '' === $slug ) {
				$slug = substr( md5( $identifier . wp_rand() ), 0, 10 );
			}

			return $prefix . '_' . $slug;
		}

		/**
		 * Merges GraphQL-specific settings from raw export arguments.
		 *
		 * @param array $data Current ACF-ready data.
		 * @param array $args Raw settings captured from the export.
		 * @return array
		 */
		private function merge_graphql_settings( array $data, array $args ) {
			if ( array_key_exists( 'show_in_graphql', $args ) ) {
				$data['show_in_graphql'] = (bool) $args['show_in_graphql'];
			}

			foreach ( $args as $key => $value ) {
				if ( ! is_string( $key ) || strpos( $key, 'graphql_' ) !== 0 ) {
					continue;
				}

				if ( is_array( $value ) ) {
					$data[ $key ] = $this->stringify_array( $value );
				} elseif ( is_bool( $value ) ) {
					$data[ $key ] = $value;
				} elseif ( is_numeric( $value ) ) {
					$data[ $key ] = $value + 0;
				} else {
					$data[ $key ] = (string) $value;
				}
			}

			return $data;
		}

		/**
		 * Recursively stringifies array values (used for labels).
		 *
		 * @param array $values Raw values.
		 * @return array
		 */
		private function stringify_array( array $values ) {
			foreach ( $values as $key => $value ) {
				if ( is_array( $value ) ) {
					$values[ $key ] = $this->stringify_array( $value );
				} elseif ( is_bool( $value ) ) {
					$values[ $key ] = $value;
				} else {
					$values[ $key ] = (string) $value;
				}
			}

			return $values;
		}
	}

	ACF_PHP_Importer_Tool::instance();
}

if ( ! class_exists( 'ACF_PHP_Importer_Parser' ) ) {
	class ACF_PHP_Importer_Parser {
		/**
		 * Parses PHP export code for supported ACF definitions.
		 *
		 * @param string $code Raw PHP code.
		 * @return array
		 */
		public function parse( $code ) {
			$code = $this->strip_php_tags( $code );

			$result = array(
				'field_groups'     => array(),
				'post_types'       => array(),
				'taxonomies'       => array(),
				'enter_title_here' => array(),
			);

			if ( '' === $code ) {
				return $result;
			}

			foreach ( $this->extract_function_calls( $code, 'acf_add_local_field_group' ) as $arguments ) {
				$args = $this->parse_arguments( $arguments );

				if ( empty( $args ) ) {
					continue;
				}

				$field_group = $this->evaluate_expression( $args[0] );

				if ( is_array( $field_group ) ) {
					$result['field_groups'][] = $field_group;
				}
			}

			foreach ( $this->extract_function_calls( $code, 'register_post_type' ) as $arguments ) {
				$args = $this->parse_arguments( $arguments );

				if ( count( $args ) < 2 ) {
					continue;
				}

				$name    = $this->evaluate_expression( $args[0] );
				$settings = $this->evaluate_expression( $args[1] );

				if ( is_string( $name ) && is_array( $settings ) ) {
					$result['post_types'][] = array(
						'name'     => $name,
						'settings' => $settings,
					);
				}
			}

			foreach ( $this->extract_function_calls( $code, 'register_taxonomy' ) as $arguments ) {
				$args = $this->parse_arguments( $arguments );

				if ( count( $args ) < 2 ) {
					continue;
				}

				$taxonomy   = $this->evaluate_expression( $args[0] );
				$objectType = $this->evaluate_expression( $args[1] );
				$settings   = array();

				if ( isset( $args[2] ) ) {
					$settings = $this->evaluate_expression( $args[2] );
				}

				if ( is_string( $taxonomy ) ) {
					$result['taxonomies'][] = array(
						'name'        => $taxonomy,
						'object_type' => $objectType,
						'settings'    => is_array( $settings ) ? $settings : array(),
					);
				}
			}

			$result['enter_title_here'] = $this->parse_enter_title_filter( $code );

			return $result;
		}

		/**
		 * Removes PHP opening/closing tags.
		 *
		 * @param string $code Raw code.
		 * @return string
		 */
		private function strip_php_tags( $code ) {
			$code = trim( $code );

			if ( 0 === strpos( $code, '<?php' ) ) {
				$code = substr( $code, 5 );
			} elseif ( 0 === strpos( $code, '<?' ) ) {
				$code = substr( $code, 2 );
			}

			if ( substr( $code, -2 ) === '?>' ) {
				$code = substr( $code, 0, -2 );
			}

			return trim( $code );
		}

		/**
		 * Extracts function call argument strings from code.
		 *
		 * @param string $code          Source code.
		 * @param string $function_name Target function.
		 * @return array
		 */
		private function extract_function_calls( $code, $function_name ) {
			$tokens = token_get_all( '<?php ' . $code );
			$calls  = array();
			$target = strtolower( $function_name );

			$collecting           = false;
			$expecting_parenthesis = false;
			$depth                = 0;
			$buffer               = '';
			$previous_significant = null;

			foreach ( $tokens as $token ) {
				if ( $collecting ) {
					$text = is_array( $token ) ? $token[1] : $token;

					if ( '(' === $text ) {
						$depth++;
						$buffer .= $text;
						continue;
					}

					if ( ')' === $text ) {
						$depth--;

						if ( $depth < 0 ) {
							$collecting = false;
							$buffer     = '';
							continue;
						}

						if ( 0 === $depth ) {
							$calls[]     = trim( $buffer );
							$collecting = false;
							$buffer     = '';
							continue;
						}

						$buffer .= $text;
						continue;
					}

					$buffer .= $text;
					continue;
				}

				if ( $expecting_parenthesis ) {
					$text = is_array( $token ) ? $token[1] : $token;

					if ( '(' === $text ) {
						$collecting           = true;
						$expecting_parenthesis = false;
						$depth                = 1;
						$buffer               = '';
						continue;
					}

					if ( ! ctype_space( $text ) ) {
						$expecting_parenthesis = false;
					}

					continue;
				}

				if ( is_array( $token ) ) {
					list( $token_type, $token_text ) = $token;

					if ( T_STRING === $token_type && strtolower( $token_text ) === $target ) {
						if ( ! in_array( $previous_significant, array( T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
							$expecting_parenthesis = true;
						}
					}

					if ( ! in_array( $token_type, array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
						$previous_significant = $token_type;
					}
				} else {
					if ( trim( $token ) !== '' ) {
						$previous_significant = null;
					}
				}
			}

			return $calls;
		}

		/**
		 * Splits argument list string into individual arguments.
		 *
		 * @param string $argument_string Argument string without surrounding parentheses.
		 * @return array
		 */
		private function parse_arguments( $argument_string ) {
			$length  = strlen( $argument_string );
			$depth   = 0;
			$result  = array();
			$current = '';
			$in_string = false;
			$string_char = '';

			for ( $index = 0; $index < $length; $index++ ) {
				$char = $argument_string[ $index ];

				if ( $in_string ) {
					$current .= $char;

					if ( $char === $string_char && '\\' !== $this->previous_char( $argument_string, $index ) ) {
						$in_string = false;
					}

					continue;
				}

				if ( '\'' === $char || '"' === $char ) {
					$in_string   = true;
					$string_char = $char;
					$current    .= $char;
					continue;
				}

				if ( '(' === $char || '[' === $char || '{' === $char ) {
					$depth++;
					$current .= $char;
					continue;
				}

				if ( ')' === $char || ']' === $char || '}' === $char ) {
					$depth--;
					$current .= $char;
					continue;
				}

				if ( ',' === $char && 0 === $depth ) {
					$result[] = trim( $current );
					$current  = '';
					continue;
				}

				$current .= $char;
			}

			if ( '' !== trim( $current ) ) {
				$result[] = trim( $current );
			}

			return $result;
		}

		/**
		 * Evaluates a PHP expression and returns the resulting value.
		 *
		 * @param string $expression Expression to evaluate.
		 * @return mixed|null
		 */
		private function evaluate_expression( $expression ) {
			$expression = trim( $expression );

			if ( '' === $expression ) {
				return null;
			}

			if ( ';' === substr( $expression, -1 ) ) {
				$expression = substr( $expression, 0, -1 );
			}

			try {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_traversal_eval -- Controlled evaluation of exported arrays only.
				return eval( 'return ' . $expression . ';' );
			} catch ( Throwable $throwable ) {
				return null;
			}
		}

		/**
		 * Parses the enter_title_here filter block for placeholder mappings.
		 *
		 * @param string $code Source code.
		 * @return array
		 */
		private function parse_enter_title_filter( $code ) {
			$map = array();

			if ( ! preg_match( '/add_filter\s*\(\s*[\"\']enter_title_here[\"\'].*?switch\s*\(\s*\\?\$post->post_type\s*\)\s*{(.*?)}\s*return/s', $code, $matches ) ) {
				return $map;
			}

			$body = $matches[1];

			if ( preg_match_all( '/case\s*[\"\']([^\"\']+)[\"\']\s*:\s*return\s*[\"\']([^\"\']*)[\"\']\s*;/s', $body, $cases, PREG_SET_ORDER ) ) {
				foreach ( $cases as $case ) {
					$map[ $case[1] ] = stripcslashes( $case[2] );
				}
			}

			return $map;
		}

		/**
		 * Returns the previous character in the string if available.
		 *
		 * @param string $string Source string.
		 * @param int    $index  Current index.
		 * @return string|null
		 */
		private function previous_char( $string, $index ) {
			return $index > 0 ? $string[ $index - 1 ] : null;
		}
	}
}

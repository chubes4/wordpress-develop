<?php

/**
 * @group themes
 * @covers ::wp_has_active_theme
 * @covers ::wp_using_themes
 * @covers ::wp_render_headless_response
 */
class Tests_Theme_Headless extends WP_UnitTestCase {
	private $original_theme;

	public function set_up() {
		parent::set_up();
		$this->original_theme = get_stylesheet();
		switch_theme( '' );
	}

	public function tear_down() {
		switch_theme( $this->original_theme );
		delete_option( 'theme_switched' );
		delete_option( 'theme_switched_from_headless' );
		parent::tear_down();
	}

	public function test_no_theme_paths_or_data() {
		$this->assertFalse( wp_has_active_theme() );
		$this->assertFalse( wp_using_themes() );
		$this->assertSame( '', get_template_directory() );
		$this->assertSame( '', get_stylesheet_directory() );
		$this->assertSame( '', locate_template( 'index.php' ) );
		$this->assertSame( array(), wp_get_active_and_valid_themes() );
		$this->assertFalse( wp_get_theme()->exists() );
		$this->assertFalse( wp_is_block_theme() );
		$this->assertFalse( wp_theme_has_theme_json() );
		$this->assertSame( array(), get_block_templates() );
		$this->assertNotEmpty( wp_get_global_settings( array( 'color', 'palette', 'default' ) ) );
		$this->assertFalse( get_theme_mod( 'custom_logo' ) );
		$this->assertFalse( current_theme_supports( 'custom-logo' ) );
		$this->assertSame( '', get_theme_file_path( 'theme.json' ) );
		$this->assertSame( '', wp_get_custom_css() );
		wp_enqueue_global_styles();

		ob_start();
		wp_print_font_faces();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_validation_leaves_the_intentionally_empty_options_alone() {
		$this->assertTrue( validate_current_theme() );
		$this->assertSame( '', get_option( 'template' ) );
		$this->assertSame( '', get_option( 'stylesheet' ) );
	}

	public function test_validation_repairs_a_missing_theme() {
		update_option( 'template', 'missing-theme' );
		update_option( 'stylesheet', 'missing-theme' );
		wp_set_template_globals();

		$this->assertFalse( wp_has_active_theme() );
		$this->assertFalse( validate_current_theme() );
		$this->assertTrue( wp_has_active_theme() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_public_headless_requests() {
		define( 'WP_USE_THEMES', true );
		$this->assertFalse( wp_using_themes() );

		$statuses = array();
		add_filter(
			'status_header',
			static function ( $header, $code ) use ( &$statuses ) {
				$statuses[] = $code;
				return $header;
			},
			10,
			2
		);

		$headers = array();
		add_filter(
			'wp_headless_response',
			static function ( $response ) use ( &$headers ) {
				$headers = $response['headers'];
				return $response;
			}
		);

		// The CLI SAPI does not expose header() calls. Verify that REST discovery
		// runs by observing its lookup of the REST API URL during template_redirect.
		$discovery_sent = false;
		add_filter(
			'rest_url',
			static function ( $url ) use ( &$discovery_sent ) {
				if ( doing_action( 'template_redirect' ) ) {
					$discovery_sent = true;
				}
				return $url;
			}
		);
		add_filter( 'redirect_canonical', '__return_false' );

		$this->go_to( home_url( '/' ) );
		$this->assertStringContainsString( 'This site has no frontend.', $this->load_frontend() );
		$this->assertSame( 200, end( $statuses ) );
		$this->assertContains( 'X-Robots-Tag: noindex', $headers );
		$this->assertTrue( $discovery_sent );

		$post_id = self::factory()->post->create();
		$this->go_to( get_permalink( $post_id ) );
		$this->assertFalse( is_404(), 'The post exists, but it has no frontend.' );
		$this->assertStringContainsString( 'This site has no frontend.', $this->load_frontend() );
		$this->assertSame( 404, end( $statuses ) );

		add_filter(
			'wp_headless_response',
			static function ( $response ) {
				$response['status'] = 503;
				$response['body']   = 'Try again later';
				return $response;
			}
		);
		$this->assertSame( 'Try again later', $this->load_frontend() );
		$this->assertSame( 503, end( $statuses ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_plugin_supplies_a_frontend() {
		define( 'WP_USE_THEMES', true );
		add_filter( 'wp_has_frontend', '__return_true' );
		add_filter( 'wp_should_output_buffer_template_for_enhancement', '__return_false' );
		add_filter(
			'template_include',
			static function () {
				return DIR_TESTDATA . '/plugins/headless-frontend-template.php';
			}
		);

		$this->go_to( home_url( '/' ) );
		$this->assertFalse( wp_has_active_theme() );
		$this->assertTrue( wp_using_themes() );
		$this->assertSame( 'Plugin frontend', $this->load_frontend() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_activation_and_deactivation() {
		define( 'WP_USE_THEMES', true );
		switch_theme( $this->original_theme );
		$this->assertTrue( wp_has_active_theme() );
		$this->assertTrue( wp_using_themes() );
		$this->assertNotSame( '', locate_template( 'index.php' ) );
		$switches = did_action( 'after_switch_theme' );
		check_theme_switched();
		$this->assertSame( $switches + 1, did_action( 'after_switch_theme' ) );

		switch_theme( '' );
		$this->assertFalse( wp_has_active_theme() );
		$this->assertFalse( wp_using_themes() );
	}

	public function test_rest_active_themes_is_empty() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'GET', '/wp/v2/themes' );
		$request->set_query_params( array( 'status' => 'active' ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );
	}

	private function load_frontend() {
		ob_start();
		require ABSPATH . WPINC . '/template-loader.php';
		return ob_get_clean();
	}
}

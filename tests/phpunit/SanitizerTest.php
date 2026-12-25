<?php
/**
 * Validation of variation data.
 *
 * @package Windrose\Livery
 */

use Windrose\Livery\Fonts;
use Windrose\Livery\Sanitizer;

/**
 * @covers \Windrose\Livery\Sanitizer
 */
class SanitizerTest extends Livery_TestCase {

	private function map(): callable {
		return static fn( string $src ): string => Fonts::PREFIX . '0123456789abcdef-' . basename( $src );
	}

	public function test_a_brand_variation_is_kept_whole(): void {
		$raw = $this->brand();
		$raw['settings']['typography']['fontFamilies'] = $this->brand_fonts()['fontFamilies'];
		$raw['settings']['layout']                     = array(
			'contentSize' => '700px',
			'wideSize'    => '1200px',
		);
		$raw['settings']['custom']                     = array( 'line-height' => array( 'body' => '1.6' ) );
		$clean = Sanitizer::clean( $raw, 'Fallback', false, $this->map() );

		$this->assertIsArray( $clean );
		$this->assertSame( 'Harbour Brand', $clean['title'] );
		$this->assertSame( array(), $clean['notes'] );
		$this->assertSame( $raw['settings']['color'], $clean['data']['settings']['color'] );
		$this->assertSame( $raw['settings']['layout'], $clean['data']['settings']['layout'] );
		$this->assertSame( $raw['settings']['custom'], $clean['data']['settings']['custom'] );
		$this->assertSame( $raw['styles'], $clean['data']['styles'], 'Preset references stay as written (var:preset|...).' );
		$families = $clean['data']['settings']['typography']['fontFamilies'];
		$this->assertSame( 'windrose-livery:0123456789abcdef-anchorage-400-normal.woff2', $families[0]['fontFace'][0]['src'][0] );
		$this->assertSame( 'Capstan, system-ui, sans-serif', $families[1]['fontFamily'] );
	}

	public function test_unknown_keys_files_and_unsafe_values_are_left_out_and_reported(): void {
		$raw                                  = $this->brand();
		$raw['templateParts']                 = array( array( 'name' => 'header' ) );
		$raw['settings']['bogus']             = true;
		$raw['settings']['custom']['bad']     = 'red; } body { display: none';
		$raw['styles']['color']['background'] = 'url(https://evil.example/x.png)';
		$raw['styles']['blocks']['core/group']['background']['backgroundImage'] = array( 'url' => 'https://evil.example/x.png' );
		$raw['styles']['blocks']['core/paragraph']['typography']['fontSize']    = 'expression(alert(1))';
		$clean = Sanitizer::clean( $raw, 'Fallback', true, $this->map() );

		$this->assertIsArray( $clean );
		$this->assertArrayNotHasKey( 'bogus', $clean['data']['settings'] );
		$this->assertArrayNotHasKey( 'custom', $clean['data']['settings'] );
		$this->assertArrayNotHasKey( 'color', $clean['data']['styles'] );
		$this->assertArrayNotHasKey( 'blocks', $clean['data']['styles'] );
		$notes = implode( "\n", $clean['notes'] );
		$this->assertStringContainsString( 'templateParts', $notes );
		$this->assertStringContainsString( 'settings › bogus', $notes );
		$this->assertStringContainsString( 'settings › custom › bad', $notes );
		$this->assertStringContainsString( 'styles › color › background (it would load a file)', $notes );
		$this->assertStringContainsString( 'backgroundImage', $notes );
		$this->assertStringContainsString( 'core/paragraph › typography › fontSize', $notes );
		$this->assertStringNotContainsString( 'evil.example', (string) wp_json_encode( $clean['data'] ) );
	}

	public function test_custom_css_needs_the_rights_and_never_loads_files(): void {
		$raw                  = $this->brand();
		$raw['styles']['css'] = '.wp-site-blocks { padding: 1rem; }';
		$raw['styles']['blocks']['core/button']['css'] = '& { letter-spacing: 1px; }';

		$without = Sanitizer::clean( $raw, 'F', false );
		$this->assertArrayNotHasKey( 'css', $without['data']['styles'] );
		$this->assertFalse( $without['css'] );
		$this->assertStringContainsString( 'custom CSS', implode( ' ', $without['notes'] ) );

		$with = Sanitizer::clean( $raw, 'F', true );
		$this->assertSame( '.wp-site-blocks { padding: 1rem; }', $with['data']['styles']['css'] );
		$this->assertSame( '& { letter-spacing: 1px; }', $with['data']['styles']['blocks']['core/button']['css'] );
		$this->assertTrue( $with['css'] );

		foreach ( array( '@import url(https://evil.example/a.css);', 'body { background: url(x.png) }', '</style><script>alert(1)</script>' ) as $css ) {
			$raw['styles']['css'] = $css;
			$clean                = Sanitizer::clean( $raw, 'F', true );
			$this->assertArrayNotHasKey( 'css', $clean['data']['styles'], $css );
		}
	}

	public function test_fonts_from_other_hosts_or_missing_files_are_left_out(): void {
		$raw = $this->brand();
		$raw['settings']['typography']['fontFamilies'] = array(
			array(
				'name'       => 'Remote',
				'slug'       => 'remote',
				'fontFamily' => 'Remote, sans-serif',
				'fontFace'   => array(
					array(
						'fontFamily' => 'Remote',
						'src'        => array( 'https://fonts.example.com/remote.woff2', '//cdn.example.com/r.woff2', 'data:font/woff2;base64,AAAA' ),
					),
				),
			),
			array(
				'name'       => 'Bad; name',
				'slug'       => 'bad',
				'fontFamily' => 'Bad; } body { color: red',
			),
			array(
				'name'       => 'System',
				'slug'       => 'system',
				'fontFamily' => 'system-ui, sans-serif',
			),
		);
		$clean    = Sanitizer::clean( $raw, 'F', false, static fn(): ?string => null );
		$families = $clean['data']['settings']['typography']['fontFamilies'];
		$this->assertSame( array( 'remote', 'system' ), array_column( $families, 'slug' ) );
		$this->assertArrayNotHasKey( 'fontFace', $families[0] );
		$notes = implode( "\n", $clean['notes'] );
		$this->assertStringContainsString( 'never loaded from another host', $notes );
		$this->assertStringContainsString( 'Bad; name', $notes );
		$this->assertStringContainsString( 'no usable font file', $notes );
	}

	public function test_files_that_are_not_full_variations_are_refused(): void {
		$this->assertWPError(
			Sanitizer::clean(
				array(
					'blockTypes' => array( 'core/group' ),
					'styles'     => array(),
				),
				'F',
				false
			)
		);
		$this->assertWPError(
			Sanitizer::clean(
				array(
					'version' => 99,
					'styles'  => array( 'color' => array() ),
				),
				'F',
				false
			)
		);
		$this->assertWPError( Sanitizer::clean( array( 'styles' => array( 'a', 'b' ) ), 'F', false ) );
		$this->assertWPError( Sanitizer::clean( array( 'title' => 'Only a title' ), 'F', false ) );
		$this->assertWPError( Sanitizer::clean( array( 'styles' => array( 'spacing' => array( 'blockGap' => '1rem' ) ) ), '', false ) );
	}

	public function test_title_falls_back_to_the_file_name_and_is_cleaned(): void {
		$raw = $this->brand();
		unset( $raw['title'] );
		$this->assertSame( 'My Brand', Sanitizer::clean( $raw, 'My Brand', false )['title'] );
		$raw['title'] = '<b>Bold</b> brand';
		$this->assertSame( 'Bold brand', Sanitizer::clean( $raw, 'F', false )['title'] );
	}

	public function test_an_older_theme_json_version_is_migrated(): void {
		$raw            = $this->brand();
		$raw['version'] = 2;
		$clean          = Sanitizer::clean( $raw, 'F', false );
		$this->assertIsArray( $clean );
		$this->assertSame( $raw['settings']['color']['palette'], $clean['data']['settings']['color']['palette'] );
	}

	public function test_only_the_presets_wordpress_kept_are_stored(): void {
		$raw                                        = $this->brand();
		$raw['settings']['color']['palette'][]      = array(
			'color' => 'red}body{display:none',
			'name'  => 'Hostile value',
			'slug'  => 'hostile',
		);
		$raw['settings']['color']['palette'][]      = array(
			'color' => '#000000',
			'name'  => 'Hostile slug',
			'slug'  => 'x"><script>',
		);
		$raw['settings']['typography']['fontSizes'] = array(
			array(
				'size' => '1rem',
				'name' => 'Medium',
				'slug' => 'medium',
			),
			array(
				'size' => '2rem}html{font-size:99px',
				'name' => 'Hostile size',
				'slug' => 'hostile-size',
			),
		);
		$raw['settings']['blocks']['core/button']['color']['palette'] = array(
			array(
				'color' => 'blue}a{color:red',
				'name'  => 'Hostile in a block',
				'slug'  => 'hostile-block',
			),
		);
		// WordPress's check also refuses rgba() outside gradients: such an entry is left out and named, not kept by its neighbor.
		$raw['settings']['shadow']['presets'] = array(
			array(
				'name'   => 'Soft',
				'slug'   => 'soft',
				'shadow' => '0 2px 8px rgba(0, 0, 0, 0.08)',
			),
			array(
				'name'   => 'Hard',
				'slug'   => 'hard',
				'shadow' => '4px 4px 0 0 #221308',
			),
		);
		$clean                                = Sanitizer::clean( $raw, 'Fallback', false );

		$this->assertIsArray( $clean );
		$settings = $clean['data']['settings'];
		$this->assertSame( array( 'hard' ), array_column( $settings['shadow']['presets'], 'slug' ) );
		$this->assertStringContainsString( 'settings › shadow › presets › soft', implode( "\n", $clean['notes'] ) );
		$this->assertSame( array( 'base', 'contrast', 'accent-1' ), array_column( $settings['color']['palette'], 'slug' ), 'The good colors stay, in their order.' );
		$this->assertSame( $this->brand()['settings']['color']['palette'], $settings['color']['palette'] );
		$this->assertSame( array( 'medium' ), array_column( $settings['typography']['fontSizes'], 'slug' ) );
		$this->assertArrayNotHasKey( 'blocks', $settings, 'A list with nothing kept goes.' );
		$json = (string) wp_json_encode( $clean['data'] );
		$this->assertStringNotContainsString( 'display:none', $json );
		$this->assertStringNotContainsString( 'script', $json );
		$this->assertStringNotContainsString( '99px', $json );
		$notes = implode( "\n", $clean['notes'] );
		$this->assertStringContainsString( 'settings › color › palette › hostile (unknown, or not a safe value)', $notes );
		$this->assertStringContainsString( 'settings › typography › fontSizes › hostile-size', $notes );
		$this->assertStringContainsString( 'settings › blocks › core/button › color › palette', $notes );
	}

	public function test_a_value_that_holds_a_semicolon_or_a_brace_is_never_kept(): void {
		$raw                                        = $this->brand();
		$raw['settings']['color']['palette'][]      = array(
			'color' => '#ffffff;}body{display:none',
			'name'  => 'Two declarations',
			'slug'  => 'two',
		);
		$raw['settings']['color']['palette'][]      = array(
			'color' => '#0a0a0a',
			'name'  => 'Ink; the {dark} one',
			'slug'  => 'ink',
		);
		$raw['settings']['typography']['fontSizes'] = array(
			array(
				'size' => '1rem;}html{font-size:99px',
				'name' => 'Hostile',
				'slug' => 'hostile',
			),
			array(
				'size'  => 'clamp(1rem, 0.9rem + 0.5vw, 1.25rem)',
				'name'  => 'Medium',
				'slug'  => 'medium',
				'fluid' => array(
					'min' => '1rem',
					'max' => '1.25rem',
				),
			),
		);
		$raw['settings']['layout']                  = array(
			'contentSize' => '700px;}body{display:none',
			'wideSize'    => 'calc(100vw - 2rem)',
		);
		$raw['styles']['color']['text']             = '#000000;}body{display:none';
		$raw['styles']['color']['background']       = 'var(--wp--preset--color--base)';
		$raw['styles']['spacing']['blockGap']       = 'clamp(1rem, 2vw, 2rem)';
		$raw['styles']['elements']['link']['color'] = array( 'text' => 'red}a{color:blue' );
		$raw['styles']['blocks']['core/quote']['typography']['fontSize'] = '1rem{';
		$clean = Sanitizer::clean( $raw, 'Fallback', false );

		$this->assertIsArray( $clean );
		$data = $clean['data'];
		$json = (string) wp_json_encode( $data );
		$this->assertStringNotContainsString( 'display:none', $json );
		$this->assertStringNotContainsString( '99px', $json );
		$this->assertStringNotContainsString( 'color:blue', $json );
		$this->assertSame( array( 'base', 'contrast', 'accent-1', 'ink' ), array_column( $data['settings']['color']['palette'], 'slug' ), 'A label may hold them: it is never printed as CSS.' );
		$this->assertSame( array( 'medium' ), array_column( $data['settings']['typography']['fontSizes'], 'slug' ) );
		$this->assertSame( array( 'wideSize' => 'calc(100vw - 2rem)' ), $data['settings']['layout'] );
		$this->assertSame( array( 'background' => 'var(--wp--preset--color--base)' ), $data['styles']['color'] );
		$this->assertSame( 'clamp(1rem, 2vw, 2rem)', $data['styles']['spacing']['blockGap'] );
		$this->assertArrayNotHasKey( 'link', $data['styles']['elements'] );
		$this->assertArrayNotHasKey( 'blocks', $data['styles'] );
		$notes = implode( "\n", $clean['notes'] );
		foreach ( array( 'settings › color › palette › two', 'settings › typography › fontSizes › hostile', 'settings › layout › contentSize', 'styles › color › text', 'styles › elements › link › color › text', 'core/quote › typography › fontSize' ) as $left ) {
			$this->assertStringContainsString( $left, $notes );
		}
	}

	public function test_ordinary_css_values_pass_without_a_note(): void {
		$raw = $this->brand();
		$raw['settings']['typography']['fontFamilies'] = $this->brand_fonts()['fontFamilies'];
		$raw['settings']['typography']['fontSizes']    = array(
			array(
				'size' => 'clamp(1.75rem, 1.5rem + 1.2vw, 2.5rem)',
				'name' => 'Large',
				'slug' => 'large',
			),
			array(
				'size' => 'calc(1rem + 2px)',
				'name' => 'Small',
				'slug' => 'small',
			),
			array(
				'size' => 'min(4rem, 8vw)',
				'name' => 'Huge',
				'slug' => 'huge',
			),
		);
		$raw['settings']['color']['gradients']         = array(
			array(
				'gradient' => 'linear-gradient(135deg, rgba(6, 147, 227, 1) 0%, rgb(155, 81, 224) 100%)',
				'name'     => 'Blue to purple',
				'slug'     => 'blue-purple',
			),
			array(
				'gradient' => 'radial-gradient(circle at 20% 30%, var(--wp--preset--color--base) 0%, #1c2b3a 100%)',
				'name'     => 'Glow',
				'slug'     => 'glow',
			),
		);
		$raw['settings']['shadow']['presets']          = array(
			array(
				'shadow' => '0 2px 8px #00000014, 0 1px 2px var(--wp--preset--color--contrast)',
				'name'   => 'Soft',
				'slug'   => 'soft',
			),
		);
		$raw['settings']['layout']                     = array(
			'contentSize' => 'min(700px, 100% - 2rem)',
			'wideSize'    => 'calc(100vw - 4rem)',
		);
		$raw['styles']                                 = array(
			'color'      => array(
				'background' => 'var(--wp--preset--color--base)',
				'text'       => 'var:preset|color|contrast',
				'gradient'   => 'linear-gradient(to right, #fbf6ef 0%, #8c2f1b 100%)',
			),
			'typography' => array(
				'fontFamily' => '"Helvetica Neue", \'Segoe UI\', Arial, sans-serif',
				'fontSize'   => 'clamp(1rem, 0.9rem + 0.5vw, 1.25rem)',
				'lineHeight' => '1.6',
			),
			'spacing'    => array(
				'blockGap' => 'calc(var(--wp--preset--spacing--40) * 1.5)',
				'padding'  => array(
					'left'  => 'max(1rem, 4vw)',
					'right' => 'var:preset|spacing|40',
				),
			),
			'elements'   => array(
				'button' => array(
					'border' => array( 'radius' => '100px' ),
					'shadow' => 'var:preset|shadow|soft',
				),
			),
			'blocks'     => array(
				'core/quote' => array( 'typography' => array( 'fontStyle' => 'italic' ) ),
			),
		);
		$clean = Sanitizer::clean( $raw, 'Fallback', false, $this->map() );

		$this->assertIsArray( $clean );
		$this->assertSame( array(), $clean['notes'] );
		$this->assertSame( $raw['styles'], $clean['data']['styles'] );
		$settings = $clean['data']['settings'];
		$this->assertSame( $raw['settings']['typography']['fontSizes'], $settings['typography']['fontSizes'] );
		$this->assertSame( $raw['settings']['color']['gradients'], $settings['color']['gradients'] );
		$this->assertSame( $raw['settings']['shadow'], $settings['shadow'] );
		$this->assertSame( $raw['settings']['layout'], $settings['layout'] );
		$this->assertSame( 'Capstan, system-ui, sans-serif', $settings['typography']['fontFamilies'][1]['fontFamily'] );
	}

	public function test_a_preset_is_left_out_for_its_name_or_slug_too(): void {
		$raw                                   = $this->brand();
		$raw['settings']['color']['palette'][] = array(
			'color' => '#1b2a49',
			'name'  => "Bleu d'encre",
			'slug'  => 'ink',
		);
		$raw['settings']['color']['palette'][] = array(
			'color' => '#1b2a49',
			'name'  => 'Ink & paper',
			'slug'  => 'ink-paper',
		);
		$raw['settings']['color']['palette'][] = array(
			'color' => '#1b2a49',
			'name'  => 'Ink blue',
			'slug'  => 'ink blue',
		);
		$clean                                 = Sanitizer::clean( $raw, 'Fallback', false );

		$this->assertSame( array( 'base', 'contrast', 'accent-1' ), array_column( $clean['data']['settings']['color']['palette'], 'slug' ), 'WordPress refuses a name with a quote or an ampersand, and a slug that is not a class name.' );
		$this->assertCount( 3, $clean['notes'] );
	}
}

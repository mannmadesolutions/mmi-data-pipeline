<?php
/**
 * Bricks element: Audio demos, a product's saved demos (Product Content → Audio demos) as a list of names with a play
 * button each. Bricks' own Audio element plays one file and has no SoundCloud player; a product here has up to 30 of both.
 *
 * Nothing is loaded from a maker's site or SoundCloud until a visitor presses a row, so a page with 30 demos costs the
 * same as one with none. The names and addresses come from MMI_Product_Audio_Demos. Renders nothing without demos.
 *
 * The element is the box: native Style owns its background, border, spacing and text. Controls here reach the inner
 * parts only, in the order a visitor reads them.
 *
 * @package MannMade\DataPipeline
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MMI_Bricks_Audio_Demos_Element extends \Bricks\Element {
	public $category = 'media';
	public $name     = 'mmi-audio-demos';
	public $icon     = 'ti-headphone';
	public $scripts  = [ 'mmiAudioDemosInit' ];

	/** Demos shown before "Show all". */
	const SHOWN = 5;

	/** The element's name in the Bricks panel. */
	public function get_label() {
		return esc_html__( 'Audio demos', 'mmi-data-pipeline' );
	}

	/** Search words that find the element in the Bricks panel. */
	public function get_keywords() {
		return [ 'audio', 'demo', 'soundcloud', 'player', 'music', 'mp3' ];
	}

	/** The list's style and its player, only where the element is. */
	public function enqueue_scripts() {
		wp_enqueue_style( 'mmi-audio-demos', MMI_PIPELINE_URL . 'assets/css/audio-demos.css', [], MMI_PIPELINE_VERSION );
		wp_enqueue_script( 'mmi-audio-demos', MMI_PIPELINE_URL . 'assets/js/audio-demos.js', [], MMI_PIPELINE_VERSION, true );
	}

	/** Content-tab groups, one per part. */
	public function set_control_groups() {
		$this->control_groups['list']   = [ 'title' => esc_html__( 'List', 'mmi-data-pipeline' ), 'tab' => 'content' ];
		$this->control_groups['button'] = [ 'title' => esc_html__( 'Play button', 'mmi-data-pipeline' ), 'tab' => 'content' ];
		$this->control_groups['name']   = [ 'title' => esc_html__( 'Demo name', 'mmi-data-pipeline' ), 'tab' => 'content' ];
		$this->control_groups['more']   = [ 'title' => esc_html__( 'Show all', 'mmi-data-pipeline' ), 'tab' => 'content' ];
	}

	/** Settings: how many show at first, and the look of each part. */
	public function set_controls() {
		$this->controls['shown']      = [ 'group' => 'list', 'label' => esc_html__( 'Demos shown at first', 'mmi-data-pipeline' ), 'type' => 'number', 'min' => 1, 'placeholder' => (string) self::SHOWN ];
		$this->controls['rowPadding'] = [ 'group' => 'list', 'label' => esc_html__( 'Row padding', 'mmi-data-pipeline' ), 'type' => 'spacing', 'css' => [ [ 'property' => 'padding', 'selector' => '.mmi-audio-demos__play' ] ] ];
		$this->controls['rowBorder']  = [ 'group' => 'list', 'label' => esc_html__( 'Row border', 'mmi-data-pipeline' ), 'type' => 'border', 'css' => [ [ 'property' => 'border', 'selector' => '.mmi-audio-demos__row' ] ] ];

		$this->controls['buttonBackground'] = [ 'group' => 'button', 'label' => esc_html__( 'Background', 'mmi-data-pipeline' ), 'type' => 'color', 'css' => [ [ 'property' => 'background-color', 'selector' => '.mmi-audio-demos__icon' ] ] ];
		$this->controls['buttonColor']      = [ 'group' => 'button', 'label' => esc_html__( 'Icon color', 'mmi-data-pipeline' ), 'type' => 'color', 'css' => [ [ 'property' => 'color', 'selector' => '.mmi-audio-demos__icon' ] ] ];
		$this->controls['buttonBorder']     = [ 'group' => 'button', 'label' => esc_html__( 'Border', 'mmi-data-pipeline' ), 'type' => 'border', 'css' => [ [ 'property' => 'border', 'selector' => '.mmi-audio-demos__icon' ] ] ];

		$this->controls['nameTypography'] = [ 'group' => 'name', 'label' => esc_html__( 'Typography', 'mmi-data-pipeline' ), 'type' => 'typography', 'css' => [ [ 'property' => 'font', 'selector' => '.mmi-audio-demos__play' ] ] ];

		$this->controls['moreTypography'] = [ 'group' => 'more', 'label' => esc_html__( 'Typography', 'mmi-data-pipeline' ), 'type' => 'typography', 'css' => [ [ 'property' => 'font', 'selector' => '.mmi-audio-demos__more' ] ] ];
	}

	/** Print the product's demos; in the builder, a made-up list when the preview product has none. */
	public function render() {
		$id   = $this->current_product();
		$rows = $id ? MMI_Product_Audio_Demos::rows( $id ) : [];
		$note = '';
		if ( ! $rows && $this->in_builder() ) {
			$note = __( 'Builder preview with made-up names. On the live site this lists the current product\'s audio demos, and shows nothing on products without any.', 'mmi-data-pipeline' );
			foreach ( [ 'Clean Guitar', 'Drum Bus', 'Lead Vocal', 'Full Mix' ] as $name ) {
				$rows[] = [ 'name' => $name, 'kind' => 'file', 'src' => '', 'list' => false ];
			}
		}
		if ( ! $rows ) {
			return;
		}
		$shown = max( 1, (int) ( $this->settings['shown'] ?? self::SHOWN ) );
		$total = count( $rows );
		// One row over the limit is shown, not hidden behind a button of the same height.
		$shown = $total <= $shown + 1 ? $total : $shown;

		$this->set_attribute( '_root', 'data-error', __( 'This demo can\'t be played right now.', 'mmi-data-pipeline' ) );
		echo "<div {$this->render_attributes( '_root' )}>"; // phpcs:ignore WordPress.Security.EscapeOutput -- render_attributes() is Bricks' own escaped attribute output
		if ( $note !== '' ) {
			echo '<p class="mmi-audio-demos__preview">' . esc_html( $note ) . '</p>';
		}
		echo '<ul class="mmi-audio-demos__list">';
		foreach ( $rows as $i => $row ) {
			printf(
				'<li class="mmi-audio-demos__row"%s><button type="button" class="mmi-audio-demos__play" aria-expanded="false" data-kind="%s" data-src="%s"%s><span class="mmi-audio-demos__icon" aria-hidden="true"></span><span class="mmi-audio-demos__name">%s</span></button></li>',
				$i >= $shown ? ' hidden' : '',
				esc_attr( $row['kind'] ),
				esc_url( $row['src'] ),
				$row['list'] ? ' data-list' : '',
				esc_html( $row['name'] )
			);
		}
		echo '</ul>';
		if ( $shown < $total ) {
			/* translators: %d: how many audio demos the product has */
			printf( '<button type="button" class="mmi-audio-demos__more">%s</button>', esc_html( sprintf( __( 'Show all %d demos', 'mmi-data-pipeline' ), $total ) ) );
		}
		echo '</div>';
	}

	/** The product in context: a query loop's, the page's, or the template's preview product in the builder. */
	private function current_product(): int {
		foreach ( [ (int) get_the_ID(), (int) $this->post_id, (int) get_queried_object_id() ] as $id ) {
			if ( $id > 0 && get_post_type( $id ) === 'product' ) {
				return $id;
			}
		}
		return 0;
	}

	/** True in the Bricks builder, its AJAX calls and its preview frame. */
	private function in_builder(): bool {
		return function_exists( 'bricks_is_builder' ) && ( bricks_is_builder() || bricks_is_builder_call() || ( function_exists( 'bricks_is_builder_iframe' ) && bricks_is_builder_iframe() ) );
	}
}

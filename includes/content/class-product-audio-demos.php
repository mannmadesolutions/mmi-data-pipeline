<?php
/**
 * A product's audio demos as a shopper sees them: one named row each, in the order they were saved.
 *
 * The saved rows are links ({label, value}), most of them labelled only "Audio demo" or "SoundCloud", so the name comes
 * from the label when it says something, else from the file or SoundCloud address. Nothing here asks SoundCloud
 * anything: it runs while a product page is drawn. The Bricks element that prints the rows is element-audio-demos.php.
 *
 * @package MannMade\DataPipeline
 */

use MannMade\DataPipeline\ProductData\SoundCloud;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MMI_Product_Audio_Demos {

	/** Labels the readers give every row, which name nothing. */
	const PLAIN_LABELS = [ '', 'audio demo', 'audio', 'demo', 'soundcloud' ];

	/** One recording saved in several formats is one row: the first of these a product has. */
	const FORMATS = [ 'mp3', 'm4a', 'aac', 'mp4', 'm4v', 'ogg', 'oga', 'opus', 'webm', 'wav', 'flac' ];

	/** A file name this long names one recording, wherever it is kept. */
	const OWN_NAME = 12;

	/** Registers the "Audio demos" Bricks element, when Bricks is the theme. */
	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_element' ], 11 );
	}

	/** Name and class are passed: Bricks' own guess is "the last class declared", which an autoload can change. */
	public static function register_element(): void {
		if ( ! class_exists( '\Bricks\Elements' ) || ! class_exists( '\Bricks\Element' ) ) {
			return;
		}
		$file = __DIR__ . '/element-audio-demos.php';
		require_once $file;
		\Bricks\Elements::register_element( $file, 'mmi-audio-demos', 'MMI_Bricks_Audio_Demos_Element' );
	}

	/**
	 * The product's demos: what to call each, how it plays ('file' or 'soundcloud') and the address the player opens.
	 *
	 * @return array<int,array{name:string,kind:string,src:string,list:bool}>
	 */
	public static function rows( int $product_id ): array {
		$title = html_entity_decode( get_the_title( $product_id ), ENT_QUOTES );
		$rows  = [];
		$rank  = [];
		foreach ( MMI_Product_Content_Registry::get_items( $product_id, 'audio' ) as $item ) {
			$url   = trim( (string) ( $item['text'] ?? '' ) );
			$label = trim( (string) ( $item['label'] ?? '' ) );
			$label = in_array( strtolower( $label ), self::PLAIN_LABELS, true ) ? '' : $label;
			$sc    = SoundCloud::url( $url );
			if ( $sc !== '' ) {
				$list               = (bool) preg_match( '~/(?:playlists|sets)/~', $sc );
				$rows[ 'sc:' . $sc ] = [ 'name' => $label !== '' ? $label : self::soundcloud_name( $sc, $list ), 'kind' => 'soundcloud', 'src' => self::player( $sc ), 'list' => $list ];
				continue;
			}
			// A shop page is https: a browser won't play a plain http file on it, and the makers' sites answer on both.
			$url  = (string) preg_replace( '~^http://~i', 'https://', $url );
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			$at   = array_search( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), self::FORMATS, true );
			if ( $at === false || strpos( $url, 'https://' ) !== 0 ) {
				continue;
			}
			// The same recording also sits on a maker's second server or folder: one long file
			// name is one demo. A short one ("demo.mp3") can be two different recordings, so its folder counts.
			$name = strtolower( pathinfo( $path, PATHINFO_FILENAME ) );
			$key  = 'file:' . ( strlen( $name ) >= self::OWN_NAME ? '' : wp_parse_url( $url, PHP_URL_HOST ) . dirname( $path ) . '/' ) . $name;
			if ( isset( $rank[ $key ] ) && $rank[ $key ] <= $at ) {
				continue;
			}
			$rank[ $key ] = $at;
			$rows[ $key ] = [ 'name' => $label !== '' ? $label : self::file_name( $path, $title ), 'kind' => 'file', 'src' => $url, 'list' => false ];
		}
		return self::numbered( array_values( $rows ) );
	}

	/** SoundCloud's own player for a track or a set, playing as it opens (it opens on a press). */
	private static function player( string $url ): string {
		return 'https://w.soundcloud.com/player/?' . http_build_query( [ 'url' => $url, 'auto_play' => 'true', 'visual' => 'false', 'hide_related' => 'true', 'show_comments' => 'false', 'show_reposts' => 'false' ] );
	}

	/** "soundcloud.com/soundiron/sets/elven-choir" → "Elven Choir". An address that is only a number says what it is. */
	private static function soundcloud_name( string $url, bool $list ): string {
		$slug = strpos( $url, '//api.' ) === false ? self::words( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) : '';
		if ( $slug !== '' ) {
			return $slug;
		}
		return $list ? __( 'SoundCloud playlist', 'mmi-data-pipeline' ) : __( 'SoundCloud track', 'mmi-data-pipeline' );
	}

	/**
	 * "strum-gs-2-demo-01-timer-christian-laffitte.mp3" on Strum GS-2 → "Timer Christian Laffitte": the words of the
	 * product's own name, "demo" and a track number are dropped from the front, as long as a name is left.
	 */
	private static function file_name( string $path, string $title ): string {
		$words = explode( ' ', self::words( pathinfo( rawurldecode( $path ), PATHINFO_FILENAME ) ) );
		$known = array_flip( explode( ' ', strtolower( self::words( $title ) ) ) );
		$left  = $words;
		while ( $left && ( isset( $known[ strtolower( $left[0] ) ] ) || preg_match( '/^(?:demos?|audio|examples?|\d{1,2}\.?|-)$/i', $left[0] ) ) ) {
			array_shift( $left );
		}
		$name = implode( ' ', preg_match( '/\p{L}{2}/u', implode( ' ', $left ) ) ? $left : $words );
		return $name !== '' ? $name : __( 'Audio demo', 'mmi-data-pipeline' );
	}

	/** A file or address name as words: separators to spaces, "AcousticGuitar" in two, all-lowercase in capitals. */
	private static function words( string $s ): string {
		$s = (string) preg_replace( '/(?<=\p{Ll}{3})(?=\p{Lu}\p{Ll}{2})/u', ' ', wp_check_invalid_utf8( $s, true ) );
		$s = trim( (string) preg_replace( '/(?:(?<=\S)-(?=\S)|[_\s,()])+/u', ' ', $s ) );
		return $s === mb_strtolower( $s ) ? mb_convert_case( $s, MB_CASE_TITLE ) : $s;
	}

	/** Rows that would read the same get a number: "SoundCloud playlist 1", "SoundCloud playlist 2". */
	private static function numbered( array $rows ): array {
		$same = array_count_values( array_column( $rows, 'name' ) );
		$n    = [];
		foreach ( $rows as &$row ) {
			$name = $row['name'];
			if ( $same[ $name ] > 1 ) {
				$n[ $name ]  = ( $n[ $name ] ?? 0 ) + 1;
				$row['name'] = $name . ' ' . $n[ $name ];
			}
		}
		return $rows;
	}
}

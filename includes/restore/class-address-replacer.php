<?php
/**
 * Address replacer
 *
 * Changes a site's old address and folder to the new ones inside database
 * values. Serialized PHP is walked as text and its lengths rewritten: it comes
 * from a package someone uploaded, so unserialize() never sees it (that is how
 * a migration plugin elsewhere became remote code execution). A value that
 * looks serialized but doesn't parse is left as it is and counted.
 *
 * @package MannMade\DataPipeline\Restore
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Address_Replacer {

    /** Not a longer name that only starts the same: example.com is not example.com.au, /site is not /site-old. */
    const URL_END  = '(?![A-Za-z0-9-]|\.[A-Za-z0-9]|:\d)';
    const PATH_END = '(?![\w-]|\.\w)';

    /** @var array<string, string|callable> pattern => replacement */
    private array $rules = [];
    /** @var string[] text a value must hold for any rule to apply */
    private array $needles = [];
    private int $unreadable = 0;
    private string $text = '';
    private int $at = 0;

    /**
     * @param array<string, string> $urls  old address => new address, both without a final slash
     * @param array<string, string> $paths old folder => new folder, both without a final slash
     */
    public function __construct( array $urls, array $paths ) {
        // Longest first, and all in one pattern: a new address may hold an old one (a.com moving to a.com/shop), and
        // must not be changed again.
        uksort( $urls, fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
        // As written, inside JSON (https:\/\/), and inside another address (https%3A%2F%2F).
        foreach ( [ fn( $t ) => $t, fn( $t ) => str_replace( '/', '\/', $t ), 'rawurlencode' ] as $as ) {
            $to = [];
            foreach ( $urls as $old => $new ) {
                $old              = strtolower( $as( preg_replace( '#^https?:#i', '', $old ) ) );
                $to[ $old ]       = [ $as( $new ), $as( preg_replace( '#^https?:#i', '', $new ) ) ];
                $this->needles[] = $old;
            }
            if ( $to ) {
                $any = implode( '|', array_map( fn( $old ) => preg_quote( (string) $old, '#' ), array_keys( $to ) ) );
                $this->rules[ '#(https?' . preg_quote( $as( ':' ), '#' ) . ')?(' . $any . ')' . self::URL_END . '#i' ]
                    = fn( array $m ): string => $to[ strtolower( $m[2] ) ][ $m[1] === '' ? 1 : 0 ];
            }
        }
        foreach ( $paths as $old => $new ) {
            foreach ( [ fn( $t ) => $t, fn( $t ) => str_replace( '/', '\/', $t ) ] as $as ) {
                $this->rules[ '#' . preg_quote( $as( $old ), '#' ) . self::PATH_END . '#' ] = fn(): string => $as( $new );
                $this->needles[] = $as( $old );
            }
        }
        $this->needles = array_values( array_unique( $this->needles ) );
    }

    /** @return string[] */
    public function needles(): array {
        return $this->needles;
    }

    /** Values that looked serialized but didn't parse, left unchanged. */
    public function unreadable(): int {
        return $this->unreadable;
    }

    public function replace( string $value ): string {
        if ( ! $this->concerns( $value ) ) {
            return $value;
        }
        if ( ! preg_match( '/^(?:[aOCE]:\d+:|s:\d+:")/', $value ) || ! in_array( substr( $value, -1 ), [ ';', '}' ], true ) ) {
            return $this->plain( $value );
        }
        [ $text, $at ] = [ $this->text, $this->at ];
        $this->text    = $value;
        $this->at      = 0;
        $new           = $this->node();
        $whole         = $new !== null && $this->at === strlen( $value );
        $this->text    = $text;
        $this->at      = $at;
        if ( ! $whole ) {
            $this->unreadable++;
            return $value;
        }
        return $new;
    }

    private function concerns( string $value ): bool {
        foreach ( $this->needles as $needle ) {
            if ( stripos( $value, $needle ) !== false ) {
                return true;
            }
        }
        return false;
    }

    private function plain( string $value ): string {
        foreach ( $this->rules as $pattern => $to ) {
            $value = preg_replace_callback( $pattern, $to, $value ) ?? $value;
        }
        return $value;
    }

    /** One serialized value from where the reader is, rewritten; null when it isn't one. */
    private function node(): ?string {
        $kind = $this->text[ $this->at ] ?? '';
        switch ( $kind ) {
            case 'N':
            case 'b':
            case 'i':
            case 'd':
            case 'r':
            case 'R':
                return $this->match( '/\G(?:N|[bi]:-?\d+|d:[-+.\dEINFAe]+|[rR]:\d+);/' )[0] ?? null;
            case 's':
                $string = $this->quoted( 's', '";' );
                if ( $string === null ) {
                    return null;
                }
                $string = $this->replace( $string );
                return 's:' . strlen( $string ) . ':"' . $string . '";';
            case 'E':
                $name = $this->quoted( 'E', '";' );
                return $name === null ? null : 'E:' . strlen( $name ) . ':"' . $name . '";';
            case 'a':
                $head = $this->match( '/\Ga:(\d+):\{/' );
                return $head ? $this->members( $head[0], (int) $head[1] ) : null;
            case 'O':
                $class = $this->quoted( 'O', '":' );
                $head  = $class === null ? null : $this->match( '/\G(\d+):\{/' );
                return $head ? $this->members( 'O:' . strlen( $class ) . ':"' . $class . '":' . $head[0], (int) $head[1] ) : null;
            case 'C':
                // The class wrote its own format inside: copied, never guessed at.
                $start = $this->at;
                $class = $this->quoted( 'C', '":' );
                $head  = $class === null ? null : $this->match( '/\G(\d+):\{/' );
                if ( ! $head || ( $this->text[ $this->at + (int) $head[1] ] ?? '' ) !== '}' ) {
                    return null;
                }
                $this->at += (int) $head[1] + 1;
                return substr( $this->text, $start, $this->at - $start );
        }
        return null;
    }

    /** The keys and values of an array or object, up to its closing brace. Keys stay as they are. */
    private function members( string $head, int $count ): ?string {
        $out = [ $head ];
        while ( $count-- > 0 ) {
            $start = $this->at;
            $key   = ( $this->text[ $this->at ] ?? '' ) === 's' ? $this->quoted( 's', '";' ) : $this->match( '/\Gi:-?\d+;/' );
            if ( $key === null ) {
                return null;
            }
            $out[] = substr( $this->text, $start, $this->at - $start );
            $value = $this->node();
            if ( $value === null ) {
                return null;
            }
            $out[] = $value;
        }
        if ( ( $this->text[ $this->at ] ?? '' ) !== '}' ) {
            return null;
        }
        $this->at++;
        return implode( '', $out ) . '}';
    }

    /** What is between the quotes of `<kind>:<length>:"…"`, checked against its length; null when it doesn't fit. */
    private function quoted( string $kind, string $end ): ?string {
        $head = $this->match( '/\G' . $kind . ':(\d+):"/' );
        if ( ! $head || substr_compare( $this->text, $end, min( strlen( $this->text ), $this->at + (int) $head[1] ), 2 ) !== 0 ) {
            return null;
        }
        $string    = substr( $this->text, $this->at, (int) $head[1] );
        $this->at += (int) $head[1] + 2;
        return $string;
    }

    /** Matches $pattern where the reader is and moves past it. */
    private function match( string $pattern ): ?array {
        if ( ! preg_match( $pattern, $this->text, $m, 0, $this->at ) ) {
            return null;
        }
        $this->at += strlen( $m[0] );
        return $m;
    }
}

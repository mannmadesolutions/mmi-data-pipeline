<?php
/**
 * ZIP cipher
 *
 * AES-256 for one file in a ZIP, in the form every tool that opens such ZIPs
 * knows (WinZip's AE): 7-Zip, WinZip, Keka and PHP's own ZipArchive. The key
 * is made from the password and a salt of the file's own, so no two files share
 * one, and a code at the end proves that nothing was changed.
 *
 * @package MannMade\DataPipeline\Helpers
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class MMI_Zip_Cipher {

    const SALT   = 16;
    const ROUNDS = 1000; // Set by the format.
    const CODE   = 10;   // Bytes of the code at the end.
    const BLOCKS = 4096; // Blocks of key stream made at a time, 16 bytes each.

    private string $key;
    private string $head;
    /** @var \HashContext */
    private $code;
    private string $stream = '';
    private int $block     = 0;

    public static function available(): bool {
        return function_exists( 'openssl_encrypt' );
    }

    public function __construct( string $password ) {
        $salt       = random_bytes( self::SALT );
        $keys       = hash_pbkdf2( 'sha1', $password, $salt, self::ROUNDS, 66, true );
        $this->key  = substr( $keys, 0, 32 );
        $this->code = hash_init( 'sha1', HASH_HMAC, substr( $keys, 32, 32 ) );
        $this->head = $salt . substr( $keys, 64, 2 );
    }

    /** What goes before the data: the salt, and two bytes that tell a wrong password. */
    public function head(): string {
        return $this->head;
    }

    public function add( string $data ): string {
        $size = strlen( $data );
        while ( strlen( $this->stream ) < $size ) {
            // Counts up from 1, lowest byte first. PHP's own counter mode counts from the other end.
            $count = [];
            for ( $i = 0; $i < self::BLOCKS; $i++ ) {
                $count[] = ++$this->block;
                $count[] = 0;
            }
            $this->stream .= openssl_encrypt( pack( 'P*', ...$count ), 'aes-256-ecb', $this->key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING );
        }
        $data        ^= $this->stream; // as long as the shorter of the two
        $this->stream = substr( $this->stream, $size );
        hash_update( $this->code, $data );
        return $data;
    }

    /** What goes after the data. */
    public function tail(): string {
        return substr( hash_final( $this->code, true ), 0, self::CODE );
    }
}

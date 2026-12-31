<?php
/**
 * Site source
 *
 * How MMI_Site_Package reads the site it copies: through WP-CLI
 * (MMI_Cli_Site_Source), or from inside the site itself (MMI_Own_Site_Source).
 * Neither writes to it.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

interface MMI_Site_Source {

    /** What site-info.php says about the site. $ask: see there. */
    public function info( array $ask ): array;

    /**
     * Writes the tables as SQL files in $dir, until $deadline or all at once.
     *
     * @param array<string, string> $tables table => SQL condition its rows must meet, or ''
     * @param array                 $at     empty, or what the last call returned
     * @return array{table: int, rows: array<string, int>} finished when 'table' is the number of tables
     */
    public function dump( array $tables, string $dir, array $at, float $deadline ): array;

    /** Writes WordPress's own export of the content to $file. False when that didn't work. */
    public function content( string $file ): bool;
}

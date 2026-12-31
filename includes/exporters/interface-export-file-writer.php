<?php
/**
 * Export Writer Interface
 *
 * One implementation per output format. MMI_Dynamic_Data_Exporter drives whichever writer the run's format resolves
 * to, so the exporter's batch loop never branches on format itself.
 *
 * Each batch is a request of its own. What a writer needs to go on is the state close() returned at the end of the
 * batch before; anything written after it (a batch that died halfway) is cut off again, so no row is written twice.
 *
 * @package MannMade\DataPipeline\Exporters
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

interface MMI_Export_File_Writer {

    /**
     * Start the file, or go on with it.
     *
     * @param string                $file_path Absolute path to the output file.
     * @param array<string, string> $columns   Output column name => field type ('string', 'integer', 'decimal', 'datetime'…).
     * @param array|null            $state     What close() returned after the batch before; null starts a new file.
     * @throws \RuntimeException when the file can't be written.
     */
    public function open( string $file_path, array $columns, ?array $state ): void;

    /**
     * Append a single flat row (already resolved, transformed and named).
     *
     * @param array<string, mixed> $row
     * @throws \RuntimeException when the disk is full.
     */
    public function append_row( array $row ): void;

    /**
     * End this batch.
     *
     * @return array The state the next batch goes on from.
     */
    public function close(): array;

    /** File extension this writer produces, without the leading dot. */
    public function get_extension(): string;

    /**
     * Called once, after the last batch was closed: closes the root element or array, or packs the file.
     *
     * @param string $file_path Absolute path to the output file.
     * @param array  $state     What close() returned after the last batch.
     */
    public function finalize( string $file_path, array $state ): void;

    /** What the person should know about the finished file, or '' (e.g. text that was too long for a cell). */
    public function note( array $state ): string;
}

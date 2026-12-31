<?php
/**
 * MMI_Resource_Guard — centralized server-load/memory gate (bundled/vendored copy).
 *
 * Needs no other plugin to know the load: it asks PHP (sys_getloadavg()), then the kernel (/proc/loadavg), and on a
 * host that hides both it times how long this process waits for the processor (get_processor_wait()). The limit is the
 * site owner's, on MannMade → Dashboard → Server load (MMI_Server_Load); without one it is automatic.
 *
 * Runs without WordPress too: it only touches MMI_Logger and MMI_Settings behind their own guards. See ADR-0006. Do not hand-edit this file in a single plugin;
 * edit the canonical source and re-sync to every plugin that bundles it.
 *
 * @package MannMade\SharedLib
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

class MMI_Resource_Guard {

	/** The owner's limit, a load average (MMI_Server_Load); no value: automatic. */
	const LIMIT_SETTING = 'mmi_server_load_limit';
	/** Processors last counted, for requests that may not read /proc (open_basedir). */
	const CORES_SETTING = 'mmi_server_cores';

	/** The automatic limit: this, or CORE_SHARE a processor on a bigger server (2.5 is nothing on 64 shared cores). */
	const DEFAULT_MAX_LOAD        = 2.5;
	const CORE_SHARE              = 0.3;
	const DEFAULT_MAX_MEMORY_PCT  = 90.0;
	/** On a host that hides its load: busy from this % of the time spent waiting for the processor (about 1.5 tasks a core). */
	const MAX_WAIT_PCT            = 35.0;
	const WAIT_SAMPLE_MS          = 40;
	const WAIT_KEEP_S             = 10;
	/** A job that waits for hours sees a limit changed meanwhile. */
	const LIMIT_KEEP_S            = 30;
	const DEFAULT_POLL_INTERVAL_S = 3;
	const DEFAULT_TIMEOUT_S       = 60;

	/** @var array{at:int,v:float}|null */
	private static $limit = null;
	/** @var array{at:int,v:?float}|null */
	private static $wait = null;

	/* ── Public API ──────────────────────────────────────────────────────── */

	/**
	 * True when the server load, system memory and (if min_php_headroom_mb is given) PHP memory headroom are all under
	 * their limits. A metric this host can't give counts as safe. Logs the reason when it says no.
	 *
	 * @param array $opts max_load (the owner's limit when left out), max_memory_pct, min_php_headroom_mb, name (for the log line).
	 */
	public static function can_proceed( array $opts = array() ): bool {
		$reason = self::busy_reason( $opts );
		if ( $reason === '' ) {
			return true;
		}
		self::log( sprintf( '⏸️ %s — blocked, %s', $opts['name'] ?? 'unnamed process', $reason ) );
		return false;
	}

	/**
	 * Why background work should wait now, e.g. "load 3.1, over the limit of 2.5"; '' when it may run.
	 *
	 * @param array $opts As can_proceed().
	 */
	public static function busy_reason( array $opts = array() ): string {
		$load = self::load_state( isset( $opts['max_load'] ) ? (float) $opts['max_load'] : null );
		if ( $load['busy'] ) {
			return $load['source'] === 'load'
				? sprintf( 'load %s, over the limit of %s', round( $load['value'], 2 ), round( $load['limit'], 2 ) )
				: sprintf( 'waiting for the processor %d%% of the time', round( $load['value'] ) );
		}

		$max_memory_pct = (float) ( $opts['max_memory_pct'] ?? self::DEFAULT_MAX_MEMORY_PCT );
		$mem_pct        = self::get_memory_percent();
		if ( $mem_pct !== null && $mem_pct > $max_memory_pct ) {
			return sprintf( 'memory %s%% used, over %s%%', $mem_pct, $max_memory_pct );
		}

		if ( isset( $opts['min_php_headroom_mb'] ) && ! self::has_php_headroom( (int) $opts['min_php_headroom_mb'] ) ) {
			return sprintf( 'PHP memory_limit headroom below %dMB', $opts['min_php_headroom_mb'] );
		}
		return '';
	}

	/**
	 * How loaded the server is and by which measure: 'load' (its load average), 'wait' (a host that hides it: % of the
	 * time this process waited for the processor) or 'none' (neither can be told, so it never counts as busy).
	 *
	 * @param float|null $max_load A limit of the caller's own; null: the owner's.
	 * @return array{source:string, value:float, limit:float, busy:bool}
	 */
	public static function load_state( ?float $max_load = null ): array {
		$load = self::get_load_average();
		if ( $load !== null ) {
			$limit = $max_load ?? self::max_load();
			return array( 'source' => 'load', 'value' => $load, 'limit' => $limit, 'busy' => $load > $limit );
		}
		$wait = self::get_processor_wait();
		if ( $wait !== null ) {
			return array( 'source' => 'wait', 'value' => $wait, 'limit' => self::MAX_WAIT_PCT, 'busy' => $wait > self::MAX_WAIT_PCT );
		}
		return array( 'source' => 'none', 'value' => 0.0, 'limit' => 0.0, 'busy' => false );
	}

	/** The load average background work waits above: the owner's limit, else the automatic one. */
	public static function max_load(): float {
		if ( self::$limit === null || time() - self::$limit['at'] >= self::LIMIT_KEEP_S ) {
			$own         = self::$limit === null ? self::stored( self::LIMIT_SETTING ) : self::stored_now( self::LIMIT_SETTING );
			self::$limit = array( 'at' => time(), 'v' => $own > 0 ? $own : self::automatic_max_load() );
		}
		return self::$limit['v'];
	}

	/** The limit when the owner set none. */
	public static function automatic_max_load(): float {
		return max( self::DEFAULT_MAX_LOAD, round( self::get_cores() * self::CORE_SHARE, 1 ) );
	}

	/** Save the owner's limit; 0: automatic. */
	public static function set_max_load( float $limit ): void {
		if ( $limit > 0 ) {
			MMI_Settings::set( self::LIMIT_SETTING, $limit );
		} else {
			MMI_Settings::delete( self::LIMIT_SETTING );
		}
		self::$limit = null;
	}

	/**
	 * Polls can_proceed() every poll_interval seconds until it passes or timeout
	 * seconds run out (0 = check once). Blocks the current PHP process while it waits.
	 *
	 * @param string $key  Process name for the log lines.
	 * @param array  $opts can_proceed() options plus poll_interval and timeout (seconds).
	 */
	public static function wait_for_safe_load( string $key, array $opts = array() ): bool {
		$poll_interval = max( 1, (int) ( $opts['poll_interval'] ?? self::DEFAULT_POLL_INTERVAL_S ) );
		$timeout       = (int) ( $opts['timeout'] ?? self::DEFAULT_TIMEOUT_S );

		if ( self::can_proceed( $opts + array( 'name' => $key ) ) ) {
			return true;
		}

		if ( $timeout <= 0 ) {
			return false;
		}

		$deadline = time() + $timeout;
		while ( time() < $deadline ) {
			sleep( $poll_interval );
			if ( self::can_proceed( $opts + array( 'name' => $key ) ) ) {
				return true;
			}
		}

		self::log( "⛔ {$key} — timed out after {$timeout}s waiting for safe load" );
		return false;
	}

	/* ── Raw metrics (also usable directly for admin-dashboard display) ────── */

	/** The 1-minute load average, or null when neither sys_getloadavg() nor /proc/loadavg can be read. */
	public static function get_load_average(): ?float {
		if ( function_exists( 'sys_getloadavg' ) ) {
			$load = @sys_getloadavg();
			if ( is_array( $load ) && isset( $load[0] ) ) {
				return (float) $load[0];
			}
		}

		if ( @is_readable( '/proc/loadavg' ) ) {
			$raw = @file_get_contents( '/proc/loadavg' );
			if ( $raw && preg_match( '/^([\d.]+)/', $raw, $m ) ) {
				return (float) $m[1];
			}
		}

		return null; // Unknown host capability — callers treat null as "can't check, assume safe."
	}

	/**
	 * Percent of a short piece of work's time this process spent waiting for a processor, for a host that hides its load
	 * average: near 0 while a processor is free, 50 when it shares one with another task. It also sees what a hosting
	 * plan's own processor limit takes away, which a load average doesn't. Null where the time used can't be told finely
	 * enough (Windows counts it in 16 ms ticks). Kept WAIT_KEEP_S seconds, since each measure takes WAIT_SAMPLE_MS.
	 */
	public static function get_processor_wait(): ?float {
		if ( self::$wait !== null && time() - self::$wait['at'] < self::WAIT_KEEP_S ) {
			return self::$wait['v'];
		}
		$used = self::processor_ms();
		$pct  = null;
		if ( $used !== null ) {
			$from = hrtime( true );
			do {
				$passed = ( hrtime( true ) - $from ) / 1e6;
			} while ( $passed < self::WAIT_SAMPLE_MS );
			$pct = round( max( 0.0, min( 100.0, 100 * ( 1 - ( self::processor_ms() - $used ) / $passed ) ) ), 1 );
		}
		self::$wait = array( 'at' => time(), 'v' => $pct );
		return $pct;
	}

	/** How many processors the server has; 0 when nothing here could ever tell. */
	public static function get_cores(): int {
		$n = @is_readable( '/proc/cpuinfo' ) ? (int) preg_match_all( '/^processor\s*:/m', (string) @file_get_contents( '/proc/cpuinfo' ) ) : 0;
		$n = $n ?: (int) getenv( 'NUMBER_OF_PROCESSORS' ); // Windows
		$kept = (int) self::stored( self::CORES_SETTING );
		if ( $n > 0 && $n !== $kept && self::has_settings() ) {
			MMI_Settings::set( self::CORES_SETTING, $n ); // WP-CLI and cron may read /proc where the web's PHP may not
		}
		return $n ?: $kept;
	}

	/** Percent of system memory in use (MemTotal minus MemAvailable), or null when /proc/meminfo can't tell. */
	public static function get_memory_percent(): ?float {
		if ( ! @is_readable( '/proc/meminfo' ) ) {
			return null;
		}

		$raw = @file_get_contents( '/proc/meminfo' );
		if ( ! $raw ) {
			return null;
		}

		if ( ! preg_match( '/MemTotal:\s+(\d+)/', $raw, $total ) ) {
			return null;
		}
		if ( ! preg_match( '/MemAvailable:\s+(\d+)/', $raw, $avail ) ) {
			return null; // Older kernels lack MemAvailable — no reliable fallback, don't guess.
		}

		$total_kb = (float) $total[1];
		if ( $total_kb <= 0 ) {
			return null;
		}

		$used_kb = $total_kb - (float) $avail[1];
		return round( ( $used_kb / $total_kb ) * 100, 1 );
	}

	/** True when at least $min_headroom_mb MB is left under PHP's memory_limit (always true when unlimited). */
	public static function has_php_headroom( int $min_headroom_mb ): bool {
		$limit_bytes = (int) ini_get( 'memory_limit' ) * 1024 * 1024;
		if ( $limit_bytes <= 0 ) {
			return true; // Unlimited (-1) or unset — nothing to guard against.
		}

		$headroom_bytes = $limit_bytes - memory_get_usage( true );
		return $headroom_bytes >= ( $min_headroom_mb * 1024 * 1024 );
	}

	/* ── Private helpers ─────────────────────────────────────────────────── */

	/** Milliseconds of processor time this process has used, or null when PHP can't tell. */
	private static function processor_ms(): ?float {
		if ( PHP_OS_FAMILY === 'Windows' || ! function_exists( 'getrusage' ) ) {
			return null;
		}
		$r = @getrusage();
		return is_array( $r ) ? ( $r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'] ) * 1000 + ( $r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec'] ) / 1000 : null;
	}

	/** Can settings be read here? (Not in a bare PHP process.) */
	private static function has_settings(): bool {
		return isset( $GLOBALS['wpdb'] ) && class_exists( 'MMI_Settings' );
	}

	/** A saved number, 0 when there is none. */
	private static function stored( string $key ): float {
		$v = self::has_settings() ? MMI_Settings::get( $key, 0 ) : 0;
		return is_numeric( $v ) ? (float) $v : 0.0;
	}

	/** The same, past this process's settings cache. */
	private static function stored_now( string $key ): float {
		if ( self::has_settings() ) {
			MMI_Settings::forget( $key );
		}
		return self::stored( $key );
	}

	/** Debug line in the throttler log, when MMI_Logger is loaded. */
	private static function log( string $message ): void {
		if ( class_exists( 'MMI_Logger' ) ) {
			MMI_Logger::debug( $message, array(), 'throttler', 'MMI_Resource_Guard' );
		}
	}
}

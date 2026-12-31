<?php
/**
 * MMI_Server_Load — the Server load section of MannMade → Dashboard: how loaded the server is, how that is known here,
 * and the limit above which background work in every MMI plugin waits (MMI_Resource_Guard::max_load()). The one place
 * that limit is set, on any site: no plugin needs another to have it, MMI RTSM included.
 *
 * Do not hand-edit this file in a single plugin; edit the canonical source in mmi-admin/lib/mmi-shared/ and run
 * lib/sync-to-plugins.sh.
 *
 * @package MannMade\SharedLib
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

class MMI_Server_Load {

	const SAVE   = 'mmi_server_load_save'; // admin-post action and nonce
	const FIELD  = 'max_load';
	const ANCHOR = 'mmi-server-load';
	const CAP    = 'manage_options';
	const MIN    = 0.5;
	const MAX    = 500; // a shared host's machine can have hundreds of processors
	const STEP   = 0.1;

	/** Where the limit is set. */
	public static function url(): string {
		return admin_url( 'admin.php?page=mmi-dashboard#' . self::ANCHOR );
	}

	/** admin-post handler: saves the limit (empty: automatic) and goes back to the section. */
	public static function handle_save(): void {
		check_admin_referer( self::SAVE );
		if ( ! current_user_can( self::CAP ) ) {
			MMI_Audit_Log::denied( 'mmi-shared', 'settings.update' );
			wp_die( esc_html__( 'Insufficient permissions.', 'mmi-shared' ), 403 );
		}
		$typed = isset( $_POST[ self::FIELD ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) ) : '';
		$ok    = $typed === '' || ( is_numeric( $typed ) && $typed >= self::MIN && $typed <= self::MAX );
		if ( $ok ) {
			MMI_Resource_Guard::set_max_load( $typed === '' ? 0.0 : round( (float) $typed, 2 ) );
			MMI_Audit_Log::record( 'mmi-shared', 'settings.update', array( 'object_type' => 'setting', 'object_id' => 'server-load', 'details' => array( 'changed' => array( MMI_Resource_Guard::LIMIT_SETTING ) ) ) );
		}
		wp_safe_redirect( add_query_arg( 'mmi_load', $ok ? 'saved' : 'refused', admin_url( 'admin.php?page=mmi-dashboard' ) ) . '#' . self::ANCHOR );
		exit;
	}

	/** The section. */
	public static function render_section(): void {
		$state = MMI_Resource_Guard::load_state();
		$said  = isset( $_GET['mmi_load'] ) ? sanitize_key( wp_unslash( $_GET['mmi_load'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- only picks which line to show
		$own   = $state['source'] === 'load' && current_user_can( self::CAP );
		?>
		<div class="mmi-process-section mmi-notify-section" id="<?php echo esc_attr( self::ANCHOR ); ?>">
			<div class="mmi-section-header"><div>
				<h3 class="mmi-process-section-header"><span class="dashicons dashicons-performance" aria-hidden="true"></span> <?php esc_html_e( 'Server load', 'mmi-shared' ); ?></h3>
				<p class="mmi-process-section-description"><?php esc_html_e( 'Background work in your MannMade plugins waits while the server is busy, and carries on by itself.', 'mmi-shared' ); ?></p>
			</div>
			<?php if ( $own ) : ?>
				<button type="submit" form="mmi-server-load-form" class="button button-primary"><?php esc_html_e( 'Save', 'mmi-shared' ); ?></button>
			<?php endif; ?>
			</div>
			<div class="mmi-section-content">
				<?php if ( $said === 'saved' ) : ?>
					<div class="notice notice-success inline"><p><?php esc_html_e( 'Saved. Work already waiting uses the new limit within a minute.', 'mmi-shared' ); ?></p></div>
				<?php elseif ( $said === 'refused' ) : ?>
					<div class="notice notice-error inline"><p><?php echo esc_html( sprintf( /* translators: 1: lowest, 2: highest */ __( 'The limit is a number from %1$s to %2$s, or empty for automatic. Nothing was saved.', 'mmi-shared' ), self::MIN, self::MAX ) ); ?></p></div>
				<?php endif; ?>
				<div class="mmi-label-grid">
					<div class="mmi-label-grid-row">
						<strong><?php esc_html_e( 'Right now', 'mmi-shared' ); ?></strong>
						<div>
							<?php if ( $state['source'] !== 'none' ) : ?>
								<span class="mmi-badge <?php echo $state['busy'] ? 'warning' : 'success'; ?>"><?php echo esc_html( $state['busy'] ? __( 'Busy: background work waits', 'mmi-shared' ) : __( 'Background work runs', 'mmi-shared' ) ); ?></span>
							<?php endif; ?>
							<?php echo esc_html( self::now_line( $state ) ); ?>
							<p class="description"><?php echo esc_html( self::source_line( $state['source'] ) ); ?></p>
						</div>
					</div>
					<?php if ( $own ) : ?>
						<?php $limit = (float) MMI_Settings::get( MMI_Resource_Guard::LIMIT_SETTING, 0 ); ?>
						<form id="mmi-server-load-form" class="mmi-label-grid-row" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<label for="mmi-server-load-max"><strong><?php esc_html_e( 'Wait above', 'mmi-shared' ); ?></strong></label>
							<div>
								<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>">
								<?php wp_nonce_field( self::SAVE ); ?>
								<input type="number" class="small-text" id="mmi-server-load-max" name="<?php echo esc_attr( self::FIELD ); ?>" value="<?php echo esc_attr( $limit > 0 ? (string) $limit : '' ); ?>" placeholder="<?php echo esc_attr( (string) MMI_Resource_Guard::automatic_max_load() ); ?>" min="<?php echo esc_attr( (string) self::MIN ); ?>" max="<?php echo esc_attr( (string) self::MAX ); ?>" step="<?php echo esc_attr( (string) self::STEP ); ?>" aria-describedby="mmi-server-load-help">
								<?php esc_html_e( 'load', 'mmi-shared' ); ?>
								<p class="description" id="mmi-server-load-help"><?php echo esc_html( self::limit_help() ); ?></p>
							</div>
						</form>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/** What the server is doing now, against its limit. */
	private static function now_line( array $state ): string {
		if ( $state['source'] === 'load' ) {
			/* translators: 1: load average, 2: limit */
			return sprintf( __( 'Load %1$s, limit %2$s.', 'mmi-shared' ), number_format_i18n( $state['value'], 2 ), (string) round( $state['limit'], 2 ) );
		}
		if ( $state['source'] === 'wait' ) {
			/* translators: 1: percent now, 2: percent from which it is busy */
			return sprintf( __( 'Waits for the processor %1$d%% of the time; busy above %2$d%%.', 'mmi-shared' ), round( $state['value'] ), round( $state['limit'] ) );
		}
		return __( 'This server doesn’t say how busy it is, so background work never waits for it.', 'mmi-shared' );
	}

	/** How that is known on this site. */
	private static function source_line( string $source ): string {
		if ( $source === 'load' ) {
			return __( 'The server’s own load average: how many tasks run or wait for a processor, over the last minute. On shared hosting it counts every site on the machine.', 'mmi-shared' );
		}
		if ( $source === 'wait' ) {
			return __( 'Your host hides the server’s load, so your plugins time a short piece of their own work instead. There is no limit to set.', 'mmi-shared' );
		}
		return __( 'Neither the load nor the processor time used can be read here.', 'mmi-shared' );
	}

	/** What the limit does, with this server's automatic one. */
	private static function limit_help(): string {
		$cores = MMI_Resource_Guard::get_cores();
		$auto  = (string) MMI_Resource_Guard::automatic_max_load();
		return __( 'A higher number gets background work done sooner; the site may answer more slowly meanwhile.', 'mmi-shared' ) . ' '
			. ( $cores
				/* translators: 1: automatic limit, 2: number of processors */
				? sprintf( _n( 'Empty is automatic: %1$s here, with %2$d processor.', 'Empty is automatic: %1$s here, with %2$d processors.', $cores, 'mmi-shared' ), $auto, $cores )
				/* translators: %s: automatic limit */
				: sprintf( __( 'Empty is automatic: %s here.', 'mmi-shared' ), $auto ) );
	}
}

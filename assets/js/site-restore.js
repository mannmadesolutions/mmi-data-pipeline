/**
 * Restore a site section (MMI_Site_Restore_Admin): takes a package in, then follows the restore. See step-job.js.
 */
( function () {
	'use strict';

	const section = document.querySelector( '#mmi-site-restore' );
	if ( ! section ) {
		return;
	}
	window.mmiStepJob( {
		section,
		config: window.mmiSiteRestore,
		late: 'The restore had already finished. Undo brings your old site back.',
		actions: ( { ask, goOn, send, state, leave } ) => ( {
			upload: send,
			link: async () => {
				await ask( 'link', { link: state.querySelector( '#mmi-site-restore-link' ).value } );
				await goOn( 'fetch', 'receiving' );
			},
			unlock: () => ask( 'unlock', { password: state.querySelector( '#mmi-site-restore-password' ).value } ),
			own: () => ask( 'own', { package: state.querySelector( '#mmi-site-restore-own' ).value } ),
			again: () => ask( 'again' ),
			fetch: () => goOn( 'fetch', 'receiving' ),
			start: async () => {
				await ask( 'start', { confirm: state.querySelector( '#mmi-site-restore-confirm' ).value } );
				await goOn( 'step', 'running' );
			},
			step: () => goOn( 'step', 'running' ),
			undo: async () => {
				await ask( 'undo' );
				leave(); // the old site's own sign-in
			},
		} ),
	} );
}() );

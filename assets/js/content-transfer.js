/**
 * Content export (Export tab) and Content import (Import tab): what to pack and what to do with each page, then follow
 * the job. See step-job.js.
 */
( function () {
	'use strict';

	const SEARCH_MS = 400;

	const exporting = document.querySelector( '#mmi-content-export' );
	if ( exporting ) {
		const types = [ ...exporting.querySelectorAll( '#mmi-content-types tbody tr' ) ];
		const ticked = ( name ) => [ ...exporting.querySelectorAll( `input[name="${ name }"]:checked` ) ].map( ( box ) => box.value );

		const choice = () => ( {
			types: Object.fromEntries( types.filter( ( row ) => row.querySelector( 'td input' ).checked ).map( ( row ) => [
				row.dataset.type,
				row.querySelector( 'select' ).value === 'all' ? true : [ ...row.querySelectorAll( '.mmi-content-pick li input:checked' ) ].map( ( box ) => Number( box.value ) ),
			] ) ),
			taxonomies: ticked( 'taxonomy' ),
			menus: ticked( 'menu' ).map( Number ),
			media: ticked( 'media' ).length > 0,
			theme: ticked( 'theme' ).length > 0,
		} );

		window.mmiStepJob( {
			section: exporting,
			config: window.mmiContentExport,
			late: 'The export had already finished: it is in the list.',
			actions: ( { ask, goOn } ) => {
				/** Shows what a search found under what is already ticked. */
				const look = async ( row ) => {
					const list = row.querySelector( '.mmi-content-pick ul' );
					const { found } = await ask( 'find', { type: row.dataset.type, search: row.querySelector( 'input[type="search"]' ).value } );
					const kept = [ ...list.children ].filter( ( item ) => item.querySelector( 'input' ).checked );
					const have = new Set( kept.map( ( item ) => item.querySelector( 'input' ).value ) );
					list.replaceChildren( ...kept, ...found.filter( ( { id } ) => ! have.has( String( id ) ) ).map( ( { id, title } ) => {
						const item = document.createElement( 'li' );
						const label = document.createElement( 'label' );
						const box = document.createElement( 'input' );
						box.type = 'checkbox';
						box.value = id;
						label.append( box, ` ${ title }` );
						item.append( label );
						return item;
					} ) );
				};
				types.forEach( ( row ) => {
					const pick = row.querySelector( '.mmi-content-pick' );
					let timer = 0;
					row.querySelector( 'select' ).addEventListener( 'change', ( event ) => {
						pick.hidden = event.target.value === 'all';
						row.querySelector( 'td input' ).checked = true;
						if ( ! pick.hidden && ! pick.querySelector( 'li' ) ) {
							look( row );
						}
					} );
					pick.querySelector( 'input' ).addEventListener( 'input', () => {
						clearTimeout( timer );
						timer = setTimeout( () => look( row ), SEARCH_MS );
					} );
				} );
				return {
					start: async () => {
						await ask( 'start', { choice: JSON.stringify( choice() ) } );
						await goOn( 'step', 'running' );
					},
					step: () => goOn( 'step', 'running' ),
					remove: ( _, button ) => ask( 'delete', { job: button.dataset.job } ),
				};
			},
		} );
	}

	const importing = document.querySelector( '#mmi-content-import' );
	if ( importing ) {
		window.mmiStepJob( {
			section: importing,
			config: window.mmiContentImport,
			late: 'The import had already finished. Undo takes it back.',
			actions: ( { ask, goOn, send, state } ) => ( {
				upload: async ( files ) => {
					await send( files );
					await goOn( 'step', 'running' );
				},
				start: async () => {
					const choices = Object.fromEntries( [ ...state.querySelectorAll( 'select[data-row]' ) ].map( ( select ) => [ select.dataset.row, select.value ] ) );
					await ask( 'start', { choices: JSON.stringify( choices ), styles: state.querySelector( '#mmi-content-styles' )?.value || 'missing' } );
					await goOn( 'step', 'running' );
				},
				step: () => goOn( 'step', 'running' ),
				undo: async () => {
					await ask( 'undo' );
					await goOn( 'undo', 'undoing' );
				},
			} ),
		} );
	}
}() );

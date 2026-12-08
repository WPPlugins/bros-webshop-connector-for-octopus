/**
 * B.R.O.S. Webshop Connector for Octopus - plugin admin pages.
 *
 * 1. Wizard: sales and credit-note journal choices follow the chosen book year.
 * 2. Product mappings: rows show "still to save" until the form is saved.
 *
 * Each part only runs when its own elements are on the page.
 */
( function () {
	'use strict';

	var i18n = window.brosOctopusFreeAdmin || {};

	function initWizardJournals() {
		var bookyear      = document.querySelector( '[data-bros-bookyear-select]' );
		var journal       = document.querySelector( '[data-bros-journal-select]' );
		var creditJournal = document.querySelector( '[data-bros-credit-journal-select]' );
		var dataNode      = document.getElementById( 'bros-octopus-free-journals-by-bookyear' );
		if ( ! bookyear || ! journal || ! creditJournal || ! dataNode ) {
			return;
		}
		var choices = {};
		try {
			choices = JSON.parse( dataNode.getAttribute( 'data-journals' ) || '{}' ) || {};
		} catch ( e ) {
			choices = {};
		}
		var initiallySelected       = journal.getAttribute( 'data-selected-journal' ) || '';
		var initiallySelectedCredit = creditJournal.getAttribute( 'data-selected-credit-journal' ) || '__same__';

		function addJournalOptions( select, rows, desired, includeSame ) {
			select.innerHTML = '';
			var placeholder = document.createElement( 'option' );
			placeholder.value = includeSame ? '__same__' : '';
			placeholder.textContent = includeSame ? ( i18n.sameJournal || '' ) : ( i18n.chooseJournal || '' );
			if ( desired === placeholder.value ) {
				placeholder.selected = true;
			}
			select.appendChild( placeholder );
			var eligible = [];
			rows.forEach( function ( row ) {
				if ( ! row || ! row.key || ! row.is_sales ) {
					return;
				}
				var option = document.createElement( 'option' );
				option.value = String( row.key );
				option.textContent = String( row.key ) + ( row.name ? ' - ' + String( row.name ) : '' );
				if ( ! row.eligible ) {
					option.disabled = true;
				} else {
					eligible.push( option.value );
				}
				if ( desired && option.value === desired ) {
					option.selected = true;
				}
				select.appendChild( option );
			} );
			if ( ! includeSame && ! desired && eligible.length === 1 ) {
				select.value = eligible[ 0 ];
			}
		}

		var journalStage = document.querySelector( '[data-bros-progressive-stage="journal"]' );
		var creditStage  = document.querySelector( '[data-bros-progressive-stage="credit"]' );

		function updateProgressiveStages() {
			if ( journalStage ) {
				journalStage.hidden = ! bookyear.value;
			}
			if ( creditStage ) {
				creditStage.hidden = ! journal.value;
			}
		}

		function rebuild( keepSelection ) {
			var rows = choices[ String( bookyear.value ) ] || choices[ bookyear.value ] || [];
			addJournalOptions( journal, rows, keepSelection ? initiallySelected : '', false );
			addJournalOptions( creditJournal, rows, keepSelection ? initiallySelectedCredit : '__same__', true );
			updateProgressiveStages();
		}

		bookyear.addEventListener( 'change', function () {
			initiallySelected = '';
			initiallySelectedCredit = '__same__';
			rebuild( false );
		} );
		journal.addEventListener( 'change', updateProgressiveStages );
		creditJournal.addEventListener( 'change', updateProgressiveStages );
		if ( bookyear.value ) {
			rebuild( true );
		} else {
			updateProgressiveStages();
		}
	}

	function initProductMappings() {
		var form   = document.getElementById( 'bros-octopus-free-product-mappings-form' );
		var notice = document.getElementById( 'bros-octopus-free-unsaved-mappings' );
		if ( ! form ) {
			return;
		}

		function refreshMappingState() {
			var changed = false;
			form.querySelectorAll( '.bros-octopus-free-mapping-select[data-saved-value]' ).forEach( function ( select ) {
				var row       = select.closest( 'tr' );
				var cell      = row ? row.querySelector( '.bros-octopus-free-mapping-status' ) : null;
				var badge     = cell ? cell.querySelector( '.bros-octopus-free-badge' ) : null;
				var isChanged = String( select.value ) !== String( select.getAttribute( 'data-saved-value' ) );
				changed = changed || isChanged;
				if ( ! badge || ! cell ) {
					return;
				}
				badge.classList.remove( 'bros-octopus-free-badge--safe', 'bros-octopus-free-badge--neutral', 'bros-octopus-free-badge--warning' );
				if ( isChanged ) {
					badge.classList.add( 'bros-octopus-free-badge--warning' );
					badge.textContent = i18n.stillToSave || '';
				} else {
					badge.classList.add( cell.getAttribute( 'data-saved-status-class' ) );
					badge.textContent = cell.getAttribute( 'data-saved-status-text' );
				}
			} );
			if ( notice ) {
				notice.hidden = ! changed;
			}
		}

		form.addEventListener( 'change', function ( event ) {
			if ( event.target && event.target.classList.contains( 'bros-octopus-free-mapping-select' ) ) {
				refreshMappingState();
			}
		} );
		refreshMappingState();
	}

	function init() {
		initWizardJournals();
		initProductMappings();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );

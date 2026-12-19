/**
 * Brings the calculators rendered by includes/Renderer.php to life.
 *
 * Everything is computed in the browser: the values a reader enters never
 * leave the page.
 */
'use strict';

const { Calculator } = require( './engine.js' );
const expression = require( './expression.js' );
const config = require( './config.json' );

const UNIT_SYSTEMS = [ 'si', 'us' ];
/** Cookie remembering the unit system the reader chose. */
const SYSTEM_COOKIE = 'medcalc-units';
const SYSTEM_COOKIE_DAYS = 365;
const NO_VALUE = '—';
/** Most rows a reader can add to a repeated group of inputs. */
const MAX_ROWS = 30;
const NUMBER_PATTERN = /^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/;

/** Every calculator set up in the page, to apply a unit system change to all of them. */
const instances = [];

function getUnitSystem() {
	const chosen = mw.cookie.get( SYSTEM_COOKIE );
	return UNIT_SYSTEMS.includes( chosen ) ? chosen : config.MedicalCalculatorsDefaultUnitSystem;
}

/**
 * Remember the unit system the reader prefers and show every calculator of
 * the page in it.
 *
 * @param {string} system
 */
function setUnitSystem( system ) {
	mw.cookie.set( SYSTEM_COOKIE, system, { expires: SYSTEM_COOKIE_DAYS * 86400 } );
	forgetRemovedInstances();
	instances.forEach( ( instance ) => instance.applyUnitSystem( system ) );
}

/**
 * Let go of the calculators that are no longer in the page: a live preview
 * replaces the content, and with it every calculator, each time it runs.
 */
function forgetRemovedInstances() {
	for ( let i = instances.length - 1; i >= 0; i-- ) {
		if ( !instances[ i ].root.isConnected ) {
			instances.splice( i, 1 );
		}
	}
}

/**
 * Show a calculator as out of order: its controls are disabled and the
 * reader is told why nothing happens.
 *
 * @param {HTMLElement} root Element with the ext-medcalc class.
 */
function disableRoot( root ) {
	root.classList.add( 'ext-medcalc--disabled' );
	// The tabs of the notes and the method stay usable: they only show text.
	root.querySelectorAll( 'input, select, button:not([role="tab"])' ).forEach( ( control ) => {
		control.disabled = true;
	} );
	const status = root.querySelector( '.ext-medcalc-status' );
	if ( status ) {
		status.textContent = mw.msg( 'medicalcalculators-self-test-failed' );
		status.hidden = false;
	}
}

/**
 * Turn the tab list of the notes and the method into working tabs. Until
 * then every panel is shown and the list is hidden, which is also how a
 * reader without the script and a printed page see them.
 *
 * @param {HTMLElement} root Element with the ext-medcalc class.
 */
function setupTabs( root ) {
	const container = root.querySelector( '.ext-medcalc-tabs' );
	if ( !container ) {
		return;
	}
	const tabs = Array.from( container.querySelectorAll( '[role="tab"]' ) );
	const select = ( selected ) => {
		tabs.forEach( ( tab ) => {
			const isSelected = tab === selected;
			tab.setAttribute( 'aria-selected', String( isSelected ) );
			tab.tabIndex = isSelected ? 0 : -1;
			container.querySelector( '#' + CSS.escape( tab.getAttribute( 'aria-controls' ) ) )
				.setAttribute( 'aria-hidden', String( !isSelected ) );
		} );
	};

	container.addEventListener( 'click', ( event ) => {
		const tab = event.target.closest( '[role="tab"]' );
		if ( tab ) {
			select( tab );
		}
	} );
	// Arrow keys, Home and End move between the tabs (WAI-ARIA tabs pattern).
	container.addEventListener( 'keydown', ( event ) => {
		const index = tabs.indexOf( event.target );
		if ( index === -1 ) {
			return;
		}
		const next = {
			ArrowRight: tabs[ ( index + 1 ) % tabs.length ],
			ArrowLeft: tabs[ ( index - 1 + tabs.length ) % tabs.length ],
			Home: tabs[ 0 ],
			End: tabs[ tabs.length - 1 ]
		}[ event.key ];
		if ( next ) {
			event.preventDefault();
			select( next );
			next.focus();
		}
	} );

	select( tabs[ 0 ] );
	container.classList.add( 'ext-medcalc-tabs--ready' );
}

/** @type {HTMLDialogElement|null} The unit preferences dialog, shared by the calculators of the page. */
let settingsDialog = null;

function element( tag, className, text ) {
	const node = document.createElement( tag );
	node.className = className;
	if ( text !== undefined ) {
		node.textContent = text;
	}
	return node;
}

function buildSettingsDialog() {
	const dialog = element( 'dialog', 'ext-medcalc-dialog' );
	dialog.setAttribute( 'aria-labelledby', 'ext-medcalc-dialog-title' );

	const title = element( 'div', 'ext-medcalc-dialog-title', mw.msg( 'medicalcalculators-settings' ) );
	title.id = 'ext-medcalc-dialog-title';
	dialog.appendChild( title );
	dialog.appendChild( element( 'p', 'ext-medcalc-dialog-help', mw.msg( 'medicalcalculators-settings-help' ) ) );

	UNIT_SYSTEMS.forEach( ( system ) => {
		const id = 'ext-medcalc-dialog-' + system;
		const radio = element( 'div', 'cdx-radio' );
		const wrapper = element( 'div', 'cdx-radio__wrapper' );
		const input = element( 'input', 'cdx-radio__input' );
		input.type = 'radio';
		input.name = 'ext-medcalc-system';
		input.id = id;
		input.value = system;
		// Messages: medicalcalculators-system-si, medicalcalculators-system-us
		const label = element( 'label', 'cdx-radio__label', mw.msg( 'medicalcalculators-system-' + system ) );
		label.htmlFor = id;
		wrapper.append( input, element( 'span', 'cdx-radio__icon' ), label );
		radio.appendChild( wrapper );
		dialog.appendChild( radio );
	} );

	const actions = element( 'div', 'ext-medcalc-dialog-actions' );
	const close = element(
		'button',
		'cdx-button cdx-button--action-progressive cdx-button--weight-primary',
		mw.msg( 'medicalcalculators-settings-close' )
	);
	close.type = 'button';
	close.addEventListener( 'click', () => dialog.close() );
	actions.appendChild( close );
	dialog.appendChild( actions );

	dialog.addEventListener( 'change', ( event ) => setUnitSystem( event.target.value ) );
	// A click on the backdrop lands on the dialog element itself, but so
	// does one in the padding of the box: only a click outside the box closes.
	dialog.addEventListener( 'click', ( event ) => {
		const box = dialog.getBoundingClientRect();
		const outside = event.clientX < box.left || event.clientX > box.right ||
			event.clientY < box.top || event.clientY > box.bottom;
		if ( event.target === dialog && outside ) {
			dialog.close();
		}
	} );

	document.body.appendChild( dialog );
	return dialog;
}

function openSettingsDialog() {
	settingsDialog = settingsDialog || buildSettingsDialog();
	settingsDialog.querySelector( 'input[value="' + getUnitSystem() + '"]' ).checked = true;
	settingsDialog.showModal();
}

/**
 * Index of the unit to display for a unit system; mirrors Renderer::pickUnit().
 *
 * @param {Object[]} units
 * @param {string} system
 * @return {number}
 */
function pickUnit( units, system ) {
	let index = units.findIndex( ( unit ) => unit.system === system );
	if ( index === -1 ) {
		index = units.findIndex( ( unit ) => unit.system === undefined );
	}
	return index === -1 ? 0 : index;
}

/**
 * Parse what a reader typed: a decimal comma is accepted, as are spaces.
 *
 * @param {string} text
 * @return {number|null} Null when the text is not a number.
 */
function parseNumber( text ) {
	const normalised = text.replace( /\s/g, '' ).replace( ',', '.' ).replace( '−', '-' );
	return NUMBER_PATTERN.test( normalised ) ? parseFloat( normalised ) : null;
}

function formatNumber( value, decimals ) {
	const options = { useGrouping: false };
	if ( decimals !== undefined ) {
		options.minimumFractionDigits = decimals;
		options.maximumFractionDigits = decimals;
	} else {
		options.maximumFractionDigits = 6;
	}
	try {
		return new Intl.NumberFormat( mw.config.get( 'wgPageContentLanguage' ), options ).format( value );
	} catch ( e ) {
		return decimals !== undefined ? value.toFixed( decimals ) : String( value );
	}
}

/**
 * A day number as a date in the language of the page.
 *
 * @param {number} days
 * @return {string}
 */
function formatDate( days ) {
	const date = expression.daysToDate( days );
	const pad = ( number, length ) => String( number ).padStart( length, '0' );
	const iso = pad( date[ 0 ], 4 ) + '-' + pad( date[ 1 ], 2 ) + '-' + pad( date[ 2 ], 2 );
	try {
		// Built and displayed in UTC: the day must not shift with the reader's time zone.
		const utc = new Date( Date.UTC( 2000, date[ 1 ] - 1, date[ 2 ] ) );
		utc.setUTCFullYear( date[ 0 ] );
		return new Intl.DateTimeFormat(
			mw.config.get( 'wgPageContentLanguage' ),
			{ dateStyle: 'long', timeZone: 'UTC' }
		).format( utc );
	} catch ( e ) {
		return iso;
	}
}

/**
 * @return {number} Day number of today, where the reader is.
 */
function getToday() {
	const now = new Date();
	return expression.dateToDays( now.getFullYear(), now.getMonth() + 1, now.getDate() );
}

function setMessage( element, type, text ) {
	element.textContent = text || '';
	element.classList.toggle( 'ext-medcalc-message--error', type === 'error' );
	element.classList.toggle( 'ext-medcalc-message--warning', type === 'warning' );
}

class CalculatorWidget {
	/**
	 * @param {HTMLElement} root Element with the ext-medcalc class.
	 */
	constructor( root ) {
		this.root = root;
		this.definition = JSON.parse( root.dataset.mwMedcalc );
		this.status = root.querySelector( '.ext-medcalc-status' );

		// The definition was validated and its tests run in PHP when the
		// page was saved. Run them again here: a browser in which this
		// engine disagrees with the reference must not show results.
		try {
			this.calculator = new Calculator( this.definition );
			if ( this.calculator.runTests().length ) {
				throw new Error( 'Embedded tests failed' );
			}
		} catch ( e ) {
			this.disable();
			mw.log.error( 'MedicalCalculators: ' + this.definition.id + ': ' + e.message );
			return;
		}

		this.inputs = this.definition.inputs.map( ( input ) => {
			const field = root.querySelector( '.ext-medcalc-field[data-input="' + input.name + '"]' );
			return {
				definition: input,
				field: field,
				message: field.querySelector( '.ext-medcalc-message' ),
				unitSelect: field.querySelector( '.ext-medcalc-unit-select' ),
				bandPoints: field.querySelector( '.ext-medcalc-band-points' ),
				// The rows of the group, for an input the reader can repeat.
				repeat: input.repeat !== undefined ? field.closest( '.ext-medcalc-repeat' ) : null
			};
		} );
		// A pristine row of each repeated group, to copy when the reader adds one.
		this.rowCount = 0;
		root.querySelectorAll( '.ext-medcalc-repeat' ).forEach( ( repeat ) => {
			repeat.rowTemplate = repeat.querySelector( '.ext-medcalc-repeat-row' ).cloneNode( true );
		} );
		this.outputs = this.definition.outputs.filter( ( output ) => !output.hidden ).map( ( output ) => {
			const element = root.querySelector( '.ext-medcalc-output[data-output="' + output.name + '"]' );
			return {
				definition: output,
				value: element.querySelector( '.ext-medcalc-output-value' ),
				message: element.querySelector( '.ext-medcalc-message' ),
				unitSelect: element.querySelector( '.ext-medcalc-unit-select' ),
				ranges: Array.from( element.querySelectorAll( '.ext-medcalc-range' ) )
			};
		} );
		this.applyUnitSystem( getUnitSystem() );

		root.addEventListener( 'input', () => this.update() );
		root.addEventListener( 'change', () => this.update() );
		root.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '.ext-medcalc-repeat-add, .ext-medcalc-repeat-remove' );
			if ( button && button.classList.contains( 'ext-medcalc-repeat-add' ) ) {
				this.addRow( button.closest( '.ext-medcalc-repeat' ) ).querySelector( 'input, select' ).focus();
			} else if ( button ) {
				this.removeRow( button.closest( '.ext-medcalc-repeat-row' ) );
			}
		} );

		const settings = root.querySelector( '.ext-medcalc-settings' );
		if ( settings ) {
			settings.addEventListener( 'click', openSettingsDialog );
		}

		root.classList.add( 'ext-medcalc--ready' );
		forgetRemovedInstances();
		instances.push( this );
		this.update();
	}

	/**
	 * The rows of a repeated input, each as the item readInput() expects.
	 *
	 * @param {Object} item
	 * @return {Object[]}
	 */
	getRows( item ) {
		const selector = '.ext-medcalc-field[data-input="' + item.definition.name + '"]';
		return Array.from( item.repeat.querySelectorAll( selector ) ).map( ( field ) => ( {
			definition: item.definition,
			field: field,
			message: field.querySelector( '.ext-medcalc-message' ),
			unitSelect: field.querySelector( '.ext-medcalc-unit-select' )
		} ) );
	}

	/**
	 * @param {HTMLElement} repeat Repeated group.
	 * @return {HTMLElement} The new, empty row.
	 */
	addRow( repeat ) {
		const rows = repeat.querySelector( '.ext-medcalc-repeat-rows' );
		const row = repeat.rowTemplate.cloneNode( true );
		// Keep ids unique, and labels attached to their own control.
		const suffix = '-row' + ( ++this.rowCount );
		row.querySelectorAll( '[id]' ).forEach( ( node ) => {
			node.id += suffix;
		} );
		row.querySelectorAll( 'label[for]' ).forEach( ( label ) => {
			label.htmlFor += suffix;
		} );
		// A new row starts in the units the reader is using in the last one.
		const last = rows.lastElementChild;
		if ( last ) {
			const selects = last.querySelectorAll( '.ext-medcalc-unit-select' );
			row.querySelectorAll( '.ext-medcalc-unit-select' ).forEach( ( select, index ) => {
				select.selectedIndex = selects[ index ].selectedIndex;
			} );
		}
		rows.appendChild( row );
		repeat.querySelector( '.ext-medcalc-repeat-add' ).disabled = rows.children.length >= MAX_ROWS;
		return row;
	}

	/**
	 * @param {HTMLElement} row
	 */
	removeRow( row ) {
		const repeat = row.closest( '.ext-medcalc-repeat' );
		row.remove();
		// There is always a row to fill in.
		if ( !repeat.querySelector( '.ext-medcalc-repeat-row' ) ) {
			this.addRow( repeat );
		}
		repeat.querySelector( '.ext-medcalc-repeat-add' ).disabled = false;
		this.update();
	}

	disable() {
		disableRoot( this.root );
	}

	/**
	 * Display every input and output in the unit of a system; the reader may
	 * then change the unit of any of them on its own. The numbers already
	 * entered are left as they are: the reader chooses the unit that matches
	 * the value at hand.
	 *
	 * @param {string} system
	 */
	applyUnitSystem( system ) {
		this.inputs.concat( this.outputs ).forEach( ( item ) => {
			( item.repeat ? this.getRows( item ) : [ item ] ).forEach( ( row ) => {
				if ( row.unitSelect ) {
					row.unitSelect.selectedIndex = pickUnit( item.definition.units, system );
				}
			} );
		} );
		this.update();
	}

	/**
	 * The unit an input or output is currently displayed in.
	 *
	 * @param {Object} item
	 * @return {Object} Unit; the identity conversion when the item has no unit.
	 */
	getUnit( item ) {
		const units = item.definition.units;
		if ( !units || !units.length ) {
			return { factor: 1, offset: 0 };
		}
		return units[ item.unitSelect ? item.unitSelect.selectedIndex : 0 ];
	}

	/**
	 * Read an input as the variable formulas use.
	 *
	 * @param {Object} item
	 * @return {number|null} Null when the input has no usable value.
	 */
	readInput( item ) {
		const input = item.definition;

		if ( input.type === 'boolean' ) {
			return item.field.querySelector( 'input' ).checked ? input.points : 0;
		}

		if ( input.type === 'choice' && input.repeat !== undefined ) {
			const selected = item.field.querySelector( 'select' ).value;
			return selected === '' ? null : input.options[ Number( selected ) ].points;
		}

		if ( input.type === 'choice' ) {
			const checked = item.field.querySelector( 'input:checked' );
			return checked ? input.options[ Number( checked.value ) ].points : null;
		}

		const text = item.field.querySelector( 'input' ).value.trim();
		if ( text === '' ) {
			setMessage( item.message );
			return null;
		}
		if ( input.type === 'date' ) {
			// The browser hands a date over as YYYY-MM-DD, or as nothing while it is incomplete.
			return expression.parseDate( text );
		}
		const entered = parseNumber( text );
		if ( entered === null ) {
			setMessage( item.message, 'error', mw.msg( 'medicalcalculators-input-invalid' ) );
			return null;
		}

		// Limits are expressed in the canonical unit; show them in the displayed one.
		const unit = this.getUnit( item );
		const value = entered * unit.factor + unit.offset;
		const display = ( limit ) => formatNumber( expression.round( ( limit - unit.offset ) / unit.factor, 4 ) );

		if ( input.min !== undefined && value < input.min ) {
			setMessage( item.message, 'error', mw.msg( 'medicalcalculators-input-below-min', display( input.min ) ) );
			return null;
		}
		if ( input.max !== undefined && value > input.max ) {
			setMessage( item.message, 'error', mw.msg( 'medicalcalculators-input-above-max', display( input.max ) ) );
			return null;
		}
		if ( ( input.warnMin !== undefined && value < input.warnMin ) ||
			( input.warnMax !== undefined && value > input.warnMax )
		) {
			setMessage( item.message, 'warning', mw.msg( 'medicalcalculators-input-unusual' ) );
		} else {
			setMessage( item.message );
		}
		return value;
	}

	/**
	 * Show the inputs whose condition holds, hide the others, and display
	 * the points each banded number is worth.
	 *
	 * @param {Object} resolved Result of Calculator.resolveInputs().
	 */
	showInputs( resolved ) {
		this.inputs.forEach( ( item ) => {
			const name = item.definition.name;
			if ( item.repeat ) {
				// Always shown, and its first row may be gone.
				return;
			}
			item.field.hidden = !resolved.visible[ name ];

			if ( item.bandPoints ) {
				const points = resolved.points[ name ];
				item.bandPoints.textContent = points === null || points === undefined ?
					'' :
					( points > 0 ? '+' : '' ) + formatNumber( points );
			}
		} );

		// A heading with none of its inputs left would hang in the air.
		this.root.querySelectorAll( '.ext-medcalc-group' ).forEach( ( group ) => {
			group.hidden = !group.querySelector( '.ext-medcalc-field:not([hidden])' );
		} );
	}

	update() {
		const variables = { today: getToday() };
		this.inputs.forEach( ( item ) => {
			variables[ item.definition.name ] = item.repeat ?
				this.getRows( item ).map( ( row ) => this.readInput( row ) ) :
				this.readInput( item );
		} );

		this.showInputs( this.calculator.resolveInputs( variables ) );

		const results = this.calculator.compute( variables );

		this.outputs.forEach( ( item ) => {
			const output = item.definition;
			const result = results[ output.name ];

			let text = NO_VALUE;
			if ( result.value !== null && output.type === 'date' ) {
				text = formatDate( result.value );
			} else if ( result.value !== null ) {
				const unit = this.getUnit( item );
				const decimals = unit.decimals !== undefined ? unit.decimals : output.decimals;
				// The canonical unit shows the very value the ranges were
				// matched against; other units are converted from the
				// unrounded result so rounding is not applied twice.
				const value = unit.factor === 1 && unit.offset === 0 && decimals === output.decimals ?
					result.value :
					expression.round( ( result.raw - unit.offset ) / unit.factor, decimals );
				text = formatNumber( value, decimals );
			}
			// An output with hideValue only shows its interpretation.
			if ( item.value ) {
				item.value.textContent = text;
			}

			item.ranges.forEach( ( range, index ) => {
				range.hidden = index !== result.range;
			} );

			// A missing value is the normal state of an empty form; only an
			// impossible computation deserves a message.
			setMessage(
				item.message,
				'error',
				result.error === 'domain' ? mw.msg( 'medicalcalculators-output-impossible' ) : ''
			);
		} );
	}
}

function init( $content ) {
	$content.find( '.ext-medcalc' ).each( ( index, root ) => {
		if ( !root.dataset.medcalcReady ) {
			root.dataset.medcalcReady = '1';
			setupTabs( root );
			// A calculator that fails to start must not take the other
			// calculators of the page down with it.
			try {
				// eslint-disable-next-line no-new
				new CalculatorWidget( root );
			} catch ( e ) {
				// Without this the calculator would look usable and never answer.
				disableRoot( root );
				mw.log.error( 'MedicalCalculators: ' + e.message );
			}
		}
	} );
}

mw.hook( 'wikipage.content' ).add( init );

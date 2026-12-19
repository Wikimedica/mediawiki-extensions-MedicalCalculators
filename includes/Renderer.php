<?php

namespace MediaWiki\Extension\MedicalCalculators;

use MediaWiki\Html\Html;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Parser\Sanitizer;

/**
 * Renders a validated calculator definition as an HTML form.
 *
 * The form is complete without JavaScript (so it is laid out before the
 * module loads, and prints); resources/ext.medicalCalculators/init.js then
 * reads the definition from the data-mw-medcalc attribute and computes the
 * results in the browser.
 *
 * The markup must not contain line breaks: it is returned to the parser as a
 * strip item, which is put back before the block-level pass, and a line
 * break would make that pass insert paragraphs in the form. Block texts
 * (description, notes, method) are the exception: they are deliberately put on their
 * own lines so that lists and paragraphs written by the author are rendered.
 */
class Renderer {

	/** Placeholder shown while an output has no value. */
	private const NO_VALUE = '—';

	private Parser $parser;
	private PPFrame $frame;

	/** @var string Prefix making the element ids of this rendering unique in the page. */
	private string $idPrefix;

	/** @var bool Whether the points of checkboxes and options are shown. */
	private bool $showPoints;

	public function __construct(
		private readonly string $language,
		private readonly string $defaultUnitSystem,
		private readonly string $boxClass = ''
	) {
	}

	/**
	 * @param Parser $parser
	 * @param PPFrame $frame
	 * @param array $definition Normalised definition.
	 * @param int $instance Number of this calculator within the page, for unique ids.
	 * @param bool $withAnchor Whether to give the calculator a linkable id;
	 *   false when the same calculator is already present higher in the page.
	 * @return string HTML
	 */
	public function render(
		Parser $parser, PPFrame $frame, array $definition, int $instance, bool $withAnchor
	): string {
		$this->parser = $parser;
		$this->frame = $frame;
		$this->idPrefix = 'medcalc-' . $instance . '-';
		// Points only mean something to the reader when an output adds them
		// up; in a formula a checkbox is just a 0 or 1 flag.
		$this->showPoints = false;
		foreach ( $definition['outputs'] as $output ) {
			if ( !isset( $output['formula'] ) && $output['type'] !== 'text' ) {
				$this->showPoints = true;
			}
		}

		$title = $this->inline( $definition['title'] );
		if ( isset( $definition['references'] ) ) {
			// <ref> tags: their footnote markers sit next to the title and the
			// citations join the reference list of the page.
			$title .= Html::rawElement(
				'span',
				[ 'class' => 'ext-medcalc-references' ],
				$this->inline( $definition['references'] )
			);
		}
		$html = Html::rawElement( 'div', [ 'class' => 'ext-medcalc-title' ], $title );

		if ( isset( $definition['description'] ) ) {
			$html .= $this->block( 'ext-medcalc-description', $definition['description'] );
		}

		$html .= Html::rawElement(
			'div',
			[ 'class' => 'ext-medcalc-inputs' ],
			$this->renderInputs( $definition['inputs'] )
		);

		// An inline output joins the line of the output displayed before it.
		$lines = [];
		foreach ( $definition['outputs'] as $output ) {
			if ( $output['hidden'] ) {
				continue;
			}
			if ( ( $output['inline'] ?? false ) && $lines ) {
				$lines[count( $lines ) - 1][] = $this->renderOutput( $output );
			} else {
				$lines[] = [ $this->renderOutput( $output ) ];
			}
		}
		$outputs = '';
		foreach ( $lines as $line ) {
			$outputs .= count( $line ) === 1 ? $line[0] : Html::rawElement(
				'div',
				[ 'class' => 'ext-medcalc-output-line' ],
				implode( '', $line )
			);
		}
		$html .= Html::rawElement( 'div', [ 'class' => 'ext-medcalc-outputs', 'aria-live' => 'polite' ], $outputs );

		$html .= Html::element( 'div', [ 'class' => 'ext-medcalc-status', 'role' => 'alert', 'hidden' => true ] );
		$html .= Html::element(
			'div',
			[ 'class' => 'ext-medcalc-nojs' ],
			$parser->msg( 'medicalcalculators-nojs' )->text()
		);

		if ( isset( $definition['method'] ) ) {
			$html .= $this->renderTabs( $definition );
		} elseif ( isset( $definition['notes'] ) ) {
			$html .= $this->block( 'ext-medcalc-notes', $definition['notes'] );
		}

		if ( $this->hasUnitSystems( $definition ) ) {
			$html .= $this->renderSettingsButton();
		}

		return Html::rawElement(
			'div',
			[
				// The wiki's own box class when it has one, so that calculators
				// look like its other boxes.
				'class' => [ 'ext-medcalc', $this->boxClass !== '' ? $this->boxClass : 'ext-medcalc--box' ],
				'id' => $withAnchor ? 'calculator-' . $definition['id'] : null,
				'data-mw-medcalc' => json_encode(
					self::getClientDefinition( $definition ),
					JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
				),
			],
			$html
		);
	}

	/**
	 * What the browser needs to compute: the definition without its texts.
	 *
	 * Texts are rendered on the server, and when they come from template
	 * arguments they may hold parser strip markers that mean nothing outside
	 * of this parse.
	 */
	public static function getClientDefinition( array $definition ): array {
		$client = [ 'id' => $definition['id'], 'inputs' => [], 'outputs' => [], 'tests' => $definition['tests'] ];
		if ( $definition['tables'] ?? [] ) {
			$client['tables'] = $definition['tables'];
		}

		foreach ( $definition['inputs'] as $input ) {
			unset( $input['label'], $input['help'], $input['heading'], $input['codes'] );
			foreach ( $input['options'] ?? [] as $k => $option ) {
				unset( $input['options'][$k]['label'] );
			}
			$client['inputs'][] = $input;
		}
		foreach ( $definition['outputs'] as $output ) {
			unset( $output['label'], $output['codes'] );
			foreach ( $output['ranges'] ?? [] as $k => $range ) {
				unset( $output['ranges'][$k]['label'], $output['ranges'][$k]['level'] );
				// An empty PHP array would be encoded as a JSON list.
				$output['ranges'][$k] = (object)$output['ranges'][$k];
			}
			$client['outputs'][] = $output;
		}
		foreach ( $client['tests'] as &$test ) {
			$test['inputs'] = (object)$test['inputs'];
		}

		return $client;
	}

	/**
	 * Index of the unit to display for a unit system: the first unit of that
	 * system, else the first unit that belongs to no system, else the
	 * canonical unit. Mirrored by pickUnit() in init.js.
	 */
	public static function pickUnit( array $units, string $system ): int {
		foreach ( $units as $k => $unit ) {
			if ( ( $unit['system'] ?? null ) === $system ) {
				return $k;
			}
		}
		foreach ( $units as $k => $unit ) {
			if ( !isset( $unit['system'] ) ) {
				return $k;
			}
		}
		return 0;
	}

	private function hasUnitSystems( array $definition ): bool {
		foreach ( array_merge( $definition['inputs'], $definition['outputs'] ) as $item ) {
			foreach ( $item['units'] ?? [] as $unit ) {
				if ( isset( $unit['system'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The notes and the method, in tabs (Codex CSS-only tabs): the notes
	 * first, when there are any, and the method.
	 *
	 * Every panel is shown until init.js turns the list into working tabs,
	 * so that a reader without the script, or a printed page, keeps them all;
	 * the tab list stays hidden until then.
	 */
	private function renderTabs( array $definition ): string {
		$tabs = [];
		if ( isset( $definition['notes'] ) ) {
			$tabs['notes'] = $definition['notes'];
		}
		$tabs['method'] = $definition['method'];

		$list = '';
		$panels = '';
		$first = true;
		foreach ( $tabs as $name => $text ) {
			$tabId = $this->idPrefix . 'tab-' . $name;
			$panelId = $this->idPrefix . 'panel-' . $name;
			$list .= Html::element(
				'button',
				[
					'type' => 'button',
					'class' => 'cdx-tabs__list__item',
					'role' => 'tab',
					'id' => $tabId,
					'aria-controls' => $panelId,
					'aria-selected' => $first ? 'true' : 'false',
					'tabindex' => $first ? '0' : '-1',
				],
				// medicalcalculators-tab-notes, medicalcalculators-tab-method
				$this->parser->msg( 'medicalcalculators-tab-' . $name )->text()
			);
			$panels .= Html::rawElement(
				'section',
				[
					'class' => 'cdx-tab',
					'role' => 'tabpanel',
					'id' => $panelId,
					'aria-labelledby' => $tabId,
				],
				$this->block( 'ext-medcalc-' . $name, $text )
			);
			$first = false;
		}

		return Html::rawElement(
			'div',
			[ 'class' => 'cdx-tabs ext-medcalc-tabs' ],
			Html::rawElement(
				'div',
				[ 'class' => 'cdx-tabs__header' ],
				Html::rawElement( 'div', [ 'class' => 'cdx-tabs__list', 'role' => 'tablist' ], $list )
			) . Html::rawElement( 'div', [ 'class' => 'cdx-tabs__content' ], $panels )
		);
	}

	/**
	 * The gear button opening the reader's unit preferences; the dialog itself
	 * is built in the browser, where the preference lives.
	 */
	private function renderSettingsButton(): string {
		$label = $this->parser->msg( 'medicalcalculators-settings' )->text();
		return Html::rawElement(
			'div',
			[ 'class' => 'ext-medcalc-footer' ],
			Html::rawElement(
				'button',
				[
					'type' => 'button',
					'class' => 'cdx-button cdx-button--icon-only cdx-button--weight-quiet cdx-button--size-small'
						. ' ext-medcalc-settings',
					'title' => $label,
					'aria-label' => $label,
					'aria-haspopup' => 'dialog',
				],
				Html::element( 'span', [ 'class' => 'cdx-button__icon ext-medcalc-settings-icon', 'aria-hidden' => 'true' ] )
			)
		);
	}

	/**
	 * The inputs, in groups: an input with a heading starts a group that
	 * runs up to the next heading. Inputs before the first heading stand
	 * alone.
	 */
	private function renderInputs( array $inputs ): string {
		$html = '';
		$group = null;
		$closeGroup = function () use ( &$html, &$group ) {
			if ( $group !== null ) {
				$html .= Html::rawElement(
					'div',
					[ 'class' => 'ext-medcalc-group', 'role' => 'group', 'aria-labelledby' => $group['id'] ],
					Html::rawElement(
						'div',
						[ 'class' => 'ext-medcalc-group-heading', 'id' => $group['id'] ],
						$group['heading']
					) . $group['fields']
				);
				$group = null;
			}
		};

		foreach ( $inputs as $k => $input ) {
			$repeat = $input['repeat'] ?? null;
			if ( $repeat !== null && $k > 0 && ( $inputs[$k - 1]['repeat'] ?? null ) === $repeat ) {
				// Rendered with the first input of its row.
				continue;
			}
			if ( isset( $input['heading'] ) ) {
				$closeGroup();
				$group = [
					'id' => $this->idPrefix . $input['name'] . '-group',
					'heading' => $this->inline( $input['heading'] ),
					'fields' => '',
				];
			}

			if ( $repeat !== null ) {
				$row = [];
				for ( $j = $k; $j < count( $inputs ) && ( $inputs[$j]['repeat'] ?? null ) === $repeat; $j++ ) {
					$row[] = $inputs[$j];
				}
				$fields = $this->renderRepeat( $repeat, $row );
			} else {
				$fields = $this->renderInput( $input );
			}
			if ( $group !== null ) {
				$group['fields'] .= $fields;
			} else {
				$html .= $fields;
			}
		}
		$closeGroup();

		return $html;
	}

	/**
	 * A group of inputs the reader can add rows of. One row is rendered; the
	 * script copies it when the reader asks for another.
	 *
	 * @param string $name Name of the group.
	 * @param array[] $inputs Inputs that make up a row.
	 * @return string HTML
	 */
	private function renderRepeat( string $name, array $inputs ): string {
		$row = '';
		foreach ( $inputs as $input ) {
			$row .= $this->renderInput( $input );
		}
		$remove = $this->parser->msg( 'medicalcalculators-repeat-remove' )->text();
		$row .= Html::element(
			'button',
			[
				'type' => 'button',
				'class' => 'cdx-button cdx-button--action-destructive cdx-button--weight-quiet '
					. 'cdx-button--icon-only ext-medcalc-repeat-remove',
				'title' => $remove,
				'aria-label' => $remove,
			],
			'✕'
		);

		return Html::rawElement(
			'div',
			[ 'class' => 'ext-medcalc-repeat', 'data-repeat' => $name ],
			Html::rawElement(
				'div',
				[ 'class' => 'ext-medcalc-repeat-rows' ],
				Html::rawElement( 'div', [ 'class' => 'ext-medcalc-repeat-row' ], $row )
			)
			. Html::element(
				'button',
				[ 'type' => 'button', 'class' => 'cdx-button ext-medcalc-repeat-add' ],
				$this->parser->msg( 'medicalcalculators-repeat-add' )->text()
			)
		);
	}

	private function renderInput( array $input ): string {
		$id = $this->idPrefix . $input['name'];
		$label = $this->inline( $input['label'] );

		switch ( $input['type'] ) {
			case 'boolean':
				$html = $this->renderToggle( 'checkbox', $id, null, null, $label, $input['points'] );
				break;

			case 'choice':
				if ( isset( $input['repeat'] ) ) {
					// In a row, a list takes less room than radio buttons.
					$options = Html::element( 'option', [ 'value' => '' ], '' );
					foreach ( $input['options'] as $k => $option ) {
						// An <option> only holds text. At this point a link is
						// still a placeholder, in the form of a comment, that the
						// parser resolves at the very end: it is resolved here,
						// or its text would be removed with the tags.
						$text = $this->inline( $option['label'] );
						$this->parser->replaceLinkHolders( $text );
						$options .= Html::element( 'option', [ 'value' => $k ], Sanitizer::stripAllTags( $text ) );
					}
					$html = Html::rawElement( 'label', [ 'class' => 'ext-medcalc-label', 'for' => $id ], $label )
						. Html::rawElement(
							'select',
							[ 'id' => $id, 'class' => 'cdx-select ext-medcalc-choice-select' ],
							$options
						);
					break;
				}
				$html = Html::rawElement( 'div', [ 'class' => 'ext-medcalc-label', 'id' => $id . '-label' ], $label );
				foreach ( $input['options'] as $k => $option ) {
					$html .= $this->renderToggle(
						'radio',
						$id . '-' . $k,
						$id,
						(string)$k,
						$this->inline( $option['label'] ),
						$option['points']
					);
				}
				break;

			case 'date':
				$html = Html::rawElement( 'label', [ 'class' => 'ext-medcalc-label', 'for' => $id ], $label )
					. Html::rawElement(
						'div',
						[ 'class' => 'ext-medcalc-control' ],
						Html::rawElement(
							'div',
							[ 'class' => 'cdx-text-input' ],
							Html::element( 'input', [
								'id' => $id,
								'class' => 'cdx-text-input__input ext-medcalc-date',
								'type' => 'date',
								'min' => '0001-01-01',
								'max' => '9999-12-31',
							] )
						)
					);
				break;

			default:
				$control = Html::rawElement(
					'div',
					[ 'class' => 'cdx-text-input' ],
					Html::element( 'input', [
						'id' => $id,
						'class' => 'cdx-text-input__input ext-medcalc-number',
						'type' => 'text',
						'inputmode' => 'decimal',
						'autocomplete' => 'off',
						'size' => 8,
					] )
				);
				$html = Html::rawElement( 'label', [ 'class' => 'ext-medcalc-label', 'for' => $id ], $label )
					. Html::rawElement(
						'div',
						[ 'class' => 'ext-medcalc-control' ],
						$control . $this->renderUnits( $input['units'] ?? [] )
						// The points the entered value is worth, filled in by the script.
						. ( isset( $input['bands'] ) && $this->showPoints
							? Html::element( 'span', [ 'class' => 'ext-medcalc-points ext-medcalc-band-points' ] )
							: '' )
					);
		}

		if ( isset( $input['help'] ) ) {
			$html .= Html::rawElement( 'div', [ 'class' => 'ext-medcalc-help' ], $this->inline( $input['help'] ) );
		}
		$html .= Html::element( 'div', [ 'class' => 'ext-medcalc-message', 'role' => 'status' ] );

		$attributes = [
			'class' => 'ext-medcalc-field ext-medcalc-field--' . $input['type'],
			'data-input' => $input['name'],
		];
		if ( $input['type'] === 'choice' && !isset( $input['repeat'] ) ) {
			$attributes['role'] = 'radiogroup';
			$attributes['aria-labelledby'] = $id . '-label';
		}
		return Html::rawElement( 'div', $attributes, $html );
	}

	/**
	 * A Codex checkbox or radio button, with the points it is worth.
	 */
	private function renderToggle(
		string $type, string $id, ?string $group, ?string $value, string $label, float $points
	): string {
		$class = 'cdx-' . $type;
		$points = $this->showPoints ? ' ' . Html::element(
			'span',
			[ 'class' => 'ext-medcalc-points' ],
			( $points > 0 ? '+' : '' ) . $this->formatNumber( $points )
		) : '';

		return Html::rawElement(
			'div',
			[ 'class' => $class ],
			Html::rawElement(
				'div',
				[ 'class' => $class . '__wrapper' ],
				Html::element( 'input', [
					'id' => $id,
					'class' => $class . '__input',
					'type' => $type,
					'name' => $group,
					'value' => $value,
				] )
				. Html::element( 'span', [ 'class' => $class . '__icon' ] )
				. Html::rawElement(
					'div',
					[ 'class' => $class . '__label cdx-label' ],
					Html::rawElement(
						'label',
						[ 'class' => 'cdx-label__label', 'for' => $id ],
						Html::rawElement( 'span', [ 'class' => 'cdx-label__label__text' ], $label . $points )
					)
				)
			)
		);
	}

	private function renderOutput( array $output ): string {
		$html = Html::rawElement( 'span', [ 'class' => 'ext-medcalc-output-label' ], $this->inline( $output['label'] ) );
		if ( !$output['hideValue'] ) {
			$html .= Html::rawElement(
				'span',
				[ 'class' => 'ext-medcalc-output-result' ],
				Html::element( 'span', [ 'class' => 'ext-medcalc-output-value' ], self::NO_VALUE )
				. $this->renderUnits( $output['units'] ?? [] )
			);
		}

		foreach ( $output['ranges'] ?? [] as $k => $range ) {
			$html .= Html::rawElement(
				'div',
				[
					// Classes: ext-medcalc-range--neutral, --good, --warning, --danger
					'class' => 'ext-medcalc-range ext-medcalc-range--' . ( $range['level'] ?? 'neutral' ),
					'data-range' => $k,
					'hidden' => true,
				],
				$this->inline( $range['label'] )
			);
		}
		$html .= Html::element( 'div', [ 'class' => 'ext-medcalc-message', 'role' => 'status' ] );

		return Html::rawElement( 'div', [ 'class' => 'ext-medcalc-output', 'data-output' => $output['name'] ], $html );
	}

	/**
	 * The unit of an input or output: plain text when there is only one, a
	 * selector otherwise.
	 */
	private function renderUnits( array $units ): string {
		if ( !$units ) {
			return '';
		}
		if ( count( $units ) === 1 ) {
			return Html::element( 'span', [ 'class' => 'ext-medcalc-unit' ], $units[0]['code'] );
		}

		$selected = self::pickUnit( $units, $this->defaultUnitSystem );
		$options = '';
		foreach ( $units as $k => $unit ) {
			$options .= Html::element( 'option', [ 'value' => $k, 'selected' => $k === $selected ], $unit['code'] );
		}
		return Html::rawElement(
			'select',
			[
				'class' => 'cdx-select ext-medcalc-unit-select',
				'aria-label' => $this->parser->msg( 'medicalcalculators-unit' )->text(),
			],
			$options
		);
	}

	/** Text in the display language. */
	private function pick( array $text ): string {
		return $text[$this->language] ?? reset( $text );
	}

	/** Wikitext rendered inline: links, formatting and references, no paragraphs. */
	private function inline( array $text ): string {
		return $this->parser->recursiveTagParse( str_replace( "\n", ' ', trim( $this->pick( $text ) ) ), $this->frame );
	}

	/** Wikitext rendered as a block: lists and paragraphs are allowed. */
	private function block( string $class, array $text ): string {
		return Html::rawElement(
			'div',
			[ 'class' => $class ],
			"\n" . $this->parser->recursiveTagParse( trim( $this->pick( $text ) ), $this->frame ) . "\n"
		);
	}

	private function formatNumber( float $number ): string {
		return $this->parser->getTargetLanguage()->formatNum(
			(string)json_encode( $number == (int)$number ? (int)$number : $number )
		);
	}
}
